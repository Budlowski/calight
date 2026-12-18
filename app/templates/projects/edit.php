<?php
$title=$project['name'];$contentClass='content-wide';
$typeLabels=\App\Application\CustomerProjectService::OBJECT_TYPE_LABELS;
$statusLabels=\App\Application\CustomerProjectService::STATUS_LABELS;
$projectUrl='/projects/'.rawurlencode($project['id']);
$canWrite=\App\Http\Session::can('projects.write');
// Objektbezogene Ansprechpartner (Migration 0063): Suche bestehender Kontakte nur mit contacts.read.
$canAddContacts=$canWrite && \App\Http\Session::can('contacts.read');
$editorData=['project'=>$project,'contacts'=>$contacts,'roles'=>\App\Application\ProjectContacts::sortedRoleLabels(),'canAdd'=>$canAddContacts];
?>
<div id="customer-project-detail" class="detail-page project-editor" data-kind="project" data-id="<?= $escape($project['id']) ?>" data-csrf="<?= $escape($csrfToken) ?>" data-return-url="<?= $escape($projectUrl) ?>">
    <script type="application/json" data-project-editor><?= json_encode($editorData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/projects">Objekte</a></li><li><a href="<?= $escape($projectUrl) ?>"><?= $escape($project['name']) ?></a></li><li aria-current="page">Bearbeiten</li></ol></nav>
    <div class="notice" data-message role="status" hidden></div>
    <form id="project-detail-form" class="card form-stack project-editor-card" novalidate>
        <h1><?= $escape($project['name']) ?> bearbeiten</h1>
        <div class="form-grid project-editor-grid">
            <label><span class="field-label">Objektnummer</span><input name="projectNumber" maxlength="100" readonly></label>
            <label><span class="field-label">Objektbezeichnung <span aria-hidden="true">*</span></span><input name="name" maxlength="200" required></label>
            <label><span class="field-label">Status</span><select name="status"><?php foreach($statusLabels as $value=>$label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
            <label><span class="field-label">Objekttyp</span><select name="objectType"><option value="">Ohne Objekttyp</option><?php foreach($typeLabels as $value=>$label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
            <label class="form-grid-wide"><span class="field-label">Beschreibung / interne Notizen</span><textarea name="description" rows="4" maxlength="10000"></textarea></label>
        </div>
        <fieldset class="project-editor-address">
            <legend>Objektadresse</legend>
            <div class="project-address-grid">
                <label class="project-address-street"><span class="field-label">Straße</span><input name="siteStreet" maxlength="200" autocomplete="address-line1"></label>
                <label><span class="field-label">Hausnummer</span><input name="siteHouseNumber" maxlength="30"></label>
                <label><span class="field-label">PLZ</span><input name="sitePostalCode" maxlength="20" autocomplete="postal-code"></label>
                <label><span class="field-label">Ort</span><input name="siteCity" maxlength="120" autocomplete="address-level2"></label>
                <label class="project-address-country"><span class="field-label">Land</span><input name="siteCountry" maxlength="100" autocomplete="country-name"></label>
            </div>
        </fieldset>
    </form>
    <section class="card project-contacts-editor" data-project-contacts aria-labelledby="project-contacts-heading">
        <div class="section-heading">
            <div><h2 id="project-contacts-heading"><span class="section-icon" data-icon="users" aria-hidden="true"></span>Ansprechpartner</h2><span class="muted">Rollen bestehender Kontakte an diesem Objekt.</span></div>
            <?php if($canAddContacts): ?><button class="button button-light" type="button" data-add-project-contact data-icon="plus">Ansprechpartner hinzufügen</button><?php endif; ?>
        </div>
        <div class="project-contact-search" data-project-contact-search hidden>
            <label><span class="field-label">Kontakt suchen</span>
                <div class="suggest-select"><input type="search" autocomplete="off" placeholder="Name, Organisation, Ort, E-Mail oder Telefon …"><button class="suggest-clear" type="button" aria-label="Suche leeren" hidden>×</button><div hidden></div></div></label>
        </div>
        <div data-project-contact-rows></div>
    </section>
    <p class="field-error" data-error role="alert" hidden></p>
    <?php if($canWrite): ?>
    <div class="form-actions contact-form-actions">
        <a class="button button-light" href="<?= $escape($projectUrl) ?>" data-cancel>Abbrechen</a>
        <button class="button" type="submit" form="project-detail-form" data-shortcut-save data-icon="save" title="Speichern (Strg+S)">Speichern</button>
    </div>
    <?php endif; ?>
</div>
<script src="/assets/customer-project-detail.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/customer-project-detail.js')) ?>" defer></script>
