<?php
/** @var array $stadtteile */
use Stolpersteine\Website\Links;
?>
<h1><?= e($titel) ?></h1>
<p class="einleitung">Stolpersteine liegen in <?= mz(count($stadtteile), 'Stadtteil', 'Stadtteilen') ?>.</p>
<ul class="stadtteil-raster">
    <?php foreach ($stadtteile as $st): ?>
        <li>
            <a href="<?= e(Links::stadtteil($st['name'])) ?>" class="stadtteil-kachel">
                <?php if ($st['ortfoto_id']): ?>
                    <img src="<?= e(Links::bild('ortfoto', (int) $st['ortfoto_id'], 320)) ?>" alt="" loading="lazy" decoding="async">
                <?php endif; ?>
                <span class="stadtteil-name"><?= e($st['name']) ?></span>
                <span class="gedaempft"><?= mz((int) $st['steine'], 'Stein', 'Steine') ?> · <?= mz((int) $st['orte'], 'Ort', 'Orte') ?> · <?= mz((int) $st['personen'], 'Person', 'Personen') ?></span>
            </a>
        </li>
    <?php endforeach; ?>
</ul>
