<?php
/** @var array $gruppen @var int $anzahl */
use Stolpersteine\Website\Format;
?>
<h1><?= e($titel) ?></h1>
<p class="einleitung"><?= zahl($anzahl) ?> Menschen, an die Stolpersteine und Stolperschwellen erinnern. Ein Klick auf den Namen führt zum Stolperstein bzw. zur Seite der Person.</p>

<nav class="alphabet" aria-label="Buchstaben">
    <ul>
        <?php foreach (array_keys($gruppen) as $b): ?><li><a href="#buchstabe-<?= e($b) ?>"><?= e($b) ?></a></li><?php endforeach; ?>
    </ul>
</nav>

<?php foreach ($gruppen as $buchstabe => $liste): ?>
    <section class="register" id="buchstabe-<?= e($buchstabe) ?>">
        <h2><?= e($buchstabe) ?></h2>
        <ul class="registerliste">
            <?php foreach ($liste as $pers): ?>
                <li>
                    <a href="<?= e($pers['link']) ?>"><?= e(Format::nameRegister($pers)) ?></a>
                    <?php if (!empty($pers['geburtsname'])): ?><span class="gedaempft">geb. <?= e($pers['geburtsname']) ?></span><?php endif; ?>
                    <span class="registerliste-daten"><?= e(Format::lebensdaten($pers)) ?></span>
                    <span class="registerliste-ort"><?= $pers['schwelle'] !== null ? 'Stolperschwelle ' . e($pers['schwelle']) . ', ' : '' ?><?= e(Format::adresse($pers)) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
