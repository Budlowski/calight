<?php
declare(strict_types=1);
namespace App\Application;
use App\Domain\Offer\DocumentTaxCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Infrastructure\Pdf\PdfNumberFormatter;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use Brick\Math\BigDecimal;
use PDO;
use RuntimeException;
use DateTimeImmutable;

final readonly class OfferPdfService
{
 public function __construct(private PDO $pdo,private DocumentSettingsRepository $settings,private OfferValidator $validator,private OfferCalculator $calculator){}
 /** @param array<string,mixed> $offer */
 public function fileName(array $offer):string
 {
  $settings=$this->settings->get();
  $pattern=(string)($settings['fileNamePattern']??'{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}');
  $date=new DateTimeImmutable((string)($offer['documentDate']??'now'));
  $documentLabel=($offer['documentType']??'offer')==='change_order'?'Nachtrag':'Angebot';
  $fileName=strtr($pattern,[
   '{JJJJ}'=>$date->format('Y'),'{MM}'=>$date->format('m'),'{TT}'=>$date->format('d'),
   '{DOKUMENTTYP}'=>$documentLabel,'{DOKUMENTNUMMER}'=>trim((string)($offer['offerNumber']??''))?:'Entwurf',
  ]);
  $ascii=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$fileName);
  if(is_string($ascii)&&$ascii!=='')$fileName=$ascii;
  $fileName=preg_replace('/[^A-Za-z0-9._ -]+/','_',$fileName)??'Angebot_Entwurf';
  $fileName=trim(preg_replace('/\s+/','_',$fileName)??$fileName,' ._-');
  if((int)($offer['revision']??0)>0)$fileName.='_Rev-'.(int)$offer['revision'];
  return ($fileName!==''?$fileName:'Angebot_Entwurf').'.pdf';
 }
 /** @param array<string,mixed> $offer @return array<string,mixed> */
 public function resolvedDocumentTerms(array $offer):array
 {
  $settings=$this->settings->get();$individual=is_array($offer['documentTerms']??null)?$offer['documentTerms']:[];
  $text=static fn(string $key):string=>trim((string)($individual[$key]??''))!==''?(string)$individual[$key]:(string)($settings[$key]??'');
  $mode=(string)($individual['validityMode']??'default');if($mode==='default')$mode=(string)($settings['validityMode']??'duration');
  $days=$mode==='duration'?(int)($individual['validityDays']??0):null;if($mode==='duration'&&$days<1)$days=(int)($settings['validityDays']??30);
  $date=$mode==='date'?(string)($individual['validityDate']??''):null;if($mode==='date'&&$date==='')$date=(string)($settings['validityDate']??'');
  return['introText'=>$text('introText'),'closingText'=>$text('closingText'),'paymentTerms'=>$text('paymentTerms'),'additionalTerms'=>$text('additionalTerms'),
   'validityMode'=>$mode,'validityDays'=>$days,'validityDate'=>$date];
 }
 /**
  * Angebots- bzw. Nachtrags-PDF auf der gemeinsamen Seitengestaltung (Phase 5.7.1). Inhalte, Summen und
  * Reihenfolge stammen unverändert aus OfferCalculator; interne Kalkulationswerte erscheinen nie.
  *
  * @param array<string,mixed> $offer
  * @param string|null $layout einmalige Vorlagenwahl (classic|compact); null = Einstellung bzw. Standard
  */
 public function render(array $offer,?string $layout=null):string
 {
  $this->validator->validate($offer);
  $object=$this->object($offer['objectId']!==null?(string)$offer['objectId']:null,(string)($offer['customerId']??''),(string)($offer['id']??''));
  return $this->document($offer,$object,$layout,null);
 }

 /**
  * Mustervorschau (Einstellungen, Prüfausgabe): derselbe Renderer mit den gespeicherten Einstellungen und
  * Angebotsbedingungen, aber mit erfundenem Empfänger und Objekt statt Datenbankbezug; Wasserzeichen „MUSTER“.
  *
  * @param array<string,mixed> $offer
  * @param array{customer_display:string,recipient_lines:list<string>,object_number:string,name:string} $party
  */
 public function preview(array $offer,array $party,?string $layout=null):string
 {
  $this->validator->validate($offer);
  return $this->document($offer,$party,$layout,'MUSTER');
 }

 /** @param array<string,mixed> $offer @param array<string,mixed> $object */
 private function document(array $offer,array $object,?string $layout,?string $watermark):string
 {
  $offer=$this->calculator->calculate($offer);
  $settings=$this->settings->get();$terms=$this->terms($offer,$settings);$numbers=new PdfNumberFormatter();
  $changeOrder=($offer['documentType']??'offer')==='change_order';$documentLabel=$changeOrder?'Nachtrag':'Angebot';
  $isDraft=($offer['status']??'draft')==='draft';
  $pdf=new LetterheadPdf($settings,$watermark??($isDraft?'ENTWURF':null),$changeOrder?'change_order':'offer',$layout);
  $formattedDate=(new DateTimeImmutable((string)($offer['documentDate']??date('Y-m-d'))))->format('d.m.Y');
  $revision=(int)($offer['revision']??0);$documentIdentifier=(string)($offer['offerNumber']??'').($revision>0?' / Rev. '.$revision:'');
  $meta=($settings['showObjectInfo']??true)?[
   [$changeOrder?'Nachtrags-Nr.':'Angebots-Nr.',$isDraft&&$documentIdentifier===''?'folgt bei verbindlicher Ausgabe':$documentIdentifier],['Datum',$formattedDate],
   // Phase 5.7.4: im Informationsblock nur Nummern; die Objektbezeichnung steht im Angabenblock darunter.
   ['Objekt',(string)($object['object_number']??'')],
  ]:[];
  if($documentIdentifier!=='')$pdf->reference($documentIdentifier);
  $recipient=[(string)($object['customer_display']??'')?:'Kein Kunde zugeordnet',...array_map('strval',$object['recipient_lines']??[])];
  $pdf->begin($isDraft?$documentLabel.' – Entwurf':$documentLabel,(string)$offer['title'],$recipient,$meta);
  if($settings['showObjectInfo']??true)$pdf->facts([['Objekt',trim((string)($object['name']??''))]],true);
  if(trim($terms['introText'])!=='')$pdf->paragraph($terms['introText']);

  // Positionstabelle: Spalten in mm relativ zum Satzspiegel der Vorlage.
  $font=$pdf->fontSize();$left=$pdf->left();$right=$pdf->right();$mm=LetterheadPdf::MM;$muted=$pdf->mutedColor();$text=$pdf->textColor();
  $numberWidth=15*$mm;$totalRight=$right;$priceRight=$right-24*$mm;$quantityRight=$right-49*$mm;$textLeft=$left+$numberWidth;
  $pitch=$font*1.28;
  $hasSpecial=false;$rows=$this->rows($offer['nodes'],[],(bool)($settings['showEmptyTitles']??false));
  // RC-054: Der Kurztext reicht bis an die tatsächlich breiteste Mengenangabe (statt pauschal 26 mm davor).
  $quantityWidth=$pdf->pdf()->measure('Menge',$pdf->headerSize(),true);
  foreach($rows as $row)if($row['kind']==='position')$quantityWidth=max($quantityWidth,$pdf->pdf()->measure($numbers->quantity($row['quantity']).' '.$row['unit'],$font));
  $textRight=$quantityRight-$quantityWidth-5*$mm;
  // Fortgesetzte Titel auf Folgeseiten kennzeichnen (RC-046): Stapel der offenen Titel.
  $openTitles=[];$headerDrawn=false;$afterHeaderY=null;
  $tableHeader=function()use($pdf,$font,$left,$right,$textLeft,$quantityRight,$priceRight,$totalRight,$muted,&$openTitles,&$headerDrawn,&$afterHeaderY):void{
   $size=$pdf->headerSize();$y=$pdf->y();$p=$pdf->pdf();
   $p->text($left,$y,$size,'Pos.',true,$muted);$p->text($textLeft,$y,$size,'Bezeichnung',true,$muted);
   $p->textRight($quantityRight,$y,$size,'Menge',true,$muted);$p->textRight($priceRight,$y,$size,'EP netto',true,$muted);$p->textRight($totalRight,$y,$size,'Gesamt netto',true,$muted);
   $pdf->down(4);$p->rule($left,$pdf->y(),$right,$pdf->y(),.8,$pdf->accent());$pdf->down($font*.87+5.5);
   if($headerDrawn&&$openTitles!==[]){$title=$openTitles[count($openTitles)-1];$p->text($left,$pdf->y(),$font,$title['number'],true,$muted);$p->text($textLeft+$title['depth'],$pdf->y(),$font,$title['text'].' (Fortsetzung)',true,$muted);$pdf->down($font*1.28+3);}
   $headerDrawn=true;$afterHeaderY=$pdf->y();
  };
  $pdf->ensure(60);$pdf->down(6);$tableHeader();$pdf->repeatOnNewPage($tableHeader);
  $separator=function()use($pdf,$font,$pitch):void{$pdf->down($font*.15+4.0-$pitch);$pdf->separator();$pdf->down($font*.87+4.0);};

  // Summenblock (unabhängig von der Ausgabe der Positionen berechnet).
  $tax=(new DocumentTaxCalculator())->calculate((string)($offer['calculation']['netTotal']??'0.00'),(string)($settings['taxMode']??'standard'),(string)($settings['vatRate']??'19.00'),(string)($settings['taxNote']??''));
  $adjustment=is_array($offer['offerAdjustment']??null)?$offer['offerAdjustment']:['type'=>'none'];$hasAdjustment=($adjustment['type']??'none')!=='none';
  $totals=[];
  if($hasAdjustment){
   $adjustmentLabel=trim((string)($adjustment['label']??''));
   if($adjustmentLabel==='')$adjustmentLabel=($adjustment['type']==='discount'?'Rabatt':'Aufschlag').(($adjustment['mode']??'percentage')==='percentage'?' '.$numbers->percent((string)($adjustment['value']??'0')):'');
   $totals[]=['Zwischensumme netto',$numbers->money((string)($offer['calculation']['subtotalNet']??'0.00'))];
   $totals[]=[$adjustmentLabel,$numbers->money((string)($offer['calculation']['adjustmentSigned']??'0.00'))];
  }
  $totals[]=[$hasAdjustment?$documentLabel.' netto':'Summe netto',$numbers->money($tax['net']),$hasAdjustment?'subtotal':'normal'];
  if($tax['mode']==='standard')$totals[]=['Umsatzsteuer '.$numbers->percent($tax['rate']),$numbers->money($tax['tax'])];
  $totals[]=['Gesamtbetrag',$numbers->money($tax['gross']),'total'];
  // Titelübersicht erst ab zwei Zeilen: Mit nur einem Titel entspräche sie der Angebotssumme und kostete eine Seite.
  $summaryRows=$this->titleSummary($offer['nodes']);$showSummary=($settings['showTitleSummary']??true)&&count($summaryRows)>1;
  // Die letzte Position bleibt mit dem Summenblock zusammen (kein Summenblock allein auf einer Folgeseite),
  // sofern keine Titelübersicht dazwischen steht.
  $lastContent=-1;$willHaveSpecial=false;
  foreach($rows as $index=>$row){if($row['kind']!=='subtotal')$lastContent=$index;$willHaveSpecial=$willHaveSpecial||($row['kind']==='title'&&$row['excluded'])||($row['kind']==='position'&&$row['special']);}
  $tail=$showSummary?0.0:$pdf->totalsHeight($totals)+6+($willHaveSpecial?$pitch*2+4:0);
  // Geschätzte Höhe je Zeile (wie unten gezeichnet) für das Zusammenhalten kurzer Titel.
  $heights=[];
  foreach($rows as $index=>$row){
   $depth=min((int)($row['depth']??0),3)*7;$width=$totalRight-$textLeft-$depth;
   $heights[$index]=match($row['kind']){
    'title'=>8+count($pdf->lines($row['text'],$width,$font+1,true))*($font+1)*1.25+count($pdf->lines($row['description'],$width,$font-.5))*$pitch+($row['excluded']?$pitch:0)+$font*1.02+8-$pitch,
    'text'=>8+(count($pdf->lines($row['title'],$width,$font+.5,true))+count($pdf->lines($row['text'],$width,$font)))*$pitch,
    'subtotal'=>($row['calculatedTotal']!==$row['total']?$pitch+2:0)+$pitch+12,
    default=>(count($pdf->lines($row['text'],$textRight-$textLeft-$depth,$font,true))+count($pdf->lines($row['longText'],$width,$font-.5))+count($pdf->lines($row['trailingText'],$width,$font-.5))-1)*$pitch+($row['longText']!==''||$row['trailingText']!==''?2.5:0)+$font*1.02+7,
   };
  }
  $keepLimit=$pdf->contentHeight()*.45;
  foreach($rows as $index=>$row){
   $next=$rows[$index+1]??null;$depth=min((int)($row['depth']??0),3)*7;$p=$pdf->pdf();
   if($row['kind']==='title'){
    if($row['excluded'])$hasSpecial=true;
    $badge=$row['titleType']==='bedarf'?'[Bedarf] ':($row['titleType']==='alternative'?'[Alternative] ':'');
    $size=$font+1;$color=$row['excluded']?$muted:$text;
    $lines=$pdf->lines($badge.$row['text'],$totalRight-$textLeft-$depth,$size,true);
    $description=$pdf->lines($row['description'],$totalRight-$textLeft-$depth,$font-.5);
    // Kurze Titel vollständig zusammenhalten (bis zum nächsten Titel gleicher oder höherer Ebene, mit
    // Titelsumme); umfangreiche Titel mindestens mit der ersten Position.
    $group=0.0;
    for($following=$index;$following<count($rows);$following++){
     if($following>$index&&$rows[$following]['kind']==='title'&&(int)$rows[$following]['depth']<=(int)$row['depth'])break;
     $group+=$heights[$following];
    }
    $group-=10; // nach der Titelsumme genügt ihre eigene Höhe
    $pdf->ensure($group<=$keepLimit?$group:8+count($lines)*$size*1.25+count($description)*$pitch+($row['excluded']?$pitch:0)+($next!==null?$pitch*2+8:0));
    // Direkt unter dem Tabellenkopf (auch auf Folgeseiten) kein zusätzlicher Titelabstand.
    if($index>0&&$afterHeaderY!==$pdf->y())$pdf->down(8);
    $openTitles=array_slice($openTitles,0,(int)$row['depth']);$openTitles[]=['number'=>$row['number'],'text'=>$row['text'],'depth'=>$depth];
    $p->text($left,$pdf->y(),$size,$row['number'],true,$color);
    foreach($lines as $line){$p->text($textLeft+$depth,$pdf->y(),$size,$line,true,$color);$pdf->down($size*1.25);}
    foreach($description as $line){$p->text($textLeft+$depth,$pdf->y(),$font-.5,$line,false,$muted);$pdf->down($pitch);}
    if($row['excluded']){$p->text($textLeft+$depth,$pdf->y(),$font-.5,'Nicht in Angebotssumme enthalten',true,$muted);$pdf->down($pitch);}
    // Gleiche Trennlinie wie unter einer Position.
    $separator();
    continue;
   }
   if($row['kind']==='text'){
    $titleLines=$pdf->lines($row['title'],$totalRight-$textLeft-$depth,$font+.5,true);$textLines=$pdf->lines($row['text'],$totalRight-$textLeft-$depth,$font);
    $pdf->ensure(min(6+count($titleLines)*$pitch+count($textLines)*$pitch,60));$pdf->down(2);
    foreach($titleLines as $line){$pdf->ensure($pitch);$p->text($textLeft+$depth,$pdf->y(),$font+.5,$line,true,$text);$pdf->down($pitch);}
    foreach($textLines as $line){$pdf->ensure($pitch);$p->text($textLeft+$depth,$pdf->y(),$font,$line,false,$text);$pdf->down($pitch);}
    $pdf->down(6);
    continue;
   }
   if($row['kind']==='subtotal'){
    // Titelsummen nie kürzen (Phase 5.7.4): lange Bezeichnungen brechen rechtsbündig um, der Betrag steht in der ersten Zeile.
    $different=$row['calculatedTotal']!==$row['total'];$labelRight=$priceRight-4;$labelWidth=$labelRight-$textLeft;
    $calculated=$different?$pdf->lines('Rechnerischer Titelwert '.$row['label'],$labelWidth,$font):[];
    $sum=$pdf->lines('Summe '.$row['label'].($different?' (enthalten)':''),$labelWidth,$font,true)?:[''];
    $extra=(max(count($calculated),1)-1+count($sum)-1)*$pitch;
    $pdf->ensure(($different?$pitch:0)+$pitch+14+$extra+(($next['kind']??null)==='subtotal'?$pitch+14:0)+($index>$lastContent?$tail:0));
    if($different){
     $p->textRight($totalRight,$pdf->y(),$font,$numbers->money($row['calculatedTotal']),false,$muted);
     foreach($calculated as $line){$p->textRight($labelRight,$pdf->y(),$font,$line,false,$muted);$pdf->down($pitch);}
     $pdf->down(2);
    }
    // Keine zusätzliche Linie: Die Trennlinie unter der letzten Position grenzt die Titelsumme ab (RC-054).
    array_pop($openTitles);
    $p->textRight($totalRight,$pdf->y(),$font,$numbers->money($row['total']),true,$text);
    foreach($sum as $position=>$line){if($position>0)$pdf->down($pitch);$p->textRight($labelRight,$pdf->y(),$font,$line,true,$text);}
    // Nach der letzten Titelsumme genügt ein kleinerer Abstand bis zum Summenblock.
    $pdf->down($pitch+($next===null?6:12));
    continue;
   }
   $hasSpecial=$hasSpecial||$row['special'];
   $badge=!$row['inheritedExcluded']?($row['positionType']==='bedarf'?'[Bedarf] ':($row['positionType']==='alternative'?'[Alternative] ':'')):'';
   $short=$pdf->lines($badge.$row['text'],$textRight-$textLeft-$depth,$font,true);
   $description=$pdf->lines($row['longText'],$totalRight-$textLeft-$depth,$font-.5);
   $trailing=$pdf->lines($row['trailingText'],$totalRight-$textLeft-$depth,$font-.5);
   $height=count($short)*$pitch+(count($description)+count($trailing))*$pitch+8;
   if(($next['kind']??null)==='subtotal')$height+=$pitch+14;
   // Keine einzelne Position allein mit der Titelsumme auf der Folgeseite: die vorletzte wandert mit.
   $afterNext=$rows[$index+2]['kind']??null;
   if(($next['kind']??null)==='position'&&($afterNext==='subtotal'||$index+1===$lastContent)){
    $pair=$height+$heights[$index+1]+($afterNext==='subtotal'?$heights[$index+2]:0);
    if($pair<=$keepLimit)$height=$pair;
   }
   // Normale Positionen zusammenhalten; sehr lange Langtexte zeilenweise umbrechen.
   if($index===$lastContent&&$height+$tail<=$pdf->contentHeight()-40)$height+=$tail;
   $pdf->ensure(min($height,$pdf->contentHeight()-40));
   $color=$row['special']?$muted:$text;$baseline=$pdf->y();
   $p->text($left,$baseline,$font,$row['number'],false,$muted);
   foreach($short as $line){$p->text($textLeft+$depth,$pdf->y(),$font,$line,true,$color);$pdf->down($pitch);}
   $p->textRight($quantityRight,$baseline,$font,$numbers->quantity($row['quantity']).' '.$row['unit'],false,$color);
   $p->textRight($priceRight,$baseline,$font,$numbers->money($row['unitPrice']),false,$color);
   $p->textRight($totalRight,$baseline,$font,$numbers->money($row['total']),!$row['special'],$color);
   // Kurztext fett, Langtext regulär, kleiner und gedämpft mit kleinem Abstand.
   if($description!==[]||$trailing!==[])$pdf->down(2.5);
   foreach($description as $line){$pdf->ensure($pitch);$p->text($textLeft+$depth,$pdf->y(),$font-.5,$line,false,$muted);$pdf->down($pitch);}
   foreach($trailing as $line){$pdf->ensure($pitch);$p->text($textLeft+$depth,$pdf->y(),$font-.5,$line,false,$muted);$pdf->down($pitch);}
   $separator();
  }
  $pdf->repeatOnNewPage(null);
  if($hasSpecial){$pdf->down(4);$pdf->paragraph('Hinweis: Bedarfs- und Alternativinhalte sind nicht Bestandteil der Angebots- und Titelsummen.',$font,true,$muted);}

  if($showSummary){
   // Keine erzwungene eigene Seite (RC-046/054): Übersicht und Summenblock bleiben möglichst zusammen.
   $summaryColumns=[['label'=>'Titel','width'=>40],['label'=>'Bezeichnung','width'=>360,'wrap'=>75],['label'=>'Summe netto','width'=>105,'align'=>'right']];
   $summaryTable=array_map(static fn(array $summary):array=>['cells'=>[$summary['number'],$summary['name'],$numbers->money($summary['total'])]],$summaryRows);
   $pdf->section('Titelübersicht',$pdf->tableKeep($summaryColumns,$summaryTable)+$pdf->totalsHeight($totals)+6);
   $pdf->table([['label'=>'Titel','width'=>40],['label'=>'Bezeichnung','width'=>360,'wrap'=>75],['label'=>'Summe netto','width'=>105,'align'=>'right']],
    array_map(static fn(array $summary):array=>['cells'=>[$summary['number'],$summary['name'],$numbers->money($summary['total'])]],$summaryRows));
  }

  $pdf->down(2);$pdf->totals($totals);
  if($tax['note']!=='')$pdf->paragraph($tax['note'],$font,false,$muted);

  $validityLabel=$documentLabel.'sgültigkeit';
  $blocks=array_values(array_filter([$validityLabel.': '.$terms['validityLabel'],$terms['paymentTerms'],$terms['additionalTerms'],$terms['closingText']],static fn(string $block):bool=>trim($block)!==''&&!str_ends_with($block,': ')));
  // Endet der Schlusstext mit einer Grußformel, folgt der Firmenname als Unterzeichner (kein zweiter Gruß,
  // keine doppelte Angabe, wenn der Text den Namen bereits enthält).
  $company=$this->company($settings);
  $signature=$company!==''&&preg_match('/(gr(ü|ue)(ß|ss)en?|gru(ß|ss))\W*$/iu',trim($terms['closingText']))===1&&!str_contains($terms['closingText'],$company)?$company:'';
  // RC-046: Schlussangaben absatzweise setzen (kurze Absätze ungeteilt); nur der letzte Absatz bleibt mit der
  // Unterschrift zusammen. So entsteht keine Folgeseite, die nur aus vollständig verschobenen Bedingungen besteht.
  $paragraphHeight=static fn(string $block):float=>count($pdf->lines($block,$right-$left,$font+1))*($font+1)*1.34+4;
  if($blocks!==[])$pdf->down(4);
  foreach($blocks as $position=>$block){
   $height=$paragraphHeight($block);
   if($position===count($blocks)-1&&$signature!=='')$height+=($font+1)*1.34+10;
   if($height<=$pdf->contentHeight()*.4)$pdf->ensure($height);
   $pdf->paragraph($block);
  }
  if($signature!==''){$pdf->down(4);$pdf->paragraph($signature,$font+1,true);}
  return $pdf->output();
 }
 /** @param list<array<string,mixed>> $nodes @param list<int> $prefix @return list<array<string,mixed>> */
 private function rows(array $nodes,array $prefix=[],bool $showEmpty=false,?string $inheritedType=null):array
 {
  $rows=[];$title=0;$position=0;
  foreach($nodes as $node){
   $type=(string)($node['type']??'');
   if($type==='title'){
    $path=[...$prefix,++$title];$has=$this->containsPosition($node['children']??[]);$hasContent=$this->containsContent($node['children']??[]);$titleType=(string)($node['titleType']??'normal');$effectiveType=$inheritedType??($titleType!=='normal'?$titleType:null);
    if($showEmpty||$hasContent)$rows[]=['kind'=>'title','number'=>implode('.',$path),'text'=>(string)$node['name'],'description'=>(string)($node['description']??''),'depth'=>count($path)-1,'titleType'=>$titleType,'excluded'=>$effectiveType!==null];
    $rows=[...$rows,...$this->rows($node['children']??[],$path,$showEmpty,$effectiveType)];
    if($has){$calculated=(string)($node['calculation']['calculatedSubtotal']??$node['calculation']['subtotal']??'0.00');$total=$titleType==='normal'?(string)($node['calculation']['subtotal']??'0.00'):$calculated;$rows[]=['kind'=>'subtotal','label'=>'Titel '.implode('.',$path).': '.$node['name'],'total'=>$total,'calculatedTotal'=>$calculated];}
    continue;
   }
   if($type==='text'){$rows[]=['kind'=>'text','title'=>(string)($node['title']??''),'text'=>(string)($node['text']??''),'depth'=>count($prefix)];continue;}
   $positionType=(string)($node['positionType']??'normal');$number=($prefix?implode('.',$prefix).'.':'').str_pad((string)++$position,2,'0',STR_PAD_LEFT);$inheritedExcluded=$inheritedType!==null;
   $rows[]=['kind'=>'position','number'=>$number,'text'=>(string)$node['shortText'],'longText'=>(string)($node['longText']??''),'trailingText'=>(string)($node['trailingText']['name']??''),'depth'=>count($prefix),'quantity'=>(string)$node['quantity'],'unit'=>(string)$node['unit'],'unitPrice'=>(string)($node['calculation']['effectiveUnitPrice']??'0'),'total'=>(string)($node['calculation']['positionTotal']??'0'),'positionType'=>$positionType,'inheritedExcluded'=>$inheritedExcluded,'special'=>$inheritedExcluded||$positionType!=='normal'];
  }
  return $rows;
 }
 /** @param list<array<string,mixed>> $nodes */ private function containsPosition(array $nodes):bool{foreach($nodes as $node){if(($node['type']??'')==='position'||(($node['type']??'')==='title'&&$this->containsPosition($node['children']??[])))return true;}return false;}
 /** @param list<array<string,mixed>> $nodes */ private function containsContent(array $nodes):bool{foreach($nodes as $node){if(in_array($node['type']??'',['position','text'],true)||(($node['type']??'')==='title'&&$this->containsContent($node['children']??[])))return true;}return false;}
 /** @param list<array<string,mixed>> $nodes @return list<array{number:string,name:string,total:string}> */
 private function titleSummary(array $nodes):array
 {
  $rows=[];$title=0;$untitled=BigDecimal::zero();
  foreach($nodes as $node){
   if(($node['type']??'')==='title'){
    $number=(string)++$title;
    if(($node['titleType']??'normal')==='normal'&&$this->containsPosition($node['children']??[]))$rows[]=['number'=>$number,'name'=>(string)$node['name'],'total'=>(string)($node['calculation']['includedSubtotal']??$node['calculation']['subtotal']??'0.00')];
    continue;
   }
   if(($node['type']??'')==='position'&&($node['positionType']??'normal')==='normal')$untitled=$untitled->plus((string)($node['calculation']['positionTotal']??'0.00'));
  }
  if(!$untitled->isZero())$rows[]=['number'=>'–','name'=>'Positionen ohne Titel','total'=>(string)$untitled];
  return $rows;
 }
 /** @param array<string,mixed> $offer @param array<string,mixed> $settings @return array{introText:string,closingText:string,paymentTerms:string,additionalTerms:string,validityLabel:string} */
 private function terms(array $offer,array $settings):array{$individual=is_array($offer['documentTerms']??null)?$offer['documentTerms']:[];$text=static fn(string $key):string=>trim((string)($individual[$key]??''))!==''?(string)$individual[$key]:(string)($settings[$key]??'');$mode=(string)($individual['validityMode']??'default');if($mode==='default')$mode=(string)($settings['validityMode']??'duration');if($mode==='date'){$date=(string)($individual['validityDate']??'');if($date==='')$date=(string)($settings['validityDate']??'');$label=$date!==''?(new DateTimeImmutable($date))->format('d.m.Y'):'';}else{$days=(int)($individual['validityDays']??0);if($days<1)$days=(int)($settings['validityDays']??30);$label=$days.' Tage ab Angebotsdatum';}return['introText'=>$text('introText'),'closingText'=>$text('closingText'),'paymentTerms'=>$text('paymentTerms'),'additionalTerms'=>$text('additionalTerms'),'validityLabel'=>$label];}
 /** @param array<string,mixed> $settings */ private function company(array $settings):string{return trim((string)($settings['companyName']??'').' '.(string)($settings['legalForm']??''));}
 /**
  * Empfänger ausschließlich aus dem Kunden des Angebots; das optionale Objekt liefert nur Nummer und
  * Bezeichnung (Objekte sind kundenunabhängig).
  *
  * @return array<string,mixed>
  */
 private function object(?string $id,string $customerId,string $offerId=''):array
 {
  $partners=new BusinessPartnerInfo($this->pdo);
  $customer=$partners->customer($customerId);if($customer===null)throw new RuntimeException('Kunde wurde nicht gefunden.');
  // Phase 4.3: gewählte Anschrift (Schlüssel, sonst Rechnungs- bzw. Hauptanschrift) samt Adresszusatz
  // und optionalem Ansprechpartner. Abgegebene Angebote drucken aus dem archivierten PDF.
  $selection=['contact_person_id'=>null,'customer_address_key'=>''];
  if($offerId!==''){$s=$this->pdo->prepare('SELECT contact_person_id,customer_address_key FROM offers WHERE id=:id');$s->execute(['id'=>$offerId]);$selection=$s->fetch()?:$selection;}
  $address=BusinessPartnerInfo::chooseAddress($partners->addresses((string)$customer['contact_id']),(string)$selection['customer_address_key']);
  $person=$selection['contact_person_id']!==null?$partners->person((string)$selection['contact_person_id']):null;
  $lines=$address!==null?BusinessPartnerInfo::addressLines($address):[];
  if($person!==null&&$person['name']!=='')array_unshift($lines,'z. Hd. '.$person['name']);
  $row=['customer_display'=>$customer['display_name'],'recipient_lines'=>$lines,'customer_street'=>(string)($address['street']??''),'customer_house_number'=>(string)($address['house_number']??''),'customer_postal_code'=>(string)($address['postal_code']??''),'customer_city'=>(string)($address['city']??'')];
  $row['object_number']='';$row['name']='';
  if($id!==null){
   $p=$this->pdo->prepare('SELECT object_number,name FROM objects WHERE id=:id');$p->execute(['id'=>$id]);$object=$p->fetch();
   if(is_array($object)){$row['object_number']=(string)($object['object_number']??'');$row['name']=(string)$object['name'];}
  }
  return$row;
 }
}
