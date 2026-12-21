<?php
/**
 * Sprungleiste über langen Listen (Buchstabenregister, Stadtteile …).
 * Bleibt beim Scrollen unter dem Kopf stehen; site.js markiert den Abschnitt, in dem man gerade ist.
 * Die Abschnitte tragen dazu data-sprung="<Schlüssel>" (mehrere Abschnitte dürfen denselben Schlüssel haben).
 *
 * @var array  $eintraege [[Schlüssel, Text, Ziel-ID], …] in Anzeigereihenfolge
 * @var string $titel     Beschriftung für Screenreader
 * @var bool   $alphabet  true: immer A–Z zeigen, Buchstaben ohne Einträge ausgegraut (feste Positionen)
 */
$alphabet ??= false;
$vorhanden = [];
foreach ($eintraege as [$schluessel, $text, $ziel]) {
    $vorhanden[(string) $schluessel] = [$text, $ziel];
}
$alle = array_map('strval', array_keys($vorhanden));
if ($alphabet) {
    $alle = array_merge(array_values(array_diff($alle, range('A', 'Z'))), range('A', 'Z'));
}
?>
<nav class="sprungleiste<?= $alphabet ? ' sprungleiste-alphabet' : '' ?>" aria-label="<?= e($titel) ?>">
    <ul>
        <?php foreach ($alle as $k): ?>
            <?php if (isset($vorhanden[$k])): [$text, $ziel] = $vorhanden[$k]; ?>
                <li><a href="#<?= e($ziel) ?>" data-sprung="<?= e($k) ?>"><?= e($text) ?></a></li>
            <?php else: ?>
                <li class="leer" aria-hidden="true"><span><?= e($k) ?></span></li>
            <?php endif; ?>
        <?php endforeach; ?>
    </ul>
</nav>
