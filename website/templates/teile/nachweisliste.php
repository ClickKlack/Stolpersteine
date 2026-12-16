<?php
/**
 * Gesammelte Bildnachweise für Vorschaubilder ohne eigenen Nachweis (Lageplan, Menschenliste, Steintabelle).
 * @var array $steine Steinzeilen wie für Bilder::fuerStein
 * @var int[] $lageplan optional: IDs der Steine, die der Lageplan mit Zuschnitt zeigt (Bilder::fuerStein($s, true))
 */
use Stolpersteine\Website\Bilder;
use Stolpersteine\Website\Format;

$imPlan = array_flip(array_map('intval', $lageplan ?? []));
$eintraege = [];
foreach ($steine as $s) {
    $b = Bilder::fuerStein($s);
    if ($b) {
        $eintraege[] = ['name' => Format::name($s), 'bild' => $b];
    }
    // Lageplan zeigt den Zuschnitt, die Liste darunter das Steinfoto: beide brauchen einen Nachweis
    $z = isset($imPlan[(int) $s['id']]) ? Bilder::fuerStein($s, true) : null;
    if ($z && (!$b || $z['typ'] !== $b['typ'] || $z['id'] !== $b['id'])) {
        $eintraege[] = ['name' => Format::name($s) . ' (Lageplan)', 'bild' => $z];
    }
}
if ($eintraege === []) {
    return;
}
?>
<details class="nachweisliste">
    <summary>Bildnachweise der Vorschaubilder (<?= count($eintraege) ?>)</summary>
    <ul>
        <?php foreach ($eintraege as $eintrag): ?>
            <li><span class="nachweisliste-name"><?= e($eintrag['name']) ?>:</span> <span class="nachweis"><?= nachweis($eintrag['bild']) ?></span></li>
        <?php endforeach; ?>
    </ul>
</details>
