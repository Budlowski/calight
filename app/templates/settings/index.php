<?php $title='Einstellungen'; $contentClass='content-wide'; ?>
<div id="settings-app" class="admin-shell" data-csrf="<?= $escape($csrfToken) ?>">
<?php $adminArea = 'settings'; $adminActive = 'company'; require __DIR__ . '/../partials/admin-nav.php'; ?>
<div class="admin-content">
    <div class="page-heading settings-heading">
        <div><h1>Einstellungen</h1><p class="muted">Unternehmen, Steuern und Bank sowie Darstellung der PDF-Dokumente.</p></div>
        <button class="button" type="submit" form="settings-form" data-icon="save">Speichern</button>
    </div>
    <div id="settings-message" class="notice" role="status" hidden></div>


    <form id="settings-form" class="settings-form">
        <section id="settings-company" class="tab-panel settings-panel" role="tabpanel" data-settings-panel="company">
            <div class="card settings-section">
                <div class="settings-section-heading"><div><h2>Unternehmen</h2><p class="muted">Allgemeine Angaben des anbietenden Betriebs.</p></div></div>
                <div class="settings-grid settings-grid-company">
                    <label class="settings-span-2">Firmenname<input name="companyName" required></label>
                    <label>Rechtsform<input name="legalForm"></label>
                    <label>Inhaber / Ansprechpartner<input name="owner"></label>
                    <label>Telefon<input name="phone"></label>
                    <label>E-Mail<input name="email" type="email"></label>
                    <label>Website<input name="website"></label>
                    <label>Land<input name="country"></label>
                    <label>Bundesland (Feiertage)<select name="federalState"><option value="">Nur bundesweite Feiertage</option><?php foreach (\App\Application\PublicHolidays::STATES as $code => $stateName): ?><option value="<?= $escape($code) ?>"><?= $escape($stateName) ?></option><?php endforeach; ?></select></label>
                    <label class="settings-span-2">Handelsregister / weitere Angabe<input name="commercialRegister"></label>
                </div>
            </div>
            <div class="card settings-section">
                <div class="settings-section-heading"><div><h2>Geschäftsanschrift</h2><p class="muted">Diese Anschrift wird als Absender in Dokumenten verwendet.</p></div></div>
                <div class="settings-grid settings-address-grid">
                    <label>Straße<input name="street"></label><label>Hausnummer<input name="houseNumber"></label>
                    <label>PLZ<input name="postalCode"></label><label>Ort<input name="city"></label>
                </div>
            </div>
        </section>

        <section id="settings-finance" class="tab-panel settings-panel" role="tabpanel" data-settings-panel="finance" hidden>
            <div class="settings-panel-grid">
                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>Steuerangaben</h2><p class="muted">Steuerliche Behandlung und Angaben für die Dokumentausgabe.</p></div></div>
                    <div class="settings-grid">
                        <label>Steuernummer<input name="taxNumber"></label><label>Umsatzsteuer-ID<input name="vatId"></label>
                        <label>Steuerliche Behandlung<select name="taxMode"><option value="standard">Umsatzsteuer ausweisen</option><option value="exempt">Steuerfrei / kein Ausweis</option></select></label>
                        <label>Umsatzsteuer in %<input name="vatRate" inputmode="decimal"></label>
                        <label class="settings-span-2">Steuerhinweis<input name="taxNote" placeholder="Optionaler Hinweis bei steuerfreier Behandlung"></label>
                    </div>
                </div>
                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>Bankverbindung</h2><p class="muted">Bankdaten für den Fußbereich der Angebotsdokumente.</p></div></div>
                    <div class="settings-grid">
                        <label class="settings-span-2">Bank<input name="bankName"></label>
                        <label class="settings-span-2">IBAN<input name="iban"></label><label>BIC<input name="bic"></label>
                    </div>
                </div>
            </div>
        </section>

        <section id="settings-document" class="tab-panel settings-panel" role="tabpanel" data-settings-panel="document" hidden>
            <div class="settings-panel-grid">
                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>Logo und Akzentfarbe</h2><p class="muted">Erscheinungsbild aller PDF-Dokumente.</p></div></div>
                    <div class="settings-logo-layout settings-logo-layout-compact">
                        <div class="settings-grid settings-grid-single">
                            <label>Firmenlogo<input id="company-logo" type="file" accept="image/png,image/jpeg"><small>PNG (verlustfrei, mit Transparenz) oder JPEG, maximal 1 MB; wird proportional eingepasst.</small></label>
                            <label>Akzentfarbe<input name="accentColor" type="color"><small>Für Titel, Überschriften und Linien; dunkle Farben bleiben im Schwarz-Weiß-Druck lesbar.</small></label>
                        </div>
                        <div class="settings-logo-box"><span>Aktuelles Logo</span><div id="logo-preview"></div></div>
                    </div>
                </div>
                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>Typografie</h2><p class="muted">Gilt für alle PDF-Dokumente.</p></div></div>
                    <div class="settings-grid">
                        <label>Schriftart<select name="pdfFont"><?php foreach (($pdfFonts ?? []) as $value => $label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
                        <label>Schriftgröße<select name="baseFontSize"><option value="9">Standard (9 pt)</option><option value="9.5">Etwas größer (9,5 pt)</option><option value="10">Groß (10 pt)</option><option value="10.5">Sehr groß (10,5 pt)</option></select></label>
                        <small class="muted settings-span-2">Noto Sans wird eingebettet und sieht überall gleich aus. Die Größe gilt für Positionen und Tabellen; Fließtext und Überschriften wachsen mit.</small>
                    </div>
                </div>

                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>PDF-Vorlagen</h2><p class="muted">„Klassisch“: Geschäftsbrief für Fensterumschläge (DIN 5008 Form B). „Kompakt“: platzsparend für digitalen Versand und Nachweise. Beim Export lässt sich die Vorlage einmalig abweichend wählen.</p></div></div>
                    <div class="settings-grid settings-pdf-templates">
<?php foreach (($pdfTypes ?? []) as $pdfType => $pdfLabel): ?>
                        <label><?= $escape($pdfLabel) ?><select data-pdf-template="<?= $escape($pdfType) ?>"><?php foreach (['classic' => 'Klassisch', 'compact' => 'Kompakt'] as $value => $label): ?><option value="<?= $value ?>"<?= (($pdfTemplates[$pdfType] ?? '') === $value) ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<?php endforeach; ?>
                    </div>
                </div>
                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>Dokumentinhalt</h2><p class="muted">Sichtbare Bereiche und zusätzliche Ausgaben festlegen.</p></div></div>
                    <div class="settings-switches settings-switches-single">
                        <label class="settings-switch"><input name="showHeader" type="checkbox"><span><strong>Kopfbereich anzeigen</strong><small>Logo bzw. Firmenname im Dokumentkopf</small></span></label>
                        <label class="settings-switch"><input name="showFooter" type="checkbox"><span><strong>Fußbereich anzeigen</strong><small>Firmen-, Steuer- und Bankangaben</small></span></label>
                        <label class="settings-switch"><input name="showProjectInfo" type="checkbox"><span><strong>Beleg- und Objektangaben anzeigen</strong><small>Belegnummer, Datum, Objektnummer und Objekt</small></span></label>
                        <label class="settings-switch"><input name="showEmptyTitles" type="checkbox"><span><strong>Leere Titel anzeigen</strong><small>Titel ohne Positionen in die Ausgabe aufnehmen</small></span></label>
                        <label class="settings-switch"><input name="showTitleSummary" type="checkbox"><span><strong>Titelübersicht als Abschlussseite</strong><small>Haupttitel mit Nettosummen am Angebotsende (ab zwei Titeln)</small></span></label>
                    </div>
                </div>

                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>PDF-Vorschau</h2><p class="muted">Erfundene Empfänger und Positionen mit Ihren gespeicherten Angaben und Angebotsbedingungen. Änderungen vorher speichern.</p></div></div>
                    <div class="settings-pdf-preview">
                        <label>Dokumentart<select data-pdf-preview-kind><?php foreach (($pdfSampleKinds ?? []) as $value => $label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
                        <a class="button button-light" href="/api/settings/pdf-preview?kind=offer&amp;layout=classic" data-pdf-preview="classic" target="_blank" rel="noopener" data-icon="file-down">Klassisch</a>
                        <a class="button button-light" href="/api/settings/pdf-preview?kind=offer&amp;layout=compact" data-pdf-preview="compact" target="_blank" rel="noopener" data-icon="file-down">Kompakt</a>
                    </div>
                </div>
                <div class="card settings-section">
                    <div class="settings-section-heading"><div><h2>Dateiname und Fußtext</h2><p class="muted">Benennung heruntergeladener PDFs und optionaler Zusatztext.</p></div></div>
                    <div class="settings-grid settings-grid-single">
                        <label>Dateinamenvorlage<input name="fileNamePattern" maxlength="150" placeholder="{JJJJ}-{MM}-{TT}_{DOKUMENTTYP}_{DOKUMENTNUMMER}"><small>Platzhalter: {JJJJ}, {MM}, {TT}, {DOKUMENTTYP}, {DOKUMENTNUMMER}</small></label>
                        <label>Zusätzlicher Fußtext<textarea name="footerText" rows="2"></textarea></label>
                    </div>
                </div>
            </div>
        </section>

        <section id="settings-terms" class="tab-panel settings-panel" role="tabpanel" data-settings-panel="terms" hidden>
            <div class="card settings-section">
                <div class="settings-section-heading"><div><h2>Gültigkeit</h2><p class="muted">Standardvorgabe für neu ausgegebene Angebote.</p></div></div>
                <div class="settings-grid settings-validity-grid">
                    <label>Gültigkeit<select name="validityMode"><option value="duration">Gültigkeitsdauer</option><option value="date">Festes Datum</option></select></label>
                    <label data-validity-duration>Gültigkeitsdauer in Tagen<input name="validityDays" type="number" min="1" max="3650"></label>
                    <label data-validity-date>Gültig bis<input name="validityDate" type="date"></label>
                </div>
            </div>
            <div class="card settings-section">
                <div class="settings-section-heading"><div><h2>Standardtexte</h2><p class="muted">Diese Texte können in einzelnen Angeboten überschrieben werden.</p></div></div>
                <div class="settings-text-grid">
                    <label>Einleitung<textarea name="introText" rows="4"></textarea></label><label>Schlusstext<textarea name="closingText" rows="4"></textarea></label>
                    <label>Zahlungsbedingungen<textarea name="paymentTerms" rows="3"></textarea></label><label>Zusätzliche Angebotsbedingungen / Hinweise<textarea name="additionalTerms" rows="3"></textarea></label>
                </div>
            </div>
        </section>
<?php if (isset($moduleEnabled) && $moduleEnabled('invoicing')): ?>
        <section id="settings-invoice-terms" class="tab-panel settings-panel" role="tabpanel" data-settings-panel="invoice-terms" hidden>
            <div class="card settings-section">
                <div class="settings-section-heading"><div><h2>Rechnungsbedingungen</h2><p class="muted">Vorgaben für in Calight erstellte Rechnungen. Sie können beim Erstellen jeder Rechnung angepasst werden; bereits erstellte Rechnungen bleiben unverändert.</p></div></div>
                <div class="settings-grid">
                    <label>Zahlungsziel in Tagen<input name="invoicePaymentDays" type="number" min="0" max="365"></label>
                    <label class="check-inline"><input type="checkbox" name="invoiceShowLongTexts"><span>Positionslangtexte auf Rechnungen anzeigen<br><small class="muted">Kurztexte, Positionsnummern, Mengen, Einheiten und Preise bleiben immer erhalten. Gilt nur für eigene Rechnungen; beim Erstellen einmalig änderbar.</small></span></label>
                </div>
                <div class="settings-text-grid">
                    <label>Einleitung<textarea name="invoiceIntroText" rows="3"></textarea></label><label>Schlusstext<textarea name="invoiceClosingText" rows="3"></textarea></label>
                    <label>Zahlungsbedingungen<textarea name="invoicePaymentTerms" rows="3" placeholder="z. B. Skontoregelung"></textarea></label><label>Hinweise<textarea name="invoiceNotes" rows="3"></textarea></label>
                </div>
                <p class="muted"><?= $escape(\App\Application\ModuleService::E_INVOICE_NOTE) ?></p>
            </div>
        </section>
<?php endif; ?>
    </form>
</div>
</div>
<script src="/assets/settings.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/settings.js')) ?>" defer></script>
