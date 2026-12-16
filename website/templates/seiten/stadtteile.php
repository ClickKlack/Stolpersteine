<?php
use Stolpersteine\Website\Bildnachweis;
use Stolpersteine\Website\Bilder;
/** @var array $stadtteile */
use Stolpersteine\Website\Links;
?>
<h1><?= e($titel) ?></h1>
<p class="einleitung">Stolpersteine liegen in <?= mz(count($stadtteile), 'Stadtteil', 'Stadtteilen') ?>.</p>
<ul class="stadtteil-raster">
    <?php foreach ($stadtteile as $st): ?>
        <li>
            <a href="<?= e(Links::stadtteil($st['name'])) ?>" class="stadtteil-kachel">
                <?php $kb = $st['ortfoto'] ? Bilder::fuerOrtfoto($st['ortfoto'], '') : null; if ($kb): ?>
                    <img src="<?= e($kb['klein']) ?>" srcset="<?= e($kb['srcset_kachel']) ?>" sizes="(min-width: 40rem) 16rem, calc(100vw - 2rem)" alt="" loading="lazy" decoding="async">
                <?php endif; ?>
                <span class="stadtteil-name"><?= e($st['name']) ?></span>
                <span class="gedaempft"><?= mz((int) $st['steine'], 'Stein', 'Steine') ?><?= (int) $st['schwellen'] > 0 ? ' · ' . mz((int) $st['schwellen'], 'Schwelle', 'Schwellen') : '' ?> · <?= mz((int) $st['orte'], 'Ort', 'Orte') ?> · <?= mz((int) $st['personen'], 'Person', 'Personen') ?></span><?php if ($kb): ?><small class="stadtteil-nachweis"><span class="nachweis"><?= e(Bildnachweis::text($kb['nachweis'])) ?></span></small><?php endif; ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>
