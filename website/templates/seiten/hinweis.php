<?php
/** @var ?array $bezug @var int $stein_id @var int $ort_id @var array $fehler @var array $werte @var bool $gesendet @var string $zeitmarke */
?>
<article class="textseite">
    <h1>Hinweis senden</h1>
    <?php if ($gesendet): ?>
        <p class="erfolg" role="status">Vielen Dank! Ihr Hinweis ist eingegangen und wird von der Redaktion geprüft.</p>
        <?php if ($bezug): ?><p><a href="<?= e($bezug['url']) ?>">Zurück zu <?= e($bezug['text']) ?></a></p><?php else: ?><p><a href="/">Zur Startseite</a></p><?php endif; ?>
    <?php else: ?>
        <p>Haben Sie einen Fehler entdeckt, kennen Sie weitere Informationen oder Fotos? Schreiben Sie uns.
           Name und E-Mail-Adresse sind freiwillig; mit E-Mail-Adresse können wir bei Rückfragen antworten.</p>
        <?php if ($bezug): ?><p>Ihr Hinweis bezieht sich auf: <a href="<?= e($bezug['url']) ?>"><?= e($bezug['text']) ?></a></p><?php endif; ?>

        <form class="formular" action="/hinweis" method="post" novalidate>
            <input type="hidden" name="stein" value="<?= (int) $stein_id ?>">
            <input type="hidden" name="ort" value="<?= (int) $ort_id ?>">
            <input type="hidden" name="zeitmarke" value="<?= e($zeitmarke) ?>">
            <div class="honigtopf" aria-hidden="true">
                <label>Webseite (bitte leer lassen) <input type="text" name="webseite" tabindex="-1" autocomplete="off"></label>
            </div>

            <label for="hinweis-text">Ihr Hinweis <span class="pflicht">(Pflichtfeld)</span></label>
            <textarea id="hinweis-text" name="text" rows="7" required maxlength="5000"
                      <?= isset($fehler['text']) ? 'aria-invalid="true" aria-describedby="fehler-text"' : '' ?>><?= e($werte['text'] ?? '') ?></textarea>
            <?php if (isset($fehler['text'])): ?><p class="fehlermeldung" id="fehler-text"><?= e($fehler['text']) ?></p><?php endif; ?>

            <label for="hinweis-name">Name (freiwillig)</label>
            <input id="hinweis-name" name="name" maxlength="255" autocomplete="name" value="<?= e($werte['name'] ?? '') ?>">

            <label for="hinweis-email">E-Mail-Adresse (freiwillig, für Rückfragen)</label>
            <input id="hinweis-email" name="email" type="email" maxlength="255" autocomplete="email" value="<?= e($werte['email'] ?? '') ?>"
                   <?= isset($fehler['email']) ? 'aria-invalid="true" aria-describedby="fehler-email"' : '' ?>>
            <?php if (isset($fehler['email'])): ?><p class="fehlermeldung" id="fehler-email"><?= e($fehler['email']) ?></p><?php endif; ?>

            <p class="gedaempft">Ihre Angaben werden nur zur Bearbeitung des Hinweises gespeichert. <a href="/datenschutz">Datenschutz</a></p>
            <button type="submit">Hinweis senden</button>
        </form>
    <?php endif; ?>
</article>
