<?php
/**
 * Nachweise einer Person in Archiven und Datenbanken: nur Links mit kurzer Angabe (Signatur, Bestand).
 * @var array $nachweise Liste aus OeffentlichRepository::nachweiseDerPerson
 */
?>
<section class="archivnachweise" aria-labelledby="nachweise-titel">
    <h2 id="nachweise-titel">Nachweise in Archiven</h2>
    <ul class="linkliste">
        <?php foreach ($nachweise as $n): ?>
            <li><?= extern($n['link'], $n['quelle']) ?><?php if (!empty($n['angabe'])): ?> <span class="gedaempft">– <?= e($n['angabe']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
</section>
