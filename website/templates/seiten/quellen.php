<?php
/** @var array $dok_quellen @var array $nachweis_quellen @var array $gruppen @var int $eigene */
use Stolpersteine\Website\Links;
?>
<article class="textseite">
    <h1><?= e($titel) ?></h1>

    <h2>Biografien und Dokumente</h2>
    <p>Ausführliche Biografien und weitere Dokumente werden auf dieser Webseite nicht wiedergegeben, sondern immer beim Anbieter verlinkt.
       Durchsucht werden sie, damit Sie Biografien zu Orten und Ereignissen finden; in den Suchergebnissen erscheint nur ein kurzer Ausschnitt mit Quellenangabe.</p>
    <ul>
        <?php foreach ($dok_quellen as $q): ?>
            <li><?php if ($q['url']): ?><?= extern($q['url'], $q['name']) ?><?php else: ?><?= e($q['name']) ?><?php endif; ?>
                – <?= mz((int) $q['dokumente'], 'Dokument', 'Dokumente') ?>
                <?php if ($q['nutzungshinweis']): ?><br><span class="gedaempft"><?= e($q['nutzungshinweis']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
    <?php if ($bio_quelle): ?><p>Kurzbiografien ohne eigene Quellenangabe: <?= e($bio_quelle) ?>.</p><?php endif; ?>

    <?php if ($nachweis_quellen !== []): ?>
        <h2>Nachweise in Archiven</h2>
        <p>Zu vielen Personen verlinken wir Einträge in Gedenkbüchern, Archiven und Opferdatenbanken. Übernommen werden nur
           einzelne Angaben wie Signatur oder Bestand; Texte und Dokumente bleiben beim Anbieter.</p>
        <ul>
            <?php foreach ($nachweis_quellen as $q): ?>
                <li><?php if ($q['url']): ?><?= extern($q['url'], $q['name']) ?><?php else: ?><?= e($q['name']) ?><?php endif; ?>
                    – <?= mz((int) $q['nachweise'], 'Nachweis', 'Nachweise') ?>
                    <?php if ($q['nutzungshinweis']): ?><br><span class="gedaempft"><?= e($q['nutzungshinweis']) ?></span><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <h2>Fotos</h2>
    <?php if ($eigene > 0): ?>
        <p><?= mz($eigene, 'Foto stammt', 'Fotos stammen') ?> von <?= e($eigen_name) ?><?php if ($eigen_lizenz): ?>
            (Lizenz: <?= $eigen_lizenz_url ? extern($eigen_lizenz_url, $eigen_lizenz) : e($eigen_lizenz) ?>)<?php endif; ?>.</p>
    <?php endif; ?>
    <p>Fotos anderer Urheberinnen und Urheber stammen von Wikimedia Commons und stehen unter freien Lizenzen.
       Ausschnitte (einzelne Steine aus einem Foto des Verlegeorts) sind Bearbeitungen und als solche gekennzeichnet.</p>
    <?php foreach ($gruppen as $g): ?>
        <details class="nachweisgruppe">
            <summary><strong><?= e($g['autor']) ?></strong> · <?= e($g['lizenz']) ?> · <?= mz(count($g['bilder']), 'Foto', 'Fotos') ?></summary>
            <?php if ($g['lizenz_url']): ?><p><?= extern($g['lizenz_url'], 'Lizenztext ' . $g['lizenz']) ?></p><?php endif; ?>
            <ul class="spaltenliste">
                <?php foreach ($g['bilder'] as $b): ?>
                    <li><a href="<?= e($b['typ'] === 'stein' ? '/stein/' . (int) $b['link_id'] : '/ort/' . (int) $b['link_id']) ?>"><?= e($b['bezug']) ?></a>
                        <?php if ($b['wikimedia_commons']): ?>· <a href="https://commons.wikimedia.org/wiki/File:<?= e(rawurlencode(str_replace(' ', '_', $b['wikimedia_commons']))) ?>" target="_blank" rel="noopener">Datei</a><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endforeach; ?>

    <h2>Karten</h2>
    <p>Kartendaten © <?= extern('https://www.openstreetmap.org/copyright', 'OpenStreetMap-Mitwirkende') ?>, verfügbar unter der Open Database License.</p>

    <h2>Software und Schriften</h2>
    <p>Leaflet und Leaflet.markercluster (BSD-2/MIT), Alpine.js (MIT), Schrift Source Serif 4 (SIL Open Font License).</p>
</article>
