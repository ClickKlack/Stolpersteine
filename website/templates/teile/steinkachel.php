<?php
/**
 * Kachel für einen Stein (Bild oder Inschrift, Name, Lebensdaten), verlinkt auf die Steinseite.
 * @var array $s  Steinzeile aus OeffentlichRepository
 * @var bool $mitOrt  Adresse anzeigen
 * @var string|null $zusatz
 */
use Stolpersteine\Website\Bilder;
use Stolpersteine\Website\Format;

$mitOrt ??= false;
$zusatz ??= null;
$b    = Bilder::fuerStein($s);
$name = Format::name($s);
$istSchwelle = Format::istSchwelle($s);
?>
<article class="steinkachel<?= $istSchwelle ? ' steinkachel-schwelle' : '' ?>">
    <a class="steinkachel-link" href="<?= e(link_stein($s)) ?>">
        <?php if ($b): ?>
            <img src="<?= e($b['klein']) ?>" srcset="<?= e($b['srcset_klein']) ?>" sizes="11rem" alt="" loading="lazy" decoding="async" width="320" height="320">
        <?php else: ?>
            <?= $view->teil('teile/inschrift', ['inschrift' => $s['inschrift'], 'name' => $name, 'klasse' => 'messing-klein' . ($istSchwelle ? ' messing-schwelle' : ''), 'schwelle' => $istSchwelle]) ?>
        <?php endif; ?>
        <span class="steinkachel-name"><?= e($name) ?></span>
        <span class="steinkachel-daten"><?= e(Format::lebensdaten($s)) ?></span>
        <?php if ($mitOrt): ?><span class="steinkachel-ort"><?= e(Format::adresse($s)) ?><?= !empty($s['stadtteil']) ? ', ' . e($s['stadtteil']) : '' ?></span><?php endif; ?>
        <?php if ($zusatz): ?><span class="steinkachel-zusatz"><?= e($zusatz) ?></span><?php endif; ?>
    </a>
    <?php if ($b): ?>
        <details class="nachweis-klapp">
            <summary><?= icon('info') ?><span class="visually-hidden">Bildnachweis anzeigen</span></summary>
            <p><?= nachweis($b) ?></p>
        </details>
    <?php endif; ?>
</article>
