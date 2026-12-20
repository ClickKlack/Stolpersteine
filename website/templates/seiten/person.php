<?php
/**
 * Personenseite: eine Person mit mehreren Einträgen (Steine, Stolperschwellen) oder nur auf Schwellen genannt.
 * @var array $person @var string $name @var array $steine @var array $schwellen
 * @var ?array $biografie @var array $dokumente @var array $nachweise @var ?string $bio_quelle @var array $links
 */
use Stolpersteine\Website\Format;

$geb  = Format::datum($person['geburtsdatum'], $person['geburtsdatum_genauigkeit']);
$gest = Format::datum($person['sterbedatum'], $person['sterbedatum_genauigkeit']);
$anzahlSteine = count(array_filter($steine, fn($s) => $s['zustand'] !== 'kein_stein'));
?>
<article class="steinseite personenseite">
    <header class="seitenkopf">
        <p class="dachzeile">Person</p>
        <h1><?= e($name) ?></h1>
        <?php if (!empty($person['geburtsname'])): ?><p class="unterzeile">geb. <?= e($person['geburtsname']) ?></p><?php endif; ?>
        <?php if ($geb || $gest): ?>
            <p class="unterzeile"><?= $geb ? 'geboren ' . e($geb) : '' ?><?= $geb && $gest ? ' · ' : '' ?><?= $gest ? 'gestorben ' . e($gest) : '' ?></p>
        <?php endif; ?>
    </header>

    <section aria-labelledby="erinnerung-titel">
        <h2 id="erinnerung-titel">Erinnert wird an <?= e($name) ?> durch</h2>
        <div class="kachelraster">
            <?php foreach (array_merge($steine, $schwellen) as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s, 'mitOrt' => true]) ?><?php endforeach; ?>
        </div>
        <p class="gedaempft">
            <?= implode(' und ', array_filter([
                $anzahlSteine > 0 ? mz($anzahlSteine, 'Stolperstein', 'Stolpersteine') : null,
                count($steine) > $anzahlSteine ? mz(count($steine) - $anzahlSteine, 'Gedenkeintrag', 'Gedenkeinträge') : null,
                $schwellen !== [] ? 'Nennung auf ' . mz(count($schwellen), 'Stolperschwelle', 'Stolperschwellen') : null,
            ])) ?>
        </p>
    </section>

    <?php if (!empty($person['biografie_kurz']) || $biografie): ?>
        <section class="biografie" aria-labelledby="bio-titel">
            <h2 id="bio-titel">Biografie</h2>
            <?php if (!empty($person['biografie_kurz'])): ?>
                <div class="bio-text"><p><?= e_nl($person['biografie_kurz']) ?></p></div>
                <?php if ($bio_quelle): ?><p class="quellenangabe">Quelle: <?= e($bio_quelle) ?></p><?php endif; ?>
            <?php endif; ?>
            <?php if ($biografie): ?>
                <?= $view->teil('teile/dokument', ['d' => $biografie, 'ueberschrift' => 'Ausführliche Biografie']) ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($dokumente !== []): ?>
        <section aria-labelledby="dok-titel">
            <h2 id="dok-titel">Weitere Dokumente</h2>
            <?php foreach ($dokumente as $d): ?><?= $view->teil('teile/dokument', ['d' => $d, 'ueberschrift' => 'Dokument']) ?><?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($nachweise !== []): ?><?= $view->teil('teile/archivnachweise', ['nachweise' => $nachweise]) ?><?php endif; ?>

    <?php if ($links !== []): ?>
        <section class="weiterfuehrend">
            <h2>Weiterführend</h2>
            <ul class="linkliste">
                <?php foreach ($links as $text => $url): ?><li><?= extern($url, $text) ?></li><?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <footer class="seitenfuss">
        <a href="/hinweis<?= isset($steine[0]) ? '?stein=' . (int) $steine[0]['id'] : '' ?>"><?= icon('hinweis') ?> Etwas falsch oder fehlt? Hinweis senden</a>
        <button type="button" class="knopf-leise" x-data @click="window.print()"><?= icon('drucken') ?> Drucken</button>
    </footer>
</article>
