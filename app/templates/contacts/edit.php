<?php
// Kontakteditor (Phase 4.2) für Personen und Organisationen. Neuanlage unter /contacts/new,
// Bearbeitung unter /contacts/{id}/edit. Die Felder baut contact-editor.js aus der Editorsicht der
// vCard auf; nicht bearbeitete vCard-Eigenschaften bleiben serverseitig unverändert erhalten.
use App\Http\Session;

$isNew = $contact === null;
$newLabel = match ($initialRole) { 'customer' => 'Kunde anlegen', 'supplier' => 'Lieferant anlegen', default => 'Kontakt anlegen' };
$title = $isNew ? $newLabel : $contact['displayName'] . ' bearbeiten';
$contentClass = 'content-wide';
$writableBooks = array_values(array_filter($books, static fn (array $book): bool => $book['canWrite']));
$defaultBook = $writableBooks[0]['id'] ?? '';
foreach ($writableBooks as $book) { if ($book['isDefault']) { $defaultBook = $book['id']; } }
// Phase 4.4.3: externe Bücher ohne Schreibmöglichkeit sichtbar, aber nicht wählbar.
$readOnlyExternal = array_values(array_filter($books, static fn (array $book): bool => !$book['canWrite'] && $book['kind'] === 'carddav'));
$externalEdit = !$isNew && ($contact['book']['kind'] ?? 'local') === 'carddav';
$canRoles = Session::can('contacts.roles');
$backUrl = $isNew ? ($relateTo !== null ? '/contacts/' . rawurlencode($relateTo['id']) . '#relations' : '/contacts') : '/contacts/' . rawurlencode($contact['id']);
?>
<div id="contact-editor" class="record-detail-page contact-editor" data-csrf="<?= $escape($csrfToken) ?>"
    data-contact="<?= $escape(json_encode($contact, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
    data-initial-kind="<?= $escape($initialKind) ?>" data-back-url="<?= $escape($backUrl) ?>">
    <nav class="breadcrumb" aria-label="Brotkrümelnavigation">
        <ol>
            <li><a href="/contacts">Kontakte</a></li>
            <?php if (!$isNew): ?><li><a href="<?= $escape($backUrl) ?>"><?= $escape($contact['displayName']) ?></a></li><?php endif; ?>
            <?php if ($isNew && $relateTo !== null): ?><li><a href="<?= $escape($backUrl) ?>"><?= $escape($relateTo['displayName']) ?></a></li><?php endif; ?>
            <li aria-current="page"><?= $isNew ? 'Neuer Kontakt' : 'Bearbeiten' ?></li>
        </ol>
    </nav>

    <form class="contact-editor-form" data-contact-form novalidate>
        <section class="card form-stack">
            <div class="section-heading">
                <h1><?= $isNew ? ($relateTo !== null ? 'Neue Person für ' . $escape($relateTo['displayName']) : $escape($newLabel)) : $escape($contact['displayName']) . ' bearbeiten' ?></h1>
            </div>
            <div class="contact-master">
                <div class="contact-photo-editor">
                    <span class="field-label">Kontaktbild</span>
                    <div class="contact-photo-row">
                        <span class="contact-photo" data-photo-preview aria-hidden="true"></span>
                        <div class="contact-section-actions">
                            <button class="button button-light button-small" type="button" data-photo-pick data-icon="image-plus">Bild wählen</button>
                            <button class="button button-light button-small" type="button" data-photo-clear data-icon="image-off" hidden>Bild entfernen</button>
                        </div>
                        <input type="file" accept="image/jpeg,image/png,image/gif" data-photo-file hidden>
                    </div>
                    <small class="muted" data-photo-hint>JPEG, PNG oder GIF, höchstens 10 MiB. Wird mit „<?= $isNew ? 'Anlegen' : 'Speichern' ?>“ übernommen; „Abbrechen“ verwirft die Änderung.</small>
                </div>
                <div class="contact-master-fields form-stack">
                    <div class="segmented contact-kind-switch" role="radiogroup" aria-label="Art des Kontakts">
                        <label><input type="radio" name="kind" value="individual"> <span data-icon="user">Person</span></label>
                        <label><input type="radio" name="kind" value="org"<?= $relateTo !== null ? ' disabled' : '' ?>> <span data-icon="building">Organisation</span></label>
                    </div>
                    <div class="form-grid contact-name-grid" data-person-fields>
                        <label><span class="field-label">Anrede / Titel</span><input name="prefix" maxlength="200" autocomplete="honorific-prefix"></label>
                        <span aria-hidden="true"></span>
                        <label><span class="field-label">Vorname</span><input name="given_name" maxlength="200" autocomplete="given-name"></label>
                        <label><span class="field-label">Nachname</span><input name="family_name" maxlength="200" autocomplete="family-name"></label>
                        <label><span class="field-label">Organisation</span><input name="organization_person" maxlength="200" autocomplete="organization"></label>
                        <label><span class="field-label">Funktion / Position</span><input name="title" maxlength="200" autocomplete="organization-title"></label>
                    </div>
                    <div class="form-grid" data-org-fields hidden>
                        <label class="form-grid-wide"><span class="field-label">Name der Organisation <span aria-hidden="true">*</span></span><input name="organization_org" maxlength="200" autocomplete="organization"></label>
                    </div>
                    <details class="contact-optional" data-display-name-details>
                        <summary>Anzeigename anpassen</summary>
                        <label><span class="field-label">Anzeigename</span><input name="formatted_name" maxlength="200" data-formatted-name><small class="muted">Leer lassen: wird aus Name bzw. Organisation gebildet.</small></label>
                    </details>
                </div>
            </div>
        </section>

        <div class="contact-editor-columns contact-editor-wide">
            <div class="contact-editor-column">
                <section class="card form-stack">
                    <h2>Telefon</h2>
                    <div class="contact-multi" data-list="phones"></div>
                    <button class="button button-light button-small" type="button" data-add="phones" data-icon="plus">Telefonnummer hinzufügen</button>
                </section>
                <section class="card form-stack">
                    <h2>E-Mail</h2>
                    <div class="contact-multi" data-list="emails"></div>
                    <button class="button button-light button-small" type="button" data-add="emails" data-icon="plus">E-Mail-Adresse hinzufügen</button>
                </section>
            </div>
            <div class="contact-editor-column">
                <section class="card form-stack">
                    <h2>Weitere Angaben</h2>
                    <div class="contact-multi" data-list="websites"></div>
                    <button class="button button-light button-small" type="button" data-add="websites" data-icon="plus">Website hinzufügen</button>
                    <label><span class="field-label">Kategorien</span><input name="categories" maxlength="1000" placeholder="z. B. Architekt, Stammkunde"><small class="muted">Mehrere Kategorien mit Komma trennen.</small></label>
                    <label><span class="field-label">Notiz</span><textarea name="note" rows="4" maxlength="5000"></textarea></label>
                    <p class="muted contact-hint" data-other-properties hidden data-icon="info"></p>
                </section>
            </div>
        </div>

        <section class="card form-stack contact-editor-wide">
            <h2>Anschriften</h2>
            <div class="contact-multi" data-list="addresses"></div>
            <button class="button button-light button-small" type="button" data-add="addresses" data-icon="plus">Anschrift hinzufügen</button>
        </section>

        <?php if ($isNew): ?>
            <section class="card form-stack contact-editor-wide">
                <h2>Zuordnung</h2>
                <?php if (count($writableBooks) > 1 || ($writableBooks !== [] && $readOnlyExternal !== [])): ?>
                    <label><span class="field-label">Kontaktbuch</span><select name="book_id" data-book-select>
                        <?php foreach ($writableBooks as $book): ?><option value="<?= $escape($book['id']) ?>" data-kind="<?= $escape($book['kind']) ?>"<?= $book['id'] === $defaultBook ? ' selected' : '' ?>><?= $escape($book['name']) ?><?= $book['kind'] === 'carddav' ? ' (CardDAV)' : '' ?></option><?php endforeach; ?>
                        <?php foreach ($readOnlyExternal as $book): ?><option value="" disabled title="<?= $escape((string) ($book['readOnlyReason'] ?? '')) ?>"><?= $escape($book['name']) ?> (CardDAV, schreibgeschützt)</option><?php endforeach; ?>
                    </select><small class="muted" data-book-hint hidden>Der Kontakt wird direkt auf dem CardDAV-Server angelegt. Geschäftsrollen und interne Angaben bleiben nur in Calight.</small></label>
                <?php elseif ($writableBooks !== []): ?>
                    <input type="hidden" name="book_id" value="<?= $escape($writableBooks[0]['id']) ?>">
                <?php endif; ?>
                <?php if ($relateTo !== null): ?>
                    <input type="hidden" name="relate_to" value="<?= $escape($relateTo['id']) ?>">
                    <div class="form-grid">
                        <label><span class="field-label">Funktion bei <?= $escape($relateTo['displayName']) ?></span><input name="relation_function" maxlength="200" placeholder="z. B. Bauleitung"></label>
                        <label class="check-inline"><input type="checkbox" name="relation_primary"> Hauptansprechpartner</label>
                    </div>
                <?php elseif ($canRoles): ?>
                    <div class="contact-role-choice">
                        <label class="check-inline"><input type="checkbox" name="customer_role"<?= $initialRole === 'customer' ? ' checked' : '' ?>> Als Kunde führen <small class="muted">(Kundennummer aus dem Nummernkreis)</small></label>
                        <label class="check-inline"><input type="checkbox" name="supplier_role"<?= $initialRole === 'supplier' ? ' checked' : '' ?>> Als Lieferant führen <small class="muted">(Lieferantennummer aus dem Nummernkreis)</small></label>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($externalEdit): ?>
            <p class="muted contact-hint contact-editor-wide" data-icon="info">Änderungen werden direkt im externen Kontaktbuch „<?= $escape((string) $contact['book']['name']) ?>“ auf dem CardDAV-Server gespeichert. „Abbrechen“ überträgt nichts.</p>
        <?php endif; ?>
        <p class="field-error contact-editor-wide" data-form-error role="alert" hidden></p>
        <div class="contact-conflict contact-editor-wide" data-conflict hidden></div>
        <div class="form-actions contact-form-actions contact-editor-wide">
            <a class="button button-light" href="<?= $escape($backUrl) ?>" data-cancel>Abbrechen</a>
            <button class="button" type="submit" data-icon="save"><?= $isNew ? $escape($newLabel) : 'Speichern' ?></button>
        </div>
    </form>
</div>
<script src="/assets/contacts.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/contacts.js')) ?>" defer></script>
<script src="/assets/contact-editor.js?v=<?= $escape((string) filemtime(dirname(__DIR__, 2) . '/public/assets/contact-editor.js')) ?>" defer></script>
