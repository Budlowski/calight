<?php
$title=$project['name'];$contentClass='content-wide';
$typeLabels=\App\Application\CustomerProjectService::OBJECT_TYPE_LABELS;
$statusLabels=\App\Application\CustomerProjectService::STATUS_LABELS;
?>
<div id="customer-project-detail" class="detail-page" data-kind="project" data-id="<?= $escape($project['id']) ?>" data-csrf="<?= $escape($csrfToken) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation"><ol><li><a href="/projects">Objekte</a></li><li><a href="/projects/<?= $escape(rawurlencode($project['id'])) ?>"><?= $escape($project['name']) ?></a></li><li aria-current="page">Bearbeiten</li></ol></nav>
    <div class="page-heading"><div><span class="service-number"><?= $escape($project['projectNumber']?:'Ohne Objektnummer') ?></span><h1><?= $escape($project['name']) ?></h1><p class="muted">Objektstammdaten und Objektadresse bearbeiten. Kunden ergeben sich aus den Angeboten und Aufträgen.</p></div><?php if(\App\Http\Session::can('projects.write')): ?><div class="form-actions"><button class="button" type="submit" form="project-detail-form" data-shortcut-save data-icon="save" title="Speichern (Strg+S)">Speichern</button></div><?php endif; ?></div>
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
</div>
<script src="/assets/customer-project-detail.js?v=<?= $escape((string)filemtime(dirname(__DIR__,2).'/public/assets/customer-project-detail.js')) ?>" defer></script>
