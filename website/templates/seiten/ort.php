<?php
/**
 * @var array $ort @var string $adresse @var array $steine @var int $anzahl @var int $schwellen
 * @var \Stolpersteine\Website\Lageplan $lageplan @var ?array $hauptbild @var array $galerie
 * @var array $verlegedaten @var array $naehe @var array $strasse @var array $adresse_alt
 */
use Stolpersteine\Website\Bilder;
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Konfig;
use Stolpersteine\Website\Links;

$verlegt = array_map(fn($d) => Format::datum($d), $verlegedaten);
$route   = Links::route($ort['lat'] !== null ? (float) $ort['lat'] : null, $ort['lon'] !== null ? (float) $ort['lon'] : null);
$osm     = Links::osm($ort['lat'] !== null ? (float) $ort['lat'] : null, $ort['lon'] !== null ? (float) $ort['lon'] : null);
$richtung = $lageplan->obenRichtung();
$menschen = array_values(array_filter($steine, fn($s) => !Format::istSchwelle($s)));
$schwellenListe = array_values(array_filter($steine, fn($s) => Format::istSchwelle($s)));
$zahlen = array_filter([
    $anzahl > 0 || $schwellen === 0 ? mz($anzahl, 'Stolperstein', 'Stolpersteine') : null,
    $schwellen > 0 ? mz($schwellen, 'Stolperschwelle', 'Stolperschwellen') : null,
]);
?>
<article class="ortseite">
    <header class="seitenkopf">
        <p class="dachzeile"><?= $anzahl + $schwellen === count($steine) ? 'Verlegeort' : 'Verlegeort und Gedenkeinträge' ?></p>
        <h1><?= e($adresse) ?></h1>
        <p class="unterzeile">
            <?= e(trim(($ort['plz'] ?? '') . ' ' . Konfig::stadt() . ($ort['stadtteil'] ? '-' . $ort['stadtteil'] : ''))) ?>
            · <?= implode(' und ', $zahlen) ?>
            <?php if ($verlegt !== []): ?> · verlegt am <?= e(implode(' und ', $verlegt)) ?><?php endif; ?>
        </p>
        <?php if ($adresse_alt !== []): ?>
            <p class="unterzeile">Historische Adresse: <?= e(implode('; ', $adresse_alt)) ?></p>
        <?php endif; ?>
        <?php if (!empty($ort['beschreibung'])): ?>
            <p class="lagehinweis"><?= icon('standort') ?> <?= Format::wikitext($ort['beschreibung']) ?></p>
        <?php endif; ?>
    </header>

    <?php if ($hauptbild): ?>
        <?= $view->teil('teile/bild', ['bild' => $hauptbild, 'sizes' => '(min-width: 70rem) 70rem, calc(100vw - 2rem)', 'eager' => true, 'klasse' => 'hauptbild']) ?>
    <?php endif; ?>

    <div class="ort-raster">
        <section class="lageplan-abschnitt" aria-labelledby="lageplan-titel">
            <h2 id="lageplan-titel"><?= $lageplan->hatRaster() ? 'So liegen die Steine' : 'Die Steine' ?></h2>
            <?php if ($lageplan->hatRaster()): ?>
                <div class="lageplan" style="--breite: <?= e((string) $lageplan->breite()) ?>; grid-template-columns: <?= e($lageplan->spaltenVorlage()) ?>; grid-template-rows: <?= e($lageplan->zeilenVorlage()) ?>;">
                    <?php foreach ($steine as $s):
                        if (!isset($lageplan->positionen[(int) $s['id']])) continue;
                        $pos = $lageplan->positionen[(int) $s['id']];
                        $b = Bilder::fuerStein($s, true);
                        $name = Format::name($s);
                    ?>
                        <a class="lageplan-zelle<?= $pos['schwelle'] ? ' lageplan-schwelle' : '' ?>" href="<?= e(link_stein($s)) ?>"
                           style="grid-row: <?= $pos['zeile'] ?>; grid-column: <?= $pos['spalte'] ?><?= $pos['breite'] > 1 ? ' / span ' . $pos['breite'] : '' ?>;"
                           title="<?= e(($pos['schwelle'] ? 'Stolperschwelle ' : '') . $name) ?>">
                            <?php if ($b): ?>
                                <img src="<?= e($b['klein']) ?>" srcset="<?= e($b['srcset_klein']) ?>" sizes="<?= $pos['schwelle'] ? '(min-width: 40rem) 20rem, 90vw' : '8rem' ?>" alt="<?= e(($pos['schwelle'] ? 'Stolperschwelle ' : 'Stolperstein für ') . $name) ?>" loading="lazy" decoding="async">
                            <?php else: ?>
                                <?= $view->teil('teile/inschrift', ['inschrift' => $s['inschrift'], 'name' => $name, 'klasse' => 'messing-zelle' . ($pos['schwelle'] ? ' messing-schwelle' : ''), 'schwelle' => $pos['schwelle']]) ?>
                            <?php endif; ?>
                            <span class="lageplan-name"><?= e($name) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php if ($lageplan->hatLuecken()): ?>
                    <p class="lageplan-legende">Die Steine liegen in mehreren Gruppen mit etwas Abstand zueinander.</p>
                <?php endif; ?>
                <?php if ($richtung !== null): ?>
                    <p class="lageplan-legende">
                        <span class="nordpfeil" style="transform: rotate(<?= e((string) -round((float) $ort['lageplan_drehung'])) ?>deg);" aria-hidden="true"><?= icon('norden') ?></span>
                        Oben im Plan zeigt nach <?= e($richtung) ?>.
                    </p>
                <?php endif; ?>
                <?php if ($lageplan->ohnePosition !== []): ?>
                    <p class="gedaempft">Weitere Steine an diesem Ort ohne genaue Lageangabe:</p>
                    <div class="kachelraster kachelraster-klein">
                        <?php foreach ($lageplan->ohnePosition as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s]) ?><?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="kachelraster">
                    <?php foreach ($steine as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s]) ?><?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($ort['lat'] !== null): ?>
        <aside class="ort-karte" aria-label="Lage auf der Karte">
            <div class="karte karte-klein" x-data="karte(<?= e(json_encode(['orte' => [[
                'lat' => (float) $ort['lat'], 'lon' => (float) $ort['lon'], 'titel' => $adresse, 'n' => $anzahl, 's' => $schwellen, 'url' => null,
            ]], 'zoom' => 18], JSON_UNESCAPED_UNICODE)) ?>)" x-init="start()" role="img" aria-label="Karte: <?= e($adresse) ?>"></div>
            <p class="ort-karte-links">
                <?php if ($route): ?><?= extern($route, 'Route planen') ?><?php endif; ?>
                <?php if ($osm): ?> · <?= extern($osm, 'OpenStreetMap') ?><?php endif; ?>
            </p>
        </aside>
        <?php endif; ?>
    </div>

    <?php if ($schwellenListe !== []): ?>
    <section aria-labelledby="schwellen-titel">
        <h2 id="schwellen-titel"><?= count($schwellenListe) === 1 ? 'Stolperschwelle' : 'Stolperschwellen' ?></h2>
        <ol class="menschenliste">
            <?php foreach ($schwellenListe as $s):
                $b = Bilder::fuerStein($s);
                $kurz = Format::kuerzen(str_replace("\n", ' · ', (string) $s['inschrift']), 200);
                $n = (int) ($s['anzahl_personen'] ?? 0);
            ?>
                <li class="mensch mensch-schwelle">
                    <a href="<?= e(link_stein($s)) ?>" class="mensch-link">
                        <span class="mensch-bild">
                            <?php if ($b): ?><img src="<?= e($b['klein']) ?>" srcset="<?= e($b['srcset_klein']) ?>" sizes="72px" alt="" loading="lazy" decoding="async">
                            <?php else: ?><span class="messing messing-mini messing-schwelle" aria-hidden="true"></span><?php endif; ?>
                        </span>
                        <span class="mensch-text">
                            <span class="mensch-name"><?= e(Format::name($s)) ?></span>
                            <span class="mensch-daten">Stolperschwelle<?= $n > 0 ? ' · erinnert an ' . mz($n, 'Menschen', 'Menschen') : '' ?></span>
                            <?php if ($kurz !== ''): ?><span class="mensch-inschrift"><?= e($kurz) ?></span><?php endif; ?>
                        </span>
                        <span class="mensch-pfeil"><?= icon('pfeil') ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>

    <?php if ($menschen !== []): ?>
    <section aria-labelledby="menschen-titel">
        <h2 id="menschen-titel">Die Menschen</h2>
        <ol class="menschenliste">
            <?php foreach ($menschen as $s):
                $b = Bilder::fuerStein($s);
                $name = Format::name($s);
                $geb = Format::datum($s['geburtsdatum'], $s['geburtsdatum_genauigkeit']);
                $gest = Format::datum($s['sterbedatum'], $s['sterbedatum_genauigkeit']);
                $kurz = Format::kuerzen(str_replace("\n", ' · ', (string) $s['inschrift']), 160);
            ?>
                <li class="mensch">
                    <a href="<?= e(link_stein($s)) ?>" class="mensch-link">
                        <span class="mensch-bild">
                            <?php if ($b): ?><img src="<?= e($b['klein']) ?>" srcset="<?= e($b['srcset_klein']) ?>" sizes="72px" alt="" loading="lazy" decoding="async" width="96" height="96">
                            <?php else: ?><span class="messing messing-mini" aria-hidden="true"></span><?php endif; ?>
                        </span>
                        <span class="mensch-text">
                            <span class="mensch-name"><?= e($name) ?><?php if (!empty($s['geburtsname'])): ?>, geb. <?= e($s['geburtsname']) ?><?php endif; ?></span>
                            <span class="mensch-daten">
                                <?= $geb ? 'geb. ' . e($geb) : '' ?><?= $geb && $gest ? ' · ' : '' ?><?= $gest ? 'gest. ' . e($gest) : '' ?>
                            </span>
                            <?php if ($kurz !== ''): ?><span class="mensch-inschrift"><?= e($kurz) ?></span><?php endif; ?>
                        </span>
                        <span class="mensch-pfeil"><?= icon('pfeil') ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>
    <?= $view->teil('teile/nachweisliste', ['steine' => $steine, 'lageplan' => $lageplan->hatRaster() ? array_keys($lageplan->positionen) : []]) ?>

    <?php if (!empty($ort['bemerkung_historisch'])): ?>
        <section>
            <h2>Damalige Wohnadresse</h2>
            <p><?= Format::wikitext($ort['bemerkung_historisch']) ?></p>
        </section>
    <?php endif; ?>

    <?php if ($galerie !== []): ?>
        <section>
            <h2>Weitere Fotos</h2>
            <div class="galerie">
                <?php foreach ($galerie as $g): ?>
                    <?= $view->teil('teile/bild', ['bild' => $g, 'sizes' => '(min-width: 50rem) 33vw, calc(100vw - 2rem)']) ?>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <div class="zweispaltig">
        <?php if ($naehe !== []): ?>
            <section>
                <h2>In der Nähe</h2>
                <ul class="ortsliste ortsliste-kompakt">
                    <?php foreach ($naehe as $n): ?>
                        <li><a href="<?= e(Links::ort($n)) ?>">
                            <span class="ortsliste-adresse"><?= e(Format::adresse($n)) ?></span>
                            <span class="ortsliste-namen"><?= e($n['familien']) ?></span>
                            <span class="gedaempft"><?= e(Format::entfernung((float) $n['entfernung'])) ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($strasse['vorher'] || $strasse['nachher']): ?>
            <section>
                <h2>Weiter in dieser Straße</h2>
                <p class="strassennavigation">
                    <?php if ($strasse['vorher']): ?><a href="<?= e(Links::ort($strasse['vorher'])) ?>" rel="prev"><?= icon('zurueck') ?> <?= e(Format::adresse($strasse['vorher'])) ?></a><?php endif; ?>
                    <?php if ($strasse['nachher']): ?><a href="<?= e(Links::ort($strasse['nachher'])) ?>" rel="next"><?= e(Format::adresse($strasse['nachher'])) ?> <?= icon('pfeil') ?></a><?php endif; ?>
                </p>
            </section>
        <?php endif; ?>
    </div>

    <footer class="seitenfuss">
        <a href="/hinweis?ort=<?= (int) $ort['id'] ?>"><?= icon('hinweis') ?> Etwas falsch oder fehlt? Hinweis senden</a>
        <button type="button" class="knopf-leise" x-data @click="window.print()"><?= icon('drucken') ?> Drucken</button>
    </footer>
    <div class="nur-druck druck-qr">
        <img src="/qr/ort/<?= (int) $ort['id'] ?>.svg" alt="" width="96" height="96">
        <span><?= e(Links::absolut('/ort/' . (int) $ort['id'])) ?></span>
    </div>
</article>
