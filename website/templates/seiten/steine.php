<?php
/** @var array $steine @var int $gesamt @var int $seite @var int $seiten @var array $filter @var array $jahre @var array $schwellen */
use Stolpersteine\Website\Bilder;
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;

$zustaende = ['' => 'alle', 'verfuegbar' => 'vorhanden', 'stein_fehlend' => 'fehlt derzeit', 'beschaedigt' => 'beschädigt', 'unleserlich' => 'schwer lesbar', 'kein_stein' => 'kein Stein (Gedenkeintrag)'];
$sortierungen = ['name' => 'Name', 'verlegt' => 'Verlegedatum', 'geboren' => 'Geburtsjahr', 'ort' => 'Adresse'];
$query = fn(array $neu) => '/steine?' . http_build_query(array_filter(array_merge([
    'verlegejahr' => $filter['verlegejahr'], 'zustand' => $filter['zustand'], 'mit_foto' => $filter['mit_foto'] ? 1 : null,
    'sort' => $filter['sort'] !== 'name' ? $filter['sort'] : null,
], $neu), fn($v) => $v !== null && $v !== '' && $v !== false));
?>
<h1>Stolpersteine</h1>

<?php if ($schwellen !== []): ?>
    <details class="schwellen-uebersicht">
        <summary><?= mz(count($schwellen), 'Stolperschwelle', 'Stolperschwellen') ?> anzeigen
            <span class="gedaempft">– Stolperschwellen erinnern an Gruppen von Menschen, etwa an einer Institution, einem Heim oder einer Firma.</span></summary>
        <div class="kachelraster kachelraster-klein">
            <?php foreach ($schwellen as $s): ?><?= $view->teil('teile/steinkachel', ['s' => $s, 'mitOrt' => true]) ?><?php endforeach; ?>
        </div>
    </details>
<?php endif; ?>

<form class="filterleiste" action="/steine" method="get">
    <label>Verlegejahr
        <select name="verlegejahr">
            <option value="">alle</option>
            <?php foreach ($jahre as $j): ?><option value="<?= $j ?>" <?= (string) $filter['verlegejahr'] === (string) $j ? 'selected' : '' ?>><?= $j ?></option><?php endforeach; ?>
        </select>
    </label>
    <label>Zustand
        <select name="zustand">
            <?php foreach ($zustaende as $wert => $text): ?><option value="<?= e($wert) ?>" <?= ($filter['zustand'] ?? '') === $wert ? 'selected' : '' ?>><?= e($text) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label>Sortierung
        <select name="sort">
            <?php foreach ($sortierungen as $wert => $text): ?><option value="<?= e($wert) ?>" <?= $filter['sort'] === $wert ? 'selected' : '' ?>><?= e($text) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label class="haken"><input type="checkbox" name="mit_foto" value="1" <?= $filter['mit_foto'] ? 'checked' : '' ?>> nur mit Foto</label>
    <button type="submit">Anzeigen</button>
</form>

<p class="trefferzahl"><?= mz($gesamt, 'Stolperstein', 'Stolpersteine') ?><?= $seiten > 1 ? ' · Seite ' . $seite . ' von ' . $seiten : '' ?></p>

<div class="tabelle-rahmen">
<table class="steintabelle">
    <thead>
        <tr><th scope="col"><span class="visually-hidden">Foto</span></th><th scope="col">Name</th><th scope="col">Lebensdaten</th><th scope="col">Verlegeort</th><th scope="col">Verlegt</th></tr>
    </thead>
    <tbody>
        <?php foreach ($steine as $s): $b = Bilder::fuerStein($s); ?>
            <tr>
                <td class="steintabelle-bild">
                    <?php if ($b): ?><img src="<?= e($b['klein']) ?>" srcset="<?= e($b['srcset_klein']) ?>" sizes="56px" alt="" loading="lazy" width="56" height="56">
                    <?php else: ?><span class="messing messing-mini" aria-hidden="true"></span><?php endif; ?>
                </td>
                <td><a href="<?= e(link_stein($s)) ?>"><?= e(Format::nameRegister($s)) ?></a>
                    <?php if ($s['zustand'] !== 'verfuegbar'): ?><span class="marke-zustand"><?= e($zustaende[$s['zustand']] ?? $s['zustand']) ?></span><?php endif; ?></td>
                <td><?= e(Format::lebensdaten($s)) ?></td>
                <td><a href="<?= e(Links::ort($s + ['verlegeort_id' => $s['verlegeort_id']], 'verlegeort_id')) ?>"><?= e(Format::adresse($s)) ?></a><br><span class="gedaempft"><?= e($s['stadtteil']) ?></span></td>
                <td><?= e(Format::datum($s['verlegedatum'])) ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
<?= $view->teil('teile/nachweisliste', ['steine' => $steine]) ?>

<?php if ($seiten > 1): ?>
<nav class="seitenwahl" aria-label="Seiten">
    <?php if ($seite > 1): ?><a href="<?= e($query(['seite' => $seite - 1 > 1 ? $seite - 1 : null])) ?>" rel="prev"><?= icon('zurueck') ?> Zurück</a><?php endif; ?>
    <span>Seite <?= $seite ?> von <?= $seiten ?></span>
    <?php if ($seite < $seiten): ?><a href="<?= e($query(['seite' => $seite + 1])) ?>" rel="next">Weiter <?= icon('pfeil') ?></a><?php endif; ?>
</nav>
<?php endif; ?>
