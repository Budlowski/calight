<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\DocumentSettingsService;
use App\Application\OfferPdfService;
use App\Application\PdfSampleDocument;
use App\Application\PdfTemplates;
use App\Infrastructure\Pdf\PdfFont;
use App\Application\ModuleService;
use App\Application\OperationalSettingsService;
use App\Domain\Document\DocumentValidationException;
use App\View\View;
use InvalidArgumentException;
use JsonException;

final readonly class SettingsController
{
    public function __construct(private View $view, private DocumentSettingsService $service, private ?OperationalSettingsService $operations = null, private ?ModuleService $modules = null, private ?OfferPdfService $offers = null) {}
    public function register(Router $router):void
    {
        $router->add('GET','/settings',fn():Response=>$this->auth(fn()=> $this->view->render('settings/index',['pdfTypes'=>$this->pdfTypes(),'pdfTemplates'=>PdfTemplates::configured($this->service->get()),'pdfFonts'=>PdfFont::OPTIONS,'pdfSampleKinds'=>$this->sampleKinds()])));
        // Vorschau beider PDF-Vorlagen mit Beispieldaten und den gespeicherten Unternehmensangaben (nichts wird gespeichert).
        $router->add('GET','/api/settings/pdf-preview',fn(Request $request):Response=>$this->auth(function()use($request):Response{
            $template=PdfTemplates::requested($request->query['layout']??null)??PdfTemplates::CLASSIC;
            $kind=PdfSampleDocument::kind($request->query['kind']??null)??'offer';
            if(!isset($this->sampleKinds()[$kind]))$kind='offer';
            $pdf=PdfSampleDocument::render($this->service->get(),$template,['kind'=>$kind],$this->offers);
            $name='Muster_'.str_replace(['ß','ä','ö','ü',' ','(',')'],['ss','ae','oe','ue','_','',''],PdfSampleDocument::KINDS[$kind]).'_'.PdfTemplates::LABELS[$template].'.pdf';
            return new Response($pdf,200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$name.'"','Cache-Control'=>'no-store']);
        },true));
        $router->add('GET','/api/settings',fn():Response=>$this->auth(fn()=>Response::json(['settings'=>$this->service->get()]),true));
        $router->add('PUT','/api/settings',fn(Request $request):Response=>$this->auth(function()use($request){
            if(!Session::verifyCsrf($request->headers['x-csrf-token']??null))throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
            try{$data=json_decode($request->body,true,flags:JSON_THROW_ON_ERROR);}catch(JsonException){return Response::json(['error'=>'Ungültiges JSON.'],400);}
            if(!is_array($data))return Response::json(['error'=>'Einstellungen müssen ein Objekt sein.'],400);
            try{return Response::json(['settings'=>$this->service->save($data)]);}catch(InvalidArgumentException $e){return Response::json(['error'=>$e->getMessage()],422);}
        },true));
        $this->registerOperations($router);
        $this->registerModules($router);
    }

    /** Einstellungen → Module (nur Administratoren; operations.manage, Prüfung zusätzlich im Service). */
    private function registerModules(Router $router): void
    {
        $router->add('GET', '/settings/modules', fn (): Response => $this->auth(fn () => $this->view->render('settings/modules')));
        $router->add('GET', '/api/modules', fn (): Response => $this->auth(fn () => Response::json(['data' => $this->moduleService()->overview(Session::user() ?? [])]), true));
        $router->add('PUT', '/api/modules/{key}', fn (Request $request, array $parameters): Response => $this->auth(function () use ($request, $parameters): Response {
            if (!Session::verifyCsrf($request->headers['x-csrf-token'] ?? null)) {
                throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
            }
            try {
                $data = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return Response::json(['error' => 'Ungültiges JSON.'], 400);
            }
            if (!is_array($data) || !is_bool($data['enabled'] ?? null)) {
                return Response::json(['error' => 'Bitte angeben, ob das Modul aktiv sein soll.'], 422);
            }
            try {
                $result = $this->moduleService()->setEnabled((string) $parameters['key'], $data['enabled'], ($data['confirmOpen'] ?? false) === true, Session::user() ?? []);
            } catch (DocumentValidationException $exception) {
                return Response::json(['error' => $exception->getMessage(), 'details' => $exception->errors], 422);
            }
            // saved = false: offene Vorgänge müssen bestätigt werden (openItems, confirmOpen).
            return Response::json(['data' => $result]);
        }, true));
    }

    private function moduleService(): ModuleService
    {
        return $this->modules ?? throw new \RuntimeException('Modulverwaltung ist nicht konfiguriert.');
    }
    /** Einstellungen → Arbeitserfassung (nur Administratoren; Recht operations.manage, Prüfung zusätzlich im Service). */
    private function registerOperations(Router $router): void
    {
        // Betriebseinstellungen der Arbeitserfassung (früher „Betrieb“); der frühere Pfad leitet weiter.
        $router->add('GET', '/settings/work-tracking', fn (): Response => $this->auth(fn () => $this->view->render('settings/operations')));
        $router->add('GET', '/settings/operations', fn (): Response => Response::redirect('/settings/work-tracking', 301));
        // Auftragsabwicklung: Auftragssichtbarkeit für Monteure (gleiche Betriebseinstellungen und API).
        $router->add('GET', '/settings/orders', fn (): Response => $this->auth(fn () => $this->view->render('settings/order-settings')));
        $router->add('GET', '/api/operational-settings', fn (): Response => $this->auth(fn () => Response::json(['data' => $this->operationsService()->all(Session::user() ?? [])]), true));
        $router->add('PUT', '/api/operational-settings', fn (Request $request): Response => $this->auth(function () use ($request): Response {
            if (!Session::verifyCsrf($request->headers['x-csrf-token'] ?? null)) {
                throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
            }
            try {
                $data = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return Response::json(['error' => 'Ungültiges JSON.'], 400);
            }
            if (!is_array($data)) {
                return Response::json(['error' => 'Einstellungen müssen ein Objekt sein.'], 400);
            }
            try {
                return Response::json(['data' => $this->operationsService()->save($data, Session::user() ?? [])]);
            } catch (DocumentValidationException $exception) {
                return Response::json(['error' => $exception->getMessage(), 'details' => $exception->errors], 422);
            }
        }, true));
    }

    private function operationsService(): OperationalSettingsService
    {
        return $this->operations ?? throw new \RuntimeException('Betriebseinstellungen sind nicht konfiguriert.');
    }

    /**
     * Dokumentarten für die Vorlagenauswahl: nur vorhandene Funktionen (deaktivierte Module entfallen).
     *
     * @return array<string,string>
     */
    private function invoicing():bool
    {
        return $this->modules!==null&&$this->modules->isEnabled('invoicing');
    }

    /** Musterdokumente; Rechnungsmuster nur bei aktiver eigener Rechnungserstellung. @return array<string,string> */
    private function sampleKinds():array
    {
        return $this->invoicing()?PdfSampleDocument::KINDS:array_filter(PdfSampleDocument::KINDS,static fn(string $kind):bool=>!str_starts_with($kind,'invoice'),ARRAY_FILTER_USE_KEY);
    }

    private function pdfTypes():array
    {
        $types=[];
        foreach(PdfTemplates::TYPES as $type=>$definition){
            if($definition['module']!==null&&$this->modules!==null&&!$this->modules->isEnabled($definition['module']))continue;
            $types[$type]=$definition['label'];
        }
        return $types;
    }

    private function auth(callable $handler,bool $api=false):Response{return Session::user()===null?($api?Response::json(['error'=>'Anmeldung erforderlich.'],401):Response::redirect('/login')):$handler();}
}
