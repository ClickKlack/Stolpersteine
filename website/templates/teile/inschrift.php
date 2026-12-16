<?php
/**
 * Stolperstein ohne Foto: Inschrift als gezeichnete Messingplatte (reines CSS, ohne Bildrechte).
 * @var string|null $inschrift
 * @var string $name
 * @var string $klasse
 * @var bool $schwelle  Stolperschwelle (Querformat)
 */
$klasse ??= '';
$schwelle ??= false;
$zeilen = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $inschrift) ?: []), fn($z) => $z !== ''));
?>
<div class="messing <?= e($klasse) ?>" role="img" aria-label="<?= $schwelle ? 'Inschrift der Stolperschwelle ' . e($name) : 'Inschrift des Stolpersteins für ' . e($name) ?>">
    <?php if ($zeilen === []): ?>
        <span class="messing-zeile"><?= e(mb_strtoupper($name)) ?></span>
    <?php else: ?>
        <?php foreach ($zeilen as $zeile): ?><span class="messing-zeile"><?= e(mb_strtoupper($zeile)) ?></span><?php endforeach; ?>
    <?php endif; ?>
</div>
