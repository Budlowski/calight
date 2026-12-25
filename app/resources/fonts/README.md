# Eingebettete PDF-Schrift

`NotoSans-Regular.ttf` und `NotoSans-Bold.ttf` sind Teilmengen von **Noto Sans 2.015**
(Copyright 2022 The Noto Project Authors), lizenziert unter der **SIL Open Font License 1.1**
(siehe `OFL.txt`; ohne reservierten Schriftnamen). Calight bettet sie in erzeugte PDF-Dokumente ein;
es werden keine externen Schriftdienste verwendet.

Die Teilmengen enthalten nur den Zeichenvorrat von Windows-1252 (WinAnsi), den die PDF-Erzeugung
verwendet, ohne Hinting und OpenType-Layoutfunktionen (je etwa 17 KB). Die Zeichenbreiten stehen in
`src/Infrastructure/Pdf/NotoSansMetrics.php` und müssen zu den Dateien passen.

Neu erzeugen (außerhalb des Containers, mit fontTools):

```
pyftsubset NotoSans-Regular.ttf --unicodes=<Windows-1252-Zeichen und U+00A0> --layout-features='' \
  --no-hinting --name-IDs='*' --name-languages='*' --notdef-outline \
  --drop-tables+=GPOS,GSUB,GDEF,STAT,DSIG,kern,gasp --output-file=NotoSans-Regular.ttf
```

Danach die Breiten (hmtx, auf 1000 Einheiten je Geviert umgerechnet, je Windows-1252-Code) sowie
Ascent, Descent, CapHeight und FontBBox in `NotoSansMetrics.php` übernehmen.
