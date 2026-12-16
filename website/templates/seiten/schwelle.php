<?php
/**
 * Seite einer Stolperschwelle.
 * @var array $stein @var string $name @var string $adresse @var array $ort @var ?array $bild
 * @var array $personen @var array $am_ort @var array $links
 */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;

$anzahl = (int) ($stein['anzahl_personen'] ?? 0);
$zustandText = [
    'stein_fehlend' => 'Die Stolperschwelle ist derzeit nicht am Verlegeort vorhanden.',
    'beschaedigt'   => 'Die Stolperschwelle ist beschädigt.',
    'unleserlich'   => 'Die Inschrift der Stolperschwelle ist schwer lesbar.',
][$stein['zustand']] ?? null;
?>
<article class="steinseite schwellenseite">
    <div class="stein-kopf schwelle-kopf">
        <div class="stein-bild">
            <?php if ($bild): ?>
                <?= $view->teil('teile/bild', ['bild' => $bild, 'sizes' => '(min-width: 70rem) 70rem, 100vw', 'eager' => true]) ?>
            <?php else: ?>
                <?= $view->teil('teile/inschrift', ['inschrift' => $stein['inschrift'], 'name' => $name, 'klasse' => 'messing-schwelle', 'schwelle' => true]) ?>
            <?php endif; ?>
        </div>

        <header class="stein-text">
            <p class="dachzeile">Stolperschwelle</p>
            <h1><?= e($name) ?></h1>
            <?php if ($anzahl > 0): ?><p class="unterzeile">erinnert an <?= mz($anzahl, 'Menschen', 'Menschen') ?></p><?php endif; ?>

            <?php if ($zustandText): ?><p class="zustand-hinweis"><?= icon('info') ?> <?= e($zustandText) ?></p><?php endif; ?>
            <?php if (trim((string) ($stein['hinweis'] ?? '')) !== ''): ?><p class="zustand-hinweis"><?= Format::wikitext($stein['hinweis']) ?></p><?php endif; ?>

            <?php if (!empty($stein['inschrift'])): ?>
                <figure class="inschrift">
                    <figcaption>Inschrift</figcaption>
                    <blockquote><?= e_nl($stein['inschrift']) ?></blockquote>
                </figure>
            <?php endif; ?>
        </header>
    </div>

    <section class="fakten" aria-labelledby="fakten-titel">
        <h2 id="fakten-titel">Fakten</h2>
        <dl>
            <dt>Verlegeort</dt>
            <dd><a href="<?= e(Links::ort($ort)) ?>"><?= e($adresse) ?></a><?= !empty($stein['stadtteil']) ? ', ' . e($stein['stadtteil']) : '' ?>
                <?php if (!empty($stein['ort_beschreibung'])): ?><br><span class="gedaempft"><?= Format::wikitext($stein['ort_beschreibung']) ?></span><?php endif; ?></dd>
            <?php if (!empty($stein['verlegedatum'])): ?><dt>Verlegt am</dt><dd><?= e(Format::datum($stein['verlegedatum'])) ?></dd><?php endif; ?>
        </dl>
    </section>

    <?php if (trim((string) ($stein['schwelle_beschreibung'] ?? '')) !== ''): ?>
        <section class="biografie" aria-labelledby="geschichte-titel">
            <h2 id="geschichte-titel">Geschichte</h2>
            <div class="bio-text"><p><?= Format::wikitext($stein['schwelle_beschreibung']) ?></p></div>
        </section>
    <?php endif; ?>

    <?php if ($personen !== []): ?>
        <section aria-labelledby="genannt-titel">
            <h2 id="genannt-titel">Die Stolperschwelle erinnert an</h2>
            <ul class="registerliste schwelle-personen">
                <?php foreach ($personen as $pers): ?>
                    <li>
                        <?php if ($pers['stein_id']): ?>
                            <a href="<?= e(Links::stein(['id' => $pers['stein_id']] + $pers)) ?>"><?= e(Format::nameRegister($pers)) ?></a>
                        <?php else: ?>
                            <span><?= e(Format::nameRegister($pers)) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($pers['geburtsname'])): ?><span class="gedaempft">geb. <?= e($pers['geburtsname']) ?></span><?php endif; ?>
                        <span class="registerliste-daten"><?= e(Format::lebensdaten($pers)) ?></span>
                        <?php if (!empty($pers['bemerkung'])): ?><span class="registerliste-ort"><?= e($pers['bemerkung']) ?></span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($am_ort !== []): ?>
        <section>
            <h2>Am selben Ort</h2>
            <div class="kachelraster kachelraster-klein">
                <?php foreach ($am_ort as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s]) ?><?php endforeach; ?>
            </div>
            <p><a href="<?= e(Links::ort($ort)) ?>">Zum Verlegeort <?= e($adresse) ?> <?= icon('pfeil') ?></a></p>
        </section>
    <?php endif; ?>

    <?php if ($links !== []): ?>
        <section class="weiterfuehrend">
            <h2>Weiterführend</h2>
            <ul class="linkliste">
                <?php foreach ($links as $text => $url): ?><li><?= extern($url, $text) ?></li><?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <footer class="seitenfuss">
        <a href="/hinweis?stein=<?= (int) $stein['id'] ?>"><?= icon('hinweis') ?> Etwas falsch oder fehlt? Hinweis senden</a>
        <button type="button" class="knopf-leise" x-data @click="window.print()"><?= icon('drucken') ?> Drucken</button>
    </footer>
    <div class="nur-druck druck-qr">
        <img src="/qr/ort/<?= (int) $stein['verlegeort_id'] ?>.svg" alt="" width="96" height="96">
        <span><?= e(Links::absolut(link_stein($stein))) ?></span>
    </div>
</article>
