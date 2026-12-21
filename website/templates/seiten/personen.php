<?php
/** @var array $gruppen @var int $anzahl */
use Stolpersteine\Website\Format;
?>
<h1><?= e($titel) ?></h1>
<p class="einleitung"><?= zahl($anzahl) ?> Menschen, an die Stolpersteine und Stolperschwellen erinnern. Ein Klick auf den Namen führt zum Stolperstein bzw. zur Seite der Person.</p>

<?php $anker = fn($b) => 'buchstabe-' . ((string) $b === '#' ? 'andere' : $b); ?>
<?= $view->teil('teile/sprungleiste', [
    'titel'     => 'Namen nach Anfangsbuchstaben',
    'alphabet'  => true,
    'eintraege' => array_map(fn($b) => [$b, $b, $anker($b)], array_keys($gruppen)),
]) ?>

<?php foreach ($gruppen as $buchstabe => $liste): ?>
    <section class="register" id="<?= e($anker($buchstabe)) ?>" data-sprung="<?= e((string) $buchstabe) ?>">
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
