<?php
$title=$object['name'];$contentClass='content-wide';
$typeLabels=\App\Application\ObjectService::OBJECT_TYPE_LABELS;
$statusLabels=\App\Application\ObjectService::STATUS_LABELS;
$objectUrl='/objects/'.rawurlencode($object['id']);
$canWrite=\App\Http\Session::can('objects.write');
// Objektbezogene Ansprechpartner (Migration 0063): Suche bestehender Kontakte nur mit contacts.read.
$canAddContacts=$canWrite && \App\Http\Session::can('contacts.read');
$editorData=['object'=>$object,'contacts'=>$contacts,'roles'=>\App\Application\ObjectContacts::sortedRoleLabels(),'canAdd'=>$canAddContacts];
?>
<div id="object-editor" class="detail-page object-editor" data-kind="object" data-id="<?= $escape($object['id']) ?>" data-csrf="<?= $escape($csrfToken) ?>" data-return-url="<?= $escape($objectUrl) ?>">
    <script type="application/json" data-object-editor><?= json_encode($editorData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/objects">Objekte</a></li><li><a href="<?= $escape($objectUrl) ?>"><?= $escape($object['name']) ?></a></li><li aria-current="page">Bearbeiten</li></ol></nav>
    <div class="notice" data-message role="status" hidden></div>
    <form id="object-detail-form" class="card form-stack object-editor-card" novalidate>
        <h1><?= $escape($object['name']) ?> bearbeiten</h1>
        <div class="form-grid object-editor-grid">
            <label><span class="field-label">Objektnummer</span><input name="objectNumber" maxlength="100" readonly></label>
            <label><span class="field-label">Objektbezeichnung <span aria-hidden="true">*</span></span><input name="name" maxlength="200" required></label>
            <label><span class="field-label">Status</span><select name="status"><?php foreach($statusLabels as $value=>$label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
            <label><span class="field-label">Objekttyp</span><select name="objectType"><option value="">Ohne Objekttyp</option><?php foreach($typeLabels as $value=>$label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
            <label class="form-grid-wide"><span class="field-label">Beschreibung / interne Notizen</span><textarea name="description" rows="4" maxlength="10000"></textarea></label>
        </div>
        <fieldset class="object-editor-address">
            <legend>Objektadresse</legend>
            <div class="object-address-grid">
                <label class="object-address-street"><span class="field-label">Straße</span><input name="siteStreet" maxlength="200" autocomplete="address-line1"></label>
                <label><span class="field-label">Hausnummer</span><input name="siteHouseNumber" maxlength="30"></label>
                <label><span class="field-label">PLZ</span><input name="sitePostalCode" maxlength="20" autocomplete="postal-code"></label>
                <label><span class="field-label">Ort</span><input name="siteCity" maxlength="120" autocomplete="address-level2"></label>
                <label class="object-address-country"><span class="field-label">Land</span><input name="siteCountry" maxlength="100" autocomplete="country-name"></label>
            </div>
        </fieldset>
    </form>
    <section class="card object-contacts-editor" data-object-contacts aria-labelledby="object-contacts-heading">
        <div class="section-heading">
            <div><h2 id="object-contacts-heading"><span class="section-icon" data-icon="users" aria-hidden="true"></span>Ansprechpartner</h2><span class="muted">Rollen bestehender Kontakte an diesem Objekt.</span></div>
            <?php if($canAddContacts): ?><button class="button button-light" type="button" data-add-object-contact data-icon="plus">Ansprechpartner hinzufügen</button><?php endif; ?>
        </div>
        <div class="object-contact-search" data-object-contact-search hidden>
            <label><span class="field-label">Kontakt suchen</span>
                <div class="suggest-select"><input type="search" autocomplete="off" placeholder="Name, Organisation, Ort, E-Mail oder Telefon …"><button class="suggest-clear" type="button" aria-label="Suche leeren" hidden>×</button><div hidden></div></div></label>
        </div>
        <div data-object-contact-rows></div>
    </section>
    <p class="field-error" data-error role="alert" hidden></p>
    <?php if($canWrite): ?>
    <div class="form-actions contact-form-actions">
        <a class="button button-light" href="<?= $escape($objectUrl) ?>" data-cancel>Abbrechen</a>
        <button class="button" type="submit" form="object-detail-form" data-shortcut-save data-icon="save" title="Speichern (Strg+S)">Speichern</button>
    </div>
    <?php endif; ?>
</div>
<script src="/assets/object-editor.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/object-editor.js')) ?>" defer></script>
