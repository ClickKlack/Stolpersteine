<?php
/**
 * Bild mit Bildnachweis.
 * @var array $bild    aus Bilder::fuerStein/fuerOrtfoto
 * @var string $sizes  sizes-Attribut
 * @var bool $eager    sofort laden (oberstes Bild)
 * @var bool $klappbar Nachweis hinter Info-Knopf (Kacheln)
 * @var string $klasse
 */
$sizes    ??= '100vw';
$eager    ??= false;
$klappbar ??= false;
$klasse   ??= '';
?>
<figure class="bild <?= e($klasse) ?>">
    <img src="<?= e($bild['src']) ?>" srcset="<?= e($bild['srcset']) ?>" sizes="<?= e($sizes) ?>"
         alt="<?= e($bild['alt']) ?>" <?= $eager ? 'fetchpriority="high"' : 'loading="lazy"' ?> decoding="async">
    <?php if ($klappbar): ?>
        <details class="nachweis-klapp">
            <summary><?= icon('info') ?><span class="visually-hidden">Bildnachweis anzeigen</span></summary>
            <p><?= nachweis($bild) ?></p>
        </details>
    <?php else: ?>
        <figcaption class="nachweis"><?= nachweis($bild) ?></figcaption>
    <?php endif; ?>
</figure>
