<?php
/** @var array $orte */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;
?>
<h1>Karte</h1>
<p class="einleitung"><?= mz(count($orte), 'Verlegeort', 'Verlegeorte') ?>. Zahlen auf der Karte fassen nahe Orte zusammen; Hineinzoomen zeigt die einzelnen Orte.</p>

<div x-data="naehe">
    <button type="button" class="knopf" @click="suchen()" :disabled="!!laedt"><?= icon('standort') ?> <span x-text="laedt ? 'Standort wird ermittelt …' : 'Stolpersteine in meiner Nähe'">Stolpersteine in meiner Nähe</span></button>
    <p class="gedaempft">Ihr Standort wird nur für diese Abfrage verwendet und nicht gespeichert.</p>
    <p x-show="fehler" x-text="fehler" class="fehlermeldung" x-cloak></p>
    <ol class="ortsliste ortsliste-kompakt" x-show="orte.length" x-cloak>
        <template x-for="o in orte" :key="o.url">
            <li><a :href="o.url">
                <span class="ortsliste-adresse" x-text="o.titel"></span>
                <span class="ortsliste-namen" x-text="o.familien"></span>
                <span class="gedaempft" x-text="o.entfernung"></span>
            </a></li>
        </template>
    </ol>
</div>

<div class="karte karte-gross" x-data="karte({ quelle: '/daten/karte.json', cluster: true })" x-init="start()"
     role="region" aria-label="Karte aller Verlegeorte (dieselben Orte stehen in der Liste darunter)"></div>

<details class="kartenliste">
    <summary>Alle Verlegeorte als Liste</summary>
    <ul class="ortsliste ortsliste-kompakt">
        <?php foreach ($orte as $o): ?>
            <li><a href="<?= e(Links::ort($o)) ?>"><span class="ortsliste-adresse"><?= e(Format::adresse($o)) ?></span>
                <span class="ortsliste-namen"><?= e($o['familien']) ?></span><span class="gedaempft"><?= e($o['stadtteil']) ?></span></a></li>
        <?php endforeach; ?>
    </ul>
</details>
