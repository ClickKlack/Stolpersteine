<?php
/**
 * Gesammelte Bildnachweise für Vorschaubilder ohne eigenen Nachweis (Lageplan, Menschenliste, Steintabelle).
 * @var array $steine Steinzeilen wie für Bilder::fuerStein
 */
use Stolpersteine\Website\Bilder;
use Stolpersteine\Website\Format;

$eintraege = [];
foreach ($steine as $s) {
    $b = Bilder::fuerStein($s);
    if ($b) {
        $eintraege[] = ['name' => Format::name($s), 'bild' => $b];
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
