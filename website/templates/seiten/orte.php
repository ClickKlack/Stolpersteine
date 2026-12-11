<?php
/** @var array $gruppen @var string $nach @var int $anzahl */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;
?>
<h1><?= e($titel) ?></h1>
<p class="einleitung"><?= zahl($anzahl) ?> Orte, an denen Stolpersteine liegen.</p>
<p class="umschalter">
    Gruppiert nach:
    <?php if ($nach === 'stadtteil'): ?><strong>Stadtteil</strong> · <a href="/orte?nach=strasse">Straße</a>
    <?php else: ?><a href="/orte">Stadtteil</a> · <strong>Straße</strong><?php endif; ?>
    · <a href="/karte">Karte</a>
</p>

<?php foreach ($gruppen as $gruppe => $liste): ?>
    <section class="strasse">
        <h2><?= e($gruppe) ?></h2>
        <ul class="ortsliste">
            <?php foreach ($liste as $o): ?>
                <li>
                    <a href="<?= e(Links::ort($o)) ?>">
                        <span class="ortsliste-adresse"><?= e(Format::adresse($o)) ?></span>
                        <span class="ortsliste-namen"><?= e($o['familien']) ?></span>
                        <span class="gedaempft"><?= mz((int) $o['eintraege'], 'Stein', 'Steine') ?></span>
                        <?php if ($nach === 'strasse' && $o['stadtteil']): ?><span class="gedaempft ortsliste-zweit"><?= e($o['stadtteil']) ?></span><?php endif; ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
