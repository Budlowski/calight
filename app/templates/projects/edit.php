<?php
$title=$project['name'];$contentClass='content-wide';
$typeLabels=\App\Application\CustomerProjectService::OBJECT_TYPE_LABELS;
$statusLabels=\App\Application\CustomerProjectService::STATUS_LABELS;
$projectUrl='/projects/'.rawurlencode($project['id']);
$canWrite=\App\Http\Session::can('projects.write');
// Objektbezogene Ansprechpartner (Migration 0063): Suche bestehender Kontakte nur mit contacts.read.
$canAddContacts=$canWrite && \App\Http\Session::can('contacts.read');
$editorData=['project'=>$project,'contacts'=>$contacts,'roles'=>\App\Application\ProjectContacts::ROLE_LABELS,'canAdd'=>$canAddContacts];
?>
<div id="customer-project-detail" class="detail-page" data-kind="project" data-id="<?= $escape($project['id']) ?>" data-csrf="<?= $escape($csrfToken) ?>" data-return-url="<?= $escape($projectUrl) ?>">
    <script type="application/json" data-project-editor><?= json_encode($editorData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/projects">Objekte</a></li><li><a href="/projects/<?= $escape(rawurlencode($project['id'])) ?>"><?= $escape($project['name']) ?></a></li><li aria-current="page">Bearbeiten</li></ol></nav>
    <div class="page-heading"><div><span class="service-number"><?= $escape($project['projectNumber']?:'Ohne Objektnummer') ?></span><h1><?= $escape($project['name']) ?></h1><p class="muted">Objektstammdaten und Objektadresse bearbeiten. Kunden ergeben sich aus den Angeboten und Aufträgen.</p></div><?php if($canWrite): ?><div class="form-actions"><a class="button button-light" href="<?= $escape($projectUrl) ?>" data-cancel>Abbrechen</a><button class="button" type="submit" form="project-detail-form" data-shortcut-save data-icon="save" title="Speichern (Strg+S)">Speichern</button></div><?php endif; ?></div>
    <div class="notice" data-message role="status" hidden></div>
    <form id="project-detail-form" class="card form-stack detail-form-card" novalidate>
        <div class="form-grid project-head-grid">
            <label>Objektnummer<input name="projectNumber" maxlength="100" readonly></label>
            <label>Objektbezeichnung <span aria-hidden="true">*</span><input name="name" maxlength="200" required></label>
            <label>Status<select name="status"><?php foreach($statusLabels as $value=>$label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
        </div>
        <div class="form-grid">
            <label>Objekttyp (optional)<select name="objectType"><option value="">Ohne Objekttyp</option><?php foreach($typeLabels as $value=>$label): ?><option value="<?= $escape($value) ?>"><?= $escape($label) ?></option><?php endforeach; ?></select></label>
        </div>
        <label>Beschreibung / interne Notizen<textarea name="description" rows="3" maxlength="10000"></textarea></label>
        <h2>Objektadresse</h2>
        <div class="address-grid"><label>Straße<input name="siteStreet" maxlength="200"></label><label>Hausnummer<input name="siteHouseNumber" maxlength="30"></label><label>PLZ<input name="sitePostalCode" maxlength="20"></label><label>Ort<input name="siteCity" maxlength="120"></label><label>Land<input name="siteCountry" maxlength="100"></label></div>
        <p class="field-error" data-error hidden></p>
    </form>
    <section class="card project-contacts-editor" data-project-contacts aria-labelledby="project-contacts-heading">
        <div class="section-heading">
            <div><h2 id="project-contacts-heading">Ansprechpartner</h2><span class="muted">Objektbezogene Rollen bestehender Kontakte; werden mit dem Objekt gespeichert. Kunden ergeben sich weiterhin aus Angeboten und Aufträgen.</span></div>
            <?php if($canAddContacts): ?><button class="button button-light" type="button" data-add-project-contact data-icon="plus">Ansprechpartner hinzufügen</button><?php endif; ?>
        </div>
        <div class="project-contact-search" data-project-contact-search hidden>
            <label><span class="field-label">Kontakt suchen</span>
                <div class="suggest-select"><input type="search" autocomplete="off" placeholder="Name, Organisation, Ort, E-Mail oder Telefon …"><button class="suggest-clear" type="button" aria-label="Suche leeren" hidden>×</button><div hidden></div></div></label>
        </div>
        <div data-project-contact-rows></div>
    </section>
</div>
<script src="/assets/customer-project-detail.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/customer-project-detail.js')) ?>" defer></script>
