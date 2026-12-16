<?php
use Stolpersteine\Website\Bildnachweis;
use Stolpersteine\Website\Bilder;
/** @var array $statistik @var array $zuletzt @var array $an_diesem_tag @var array $stadtteile @var ?array $startfoto */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Konfig;
use Stolpersteine\Website\Links;

$untertitel = Konfig::get('website_untertitel', 'Erinnerung an Menschen, die im Nationalsozialismus verfolgt, deportiert und ermordet wurden.');
$kacheln = [
    ['Stadtteile',    $statistik['stadtteile'],  '/stadtteile', 'Stadtteil', 'Stadtteile'],
    ['Personen',      $statistik['personen'],    '/personen',   'Person', 'Personen'],
    ['Verlegeorte',   $statistik['verlegeorte'], '/orte',       'Verlegeort', 'Verlegeorte'],
    ['Stolpersteine', $statistik['steine'],      '/steine',     'Stolperstein', 'Stolpersteine'],
];
?>
<section class="einstieg">
    <div class="einstieg-text">
        <h1><?= e($titel) ?></h1>
        <p class="einstieg-unterzeile"><?= e($untertitel) ?></p>
        <form class="grosse-suche" action="/suche" method="get" role="search">
            <label for="start-suche" class="visually-hidden">Suche</label>
            <input id="start-suche" type="search" name="q" placeholder="Name, Straße oder Stichwort" autocomplete="off">
            <button type="submit"><?= icon('suche') ?> Suchen</button>
        </form>
        <p class="einstieg-hinweis">Auch in den Biografien wird gesucht. <a href="/suche">Erweiterte Suche</a></p>
    </div>
    <?php if ($startfoto): ?>
        <div class="einstieg-bild">
            <a href="<?= e($startfoto['ort']) ?>">
                <?= $view->teil('teile/bild', ['bild' => $startfoto, 'sizes' => '(min-width: 60rem) 40vw, calc(100vw - 2rem)', 'eager' => true]) ?>
            </a>
        </div>
    <?php endif; ?>
</section>

<section class="kennzahlen" aria-label="Überblick">
    <?php foreach ($kacheln as [$label, $zahl, $url, $einzahl, $mehrzahl]): ?>
        <a class="kennzahl" href="<?= e($url) ?>">
            <span class="kennzahl-zahl"><?= zahl($zahl) ?></span>
            <span class="kennzahl-label"><?= e($zahl === 1 ? $einzahl : $mehrzahl) ?></span>
            <span class="kennzahl-pfeil"><?= icon('pfeil') ?></span>
        </a>
    <?php endforeach; ?>
</section>
<p class="kennzahlen-zusatz">
    <?php if ($statistik['erste_verlegung']): ?>
        Verlegt von <?= e(Format::jahr($statistik['erste_verlegung'])) ?> bis <?= e(Format::jahr($statistik['letzte_verlegung'])) ?>
    <?php endif; ?>
    <?php if ($statistik['schwellen'] > 0): ?>· <?= mz($statistik['schwellen'], 'Stolperschwelle', 'Stolperschwellen') ?><?php endif; ?>
    · <?= mz($statistik['biografien'], 'Biografie', 'Biografien') ?> verlinkt
</p>

<section class="karten-teaser">
    <a href="/karte" class="karten-teaser-link">
        <?= icon('karte') ?>
        <span><strong>Karte aller Verlegeorte</strong><br>Stolpersteine in der Nähe finden</span>
        <?= icon('pfeil') ?>
    </a>
</section>

<div class="zweispaltig">
    <?php if ($zuletzt !== []): ?>
    <section>
        <h2>Zuletzt verlegt</h2>
        <div class="kachelraster kachelraster-klein">
            <?php foreach ($zuletzt as $s): ?>
                <?= $view->teil('teile/steinkachel', ['s' => $s, 'mitOrt' => true, 'zusatz' => 'verlegt am ' . Format::datum($s['verlegedatum'])]) ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($an_diesem_tag !== []): ?>
    <section class="an-diesem-tag">
        <h2>An diesem Tag</h2>
        <p class="gedaempft"><?= e(preg_replace('/ \d{4}$/', '', (string) Format::datum($heute->format('Y-m-d')))) ?></p>
        <ul class="einfache-liste">
            <?php foreach ($an_diesem_tag as $s):
                $md = $heute->format('m-d');
                $geb = $s['geburtsdatum_genauigkeit'] === 'tag' && substr((string) $s['geburtsdatum'], 5) === $md;
                $jahr = $geb ? Format::jahr($s['geburtsdatum']) : Format::jahr($s['sterbedatum']);
            ?>
                <li>
                    <a href="<?= e(link_stein($s)) ?>"><?= e(Format::name($s)) ?></a>
                    <span class="gedaempft"><?= $geb ? 'wurde ' . e($jahr) . ' geboren' : 'starb ' . e($jahr) ?>.</span>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</div>

<section>
    <h2>Stadtteile</h2>
    <ul class="stadtteil-raster">
        <?php foreach ($stadtteile as $st): ?>
            <li>
                <a href="<?= e(Links::stadtteil($st['name'])) ?>" class="stadtteil-kachel">
                    <?php $kb = $st['ortfoto'] ? Bilder::fuerOrtfoto($st['ortfoto'], '') : null; if ($kb): ?>
                        <img src="<?= e($kb['klein']) ?>" srcset="<?= e($kb['srcset_kachel']) ?>" sizes="(min-width: 40rem) 16rem, calc(100vw - 2rem)" alt="" loading="lazy" decoding="async">
                    <?php endif; ?>
                    <span class="stadtteil-name"><?= e($st['name']) ?></span>
                    <span class="gedaempft"><?= mz((int) $st['steine'], 'Stein', 'Steine') ?> · <?= mz((int) $st['orte'], 'Ort', 'Orte') ?></span><?php if ($kb): ?><small class="stadtteil-nachweis"><span class="nachweis"><?= e(Bildnachweis::text($kb['nachweis'])) ?></span></small><?php endif; ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<section class="erklaerung">
    <h2>Was ist ein Stolperstein?</h2>
    <p>Stolpersteine sind kleine Gedenktafeln aus Messing, die vor dem letzten frei gewählten Wohnort von Menschen in den Gehweg eingelassen werden,
       die in der Zeit des Nationalsozialismus verfolgt, vertrieben, deportiert oder ermordet wurden. Jeder Stein nennt einen Namen
       und erzählt in wenigen Worten ein Schicksal.</p>
    <p><a href="/ueber">Mehr über diese Webseite</a></p>
</section>
