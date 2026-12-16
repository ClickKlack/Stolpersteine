<?php
/**
 * @var array $stein @var string $name @var string $ueberschrift @var string $adresse @var array $ort
 * @var ?array $bild @var ?string $lage @var array $am_ort @var array $weitere
 * @var ?array $biografie @var array $dokumente @var ?string $bio_quelle @var array $links @var string $qr
 * @var array $schwellen Stolperschwellen, auf denen die Person genannt ist
 */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;

$geb  = Format::datum($stein['geburtsdatum'], $stein['geburtsdatum_genauigkeit']);
$gest = Format::datum($stein['sterbedatum'], $stein['sterbedatum_genauigkeit']);
$zustandText = [
    'stein_fehlend' => 'Der Stolperstein ist derzeit nicht am Verlegeort vorhanden.',
    'beschaedigt'   => 'Der Stolperstein ist beschädigt.',
    'unleserlich'   => 'Die Inschrift des Stolpersteins ist schwer lesbar.',
    'kein_stein'    => 'Für diese Person liegt kein Stolperstein. Sie wird hier dokumentiert, um an sie zu erinnern.',
][$stein['zustand']] ?? null;

/** Dokument-Link: Titel, Format, Größe, Quelle – immer zum Original beim Anbieter */
$dokumentLink = function (array $d, string $ueberschrift) {
    $titel  = Format::dokumentTitel($d['titel']);
    $quelle = $d['quelle_name'] ?: ($d['quelle'] ?: Format::domain($d['quelle_url']));
    $domain = Format::domain($d['quelle_url']);
    $format = preg_match('/\.pdf(\?|$)/i', (string) $d['quelle_url']) || stripos((string) $d['titel'], '.pdf') !== false ? 'PDF' : null;
    $groesse = Format::groesse($d['groesse_bytes'] !== null ? (int) $d['groesse_bytes'] : null);
    $defekt = $d['url_status'] !== null && (int) $d['url_status'] !== 200;
    ob_start(); ?>
    <div class="dokument">
        <span class="dokument-icon"><?= icon('dokument') ?></span>
        <div>
            <p class="dokument-art"><?= e($ueberschrift) ?></p>
            <p class="dokument-titel">
                <a href="<?= e($d['quelle_url']) ?>" target="_blank" rel="noopener"><?= e($titel) ?><?= icon('extern') ?><span class="visually-hidden"> (öffnet die Seite des Anbieters)</span></a>
            </p>
            <p class="dokument-meta">
                <?= e(implode(' · ', array_filter([$format, $groesse]))) ?>
                <?php if ($quelle): ?>
                    <?= $format || $groesse ? '·' : '' ?> Quelle: <?php if (!empty($d['quelle_website'])): ?><a href="<?= e($d['quelle_website']) ?>" target="_blank" rel="noopener"><?= e($quelle) ?></a><?php else: ?><?= e($quelle) ?><?php endif; ?><?= $domain && $domain !== $quelle ? ' (' . e($domain) . ')' : '' ?>
                <?php endif; ?>
            </p>
            <?php if ($defekt): ?>
                <p class="dokument-warnung">Das Dokument ist derzeit beim Anbieter nicht erreichbar.
                    <a href="https://web.archive.org/web/*/<?= e($d['quelle_url']) ?>" target="_blank" rel="noopener">Im Webarchiv suchen</a></p>
            <?php endif; ?>
        </div>
    </div>
    <?php return (string) ob_get_clean();
};
?>
<article class="steinseite">
    <div class="stein-kopf">
        <div class="stein-bild">
            <?php if ($bild): ?>
                <?= $view->teil('teile/bild', ['bild' => $bild, 'sizes' => '(min-width: 50rem) 24rem, 100vw', 'eager' => true]) ?>
            <?php else: ?>
                <?= $view->teil('teile/inschrift', ['inschrift' => $stein['inschrift'], 'name' => $name]) ?>
            <?php endif; ?>
        </div>

        <header class="stein-text">
            <p class="dachzeile"><?= e($ueberschrift) ?></p>
            <h1><?= e($name) ?></h1>
            <?php if ($geb || $gest): ?>
                <p class="unterzeile"><?= $geb ? 'geboren ' . e($geb) : '' ?><?= $geb && $gest ? ' · ' : '' ?><?= $gest ? 'gestorben ' . e($gest) : '' ?></p>
            <?php endif; ?>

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
            <dt>Name</dt><dd><?= e($name) ?></dd>
            <?php if (!empty($stein['geburtsname'])): ?><dt>Geburtsname</dt><dd><?= e($stein['geburtsname']) ?></dd><?php endif; ?>
            <?php if ($geb): ?><dt>Geboren</dt><dd><?= e($geb) ?></dd><?php endif; ?>
            <?php if ($gest): ?><dt>Gestorben</dt><dd><?= e($gest) ?></dd><?php endif; ?>
            <dt>Verlegeort</dt>
            <dd><a href="<?= e(Links::ort($ort)) ?>"><?= e($adresse) ?></a><?= !empty($stein['stadtteil']) ? ', ' . e($stein['stadtteil']) : '' ?>
                <?php if (!empty($stein['ort_beschreibung'])): ?><br><span class="gedaempft"><?= Format::wikitext($stein['ort_beschreibung']) ?></span><?php endif; ?></dd>
            <?php if ($lage): ?><dt>Lage am Ort</dt><dd><?= e($lage) ?> (<a href="<?= e(Links::ort($ort)) ?>#lageplan-titel">Lageplan</a>)</dd><?php endif; ?>
            <?php if (!empty($stein['verlegedatum']) && $stein['zustand'] !== 'kein_stein'): ?><dt>Verlegt am</dt><dd><?= e(Format::datum($stein['verlegedatum'])) ?></dd><?php endif; ?>
        </dl>
    </section>

    <?php if (!empty($stein['biografie_kurz']) || $biografie): ?>
        <section class="biografie" aria-labelledby="bio-titel">
            <h2 id="bio-titel">Biografie</h2>
            <?php if (!empty($stein['biografie_kurz'])): ?>
                <div class="bio-text"><p><?= e_nl($stein['biografie_kurz']) ?></p></div>
                <?php if ($bio_quelle): ?><p class="quellenangabe">Quelle: <?= e($bio_quelle) ?></p><?php endif; ?>
            <?php endif; ?>
            <?php if ($biografie): ?>
                <?= $dokumentLink($biografie, 'Ausführliche Biografie') ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($dokumente !== []): ?>
        <section aria-labelledby="dok-titel">
            <h2 id="dok-titel">Weitere Dokumente</h2>
            <?php foreach ($dokumente as $d): ?><?= $dokumentLink($d, 'Dokument') ?><?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($weitere !== []): ?>
        <section>
            <h2>Weitere Stolpersteine für <?= e($name) ?></h2>
            <div class="kachelraster kachelraster-klein">
                <?php foreach ($weitere as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s, 'mitOrt' => true]) ?><?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($schwellen !== []): ?>
        <section>
            <h2>Auch genannt auf</h2>
            <div class="kachelraster kachelraster-klein">
                <?php foreach ($schwellen as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s, 'mitOrt' => true]) ?><?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($am_ort !== []): ?>
        <section>
            <h2>Ebenfalls an diesem Ort</h2>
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
