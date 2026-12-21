<?php
/** @var string $inhalt @var string $titel @var string $website_titel @var array $brotkrumen */
use Stolpersteine\Website\Konfig;
use Stolpersteine\Website\Links;

// Standardwerte (z. B. für Fehlerseiten)
$website_titel ??= Konfig::titel();
$beschreibung  ??= '';
$kanonisch     ??= null;
$brotkrumen    ??= [];
$datenstand    ??= null;

// Website-Name nur anhängen, wenn der Titel die Stadt nicht schon nennt
// („Falkenbergstraße – Stolpersteine in Magdeburg“ statt „… · Stolpersteine in Magdeburg“ doppelt)
$seitentitel = $titel === $website_titel || str_contains($titel, Konfig::stadt()) ? $titel : $titel . ' · ' . $website_titel;

// Hauptmenü (Desktop-Leiste und aufklappbares Menü am Handy nutzen dieselbe Liste)
// [Adresse, Text, Präfix der Einzelseiten des Bereichs]
$menue = [['/stadtteile', 'Stadtteile', '/stadtteil/'], ['/personen', 'Personen', '/person/'], ['/orte', 'Verlegeorte', '/ort/'],
          ['/steine', 'Steine', '/stein/'], ['/karte', 'Karte', null], ['/suche', 'Suche', null]];
$pfadJetzt = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$menueListe = static function () use ($menue, $pfadJetzt): string {
    $html = '';
    foreach ($menue as [$url, $text, $praefix]) {
        $aktiv = $pfadJetzt === $url || str_starts_with($pfadJetzt, $url . '/') || ($praefix !== null && str_starts_with($pfadJetzt, $praefix));
        $html .= '<li><a href="' . e($url) . '"' . ($aktiv ? ' aria-current="page"' : '') . '>' . e($text) . '</a></li>';
    }
    return $html;
};
$assetVersion = '6';

// Brotkrumen als strukturierte Daten (Suchmaschinen zeigen dann „Start › Altstadt › …“ statt der Adresse)
$brotkrumenJsonld = null;
if ($brotkrumen !== []) {
    $eintraege = [['Start', '/'], ...array_map(fn($b) => [$b[0], $b[1] ?? $kanonisch], $brotkrumen)];
    $brotkrumenJsonld = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => array_map(
        fn($i, $b) => array_filter(['@type' => 'ListItem', 'position' => $i + 1, 'name' => $b[0], 'item' => $b[1] !== null ? Links::absolut($b[1]) : null]),
        array_keys($eintraege), $eintraege
    )];
}
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($seitentitel) ?></title>
<?php if ($beschreibung !== ''): ?><meta name="description" content="<?= e($beschreibung) ?>">
<?php endif; ?>
<?php if (!empty($noindex)): ?><meta name="robots" content="noindex, follow">
<?php endif; ?>
<?php if ($kanonisch !== null): ?><link rel="canonical" href="<?= e(Links::absolut($kanonisch)) ?>">
<meta property="og:url" content="<?= e(Links::absolut($kanonisch)) ?>">
<?php endif; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e($website_titel) ?>">
<meta property="og:title" content="<?= e($titel) ?>">
<?php if ($beschreibung !== ''): ?><meta property="og:description" content="<?= e($beschreibung) ?>">
<?php endif; ?>
<?php if (!empty($og_bild)): ?><meta property="og:image" content="<?= e(Links::absolut($og_bild)) ?>">
<meta name="twitter:card" content="summary_large_image">
<?php endif; ?>
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f7f5f0" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#1c1b19" media="(prefers-color-scheme: dark)">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="preload" href="/assets/fonts/source-serif-4-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/assets/css/site.css?v=<?= $assetVersion ?>">
<?php if (!empty($karte)): ?>
<link rel="stylesheet" href="/assets/vendor/leaflet/leaflet.css">
<link rel="stylesheet" href="/assets/vendor/markercluster/MarkerCluster.css">
<link rel="stylesheet" href="/assets/vendor/markercluster/MarkerCluster.Default.css">
<script src="/assets/vendor/leaflet/leaflet.js" defer></script>
<script src="/assets/vendor/markercluster/leaflet.markercluster.js" defer></script>
<?php endif; ?>
<script src="/assets/js/site.js?v=<?= $assetVersion ?>" defer></script>
<script src="/assets/vendor/alpine/alpine.min.js" defer></script>
<?php foreach (array_filter([$jsonld ?? null, $brotkrumenJsonld]) as $ld): ?>
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endforeach; ?>
</head>
<body>
<a class="sprunglink" href="#inhalt">Zum Inhalt springen</a>

<header class="kopf">
    <div class="kopf-innen">
        <a class="marke" href="/">
            <span class="marke-stein" aria-hidden="true"></span>
            <span class="marke-text"><?= e($website_titel) ?></span>
        </a>

        <form class="kopf-suche" action="/suche" method="get" role="search" x-data="vorschlaege" @keydown.escape="schliessen()" @click.outside="schliessen()">
            <label for="kopf-suche-feld" class="visually-hidden">Suche nach Name, Straße oder Stichwort</label>
            <input id="kopf-suche-feld" type="search" name="q" placeholder="Name, Straße, Stichwort …" autocomplete="off"
                   x-model="q" @input.debounce.250ms="laden()" @keydown.down.prevent="weiter(1)" @keydown.up.prevent="weiter(-1)"
                   @keydown.enter="waehlen($event)"
                   role="combobox" aria-autocomplete="list" aria-controls="kopf-vorschlaege" :aria-expanded="offen ? 'true' : 'false'"
                   :aria-activedescendant="aktiv >= 0 ? 'vorschlag-' + aktiv : ''">
            <button type="submit" class="kopf-suche-knopf"><?= icon('suche') ?><span class="visually-hidden">Suchen</span></button>
            <ul id="kopf-vorschlaege" class="vorschlaege" role="listbox" x-show="offen" x-cloak>
                <template x-for="(v, i) in liste" :key="v.url + i">
                    <li role="option" :id="'vorschlag-' + i" :aria-selected="aktiv === i ? 'true' : 'false'" :class="{ aktiv: aktiv === i }">
                        <a :href="v.url"><span class="vorschlag-typ" x-text="v.typ"></span> <span x-text="v.text"></span> <small x-text="v.zusatz"></small></a>
                    </li>
                </template>
            </ul>
        </form>

        <nav class="hauptnavigation" aria-label="Hauptnavigation">
            <!-- Breite Fenster: Leiste. Schmale Fenster: aufklappbares Menü (details/summary, geht ohne JavaScript) -->
            <ul class="menue menue-leiste"><?= $menueListe() ?></ul>
            <details class="menue-aufklapp">
                <summary class="menue-knopf"><span class="menue-symbol" aria-hidden="true"></span>Menü</summary>
                <ul class="menue menue-liste"><?= $menueListe() ?></ul>
            </details>
        </nav>
    </div>
</header>

<?php if ($brotkrumen !== []): ?>
<nav class="brotkrumen" aria-label="Sie sind hier">
    <ol>
        <li><a href="/">Start</a></li>
        <?php foreach ($brotkrumen as [$text, $url]): ?>
            <li><?php if ($url !== null): ?><a href="<?= e($url) ?>"><?= e($text) ?></a><?php else: ?><span aria-current="page"><?= e($text) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ol>
</nav>
<?php endif; ?>

<main id="inhalt" tabindex="-1">
<?= $inhalt ?>
</main>

<?php /* Erscheint (per site.js) erst nach längerem Scrollen; ohne JavaScript bleibt er verborgen */ ?>
<a class="nach-oben" href="#" hidden><?= icon('hoch') ?><span class="visually-hidden">Nach oben</span></a>

<footer class="fuss">
    <div class="fuss-innen">
        <nav aria-label="Weitere Seiten">
            <ul>
                <li><a href="/ueber">Über diese Webseite</a></li>
                <li><a href="/quellen">Quellen &amp; Bildnachweise</a></li>
                <li><a href="/hinweis">Fehler melden</a></li>
                <li><a href="/impressum">Impressum</a></li>
                <li><a href="/datenschutz">Datenschutz</a></li>
            </ul>
        </nav>
        <?php if ($datenstand): ?><p class="datenstand">Datenstand: <?= e(\Stolpersteine\Website\Format::datum(substr((string) $datenstand, 0, 10))) ?></p><?php endif; ?>
    </div>
</footer>
</body>
</html>
