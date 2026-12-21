<?php
/** @var array $stadtteil @var array $strassen @var array $orte */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;

$wpListe = Links::wikipedia($stadtteil['wikipedia_stolpersteine']);
$wpTeil  = Links::wikipedia($stadtteil['wikipedia_stadtteil']);
$kartenOrte = array_values(array_filter(array_map(fn($o) => $o['lat'] !== null ? [
    'lat' => (float) $o['lat'], 'lon' => (float) $o['lon'], 'titel' => Format::adresse($o), 'n' => (int) $o['steine'], 's' => (int) $o['schwellen'], 'url' => Links::ort($o),
] : null, $orte)));
?>
<h1><?= e($titel) ?></h1>
<p class="einleitung">
    <?= mz((int) $stadtteil['steine'], 'Stolperstein', 'Stolpersteine') ?> für <?= mz((int) $stadtteil['personen'], 'Person', 'Personen') ?>
    <?php if ((int) $stadtteil['schwellen'] > 0): ?>und <?= mz((int) $stadtteil['schwellen'], 'Stolperschwelle', 'Stolperschwellen') ?><?php endif; ?>
    an <?= mz((int) $stadtteil['orte'], 'Verlegeort', 'Verlegeorten') ?>.
</p>

<?php if ($kartenOrte !== []): ?>
    <div class="karte karte-mittel" x-data="karte(<?= e(json_encode(['orte' => $kartenOrte], JSON_UNESCAPED_UNICODE)) ?>)" x-init="start()"
         role="region" aria-label="Karte der Verlegeorte in <?= e($stadtteil['name']) ?> (die Liste darunter enthält dieselben Orte)"></div>
<?php endif; ?>

<?php
// Viele Straßen (z. B. Altstadt): Buchstabenleiste, die zur ersten Straße des Buchstabens springt
$buchstabe = fn($s) => preg_match('/^[A-Z]/', $b = mb_strtoupper(mb_substr(Format::umschrift((string) $s), 0, 1))) ? $b : '#';
$anker = fn($s) => 'strasse-' . Format::slug((string) $s);
$sprungziele = [];
foreach (array_keys($strassen) as $s) {
    $sprungziele[$buchstabe($s)] ??= [$buchstabe($s), $buchstabe($s), $anker($s)];
}
?>
<?php if (count($strassen) >= 12 && count($sprungziele) > 1): ?>
    <?= $view->teil('teile/sprungleiste', ['titel' => 'Straßen nach Anfangsbuchstaben', 'alphabet' => true, 'eintraege' => array_values($sprungziele)]) ?>
<?php endif; ?>

<?php foreach ($strassen as $strasse => $liste): ?>
    <section class="strasse" id="<?= e($anker($strasse)) ?>" data-sprung="<?= e($buchstabe($strasse)) ?>">
        <h2><?= e($strasse) ?></h2>
        <ul class="ortsliste">
            <?php foreach ($liste as $o): ?>
                <li>
                    <a href="<?= e(Links::ort($o)) ?>">
                        <span class="ortsliste-adresse"><?= e(Format::adresse($o)) ?></span>
                        <span class="ortsliste-namen"><?= e($o['familien']) ?></span>
                        <span class="gedaempft"><?= mz((int) $o['eintraege'], 'Stein', 'Steine') ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>

<?php if ($wpListe || $wpTeil): ?>
    <section class="weiterfuehrend">
        <h2>Weiterführend</h2>
        <ul class="linkliste">
            <?php if ($wpListe): ?><li><?= extern($wpListe, 'Liste der Stolpersteine in ' . $stadtteil['name'] . ' (Wikipedia)') ?></li><?php endif; ?>
            <?php if ($wpTeil): ?><li><?= extern($wpTeil, $stadtteil['name'] . ' (Wikipedia)') ?></li><?php endif; ?>
        </ul>
    </section>
<?php endif; ?>
