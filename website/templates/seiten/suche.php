<?php
/** @var array $anfrage @var ?array $ergebnis @var array $stadtteile */
use Stolpersteine\Website\Format;
use Stolpersteine\Website\Links;
?>
<h1>Suche</h1>

<form class="suchformular" action="/suche" method="get" role="search">
    <input type="hidden" name="gesendet" value="1">
    <div class="suchzeile">
        <label for="suche-q" class="visually-hidden">Suchbegriff</label>
        <input id="suche-q" type="search" name="q" value="<?= e($anfrage['q']) ?>" placeholder="Name, Straße oder Stichwort, z. B. Theresienstadt" autocomplete="off" autofocus>
        <button type="submit"><?= icon('suche') ?> Suchen</button>
    </div>
    <label class="haken"><input type="checkbox" name="dok" value="1" <?= $anfrage['dok'] ? 'checked' : '' ?>> Auch in den Biografien und Dokumenten suchen</label>

    <details class="erweitert" <?= $anfrage['erweitert_aktiv'] ? 'open' : '' ?>>
        <summary>Erweiterte Suche</summary>
        <div class="erweitert-raster">
            <label>Nachname <input name="nachname" value="<?= e($anfrage['nachname']) ?>"></label>
            <label>Vorname <input name="vorname" value="<?= e($anfrage['vorname']) ?>"></label>
            <label>Geburtsname <input name="geburtsname" value="<?= e($anfrage['geburtsname']) ?>"></label>
            <fieldset class="jahrspanne"><legend>Geboren (Jahr)</legend>
                <label>von <input name="geboren_von" inputmode="numeric" pattern="\d{4}" maxlength="4" value="<?= e($anfrage['geboren_von']) ?>"></label>
                <label>bis <input name="geboren_bis" inputmode="numeric" pattern="\d{4}" maxlength="4" value="<?= e($anfrage['geboren_bis']) ?>"></label>
            </fieldset>
            <fieldset class="jahrspanne"><legend>Gestorben (Jahr)</legend>
                <label>von <input name="gestorben_von" inputmode="numeric" pattern="\d{4}" maxlength="4" value="<?= e($anfrage['gestorben_von']) ?>"></label>
                <label>bis <input name="gestorben_bis" inputmode="numeric" pattern="\d{4}" maxlength="4" value="<?= e($anfrage['gestorben_bis']) ?>"></label>
            </fieldset>
            <fieldset class="jahrspanne"><legend>Verlegt (Jahr)</legend>
                <label>von <input name="verlegt_von" inputmode="numeric" pattern="\d{4}" maxlength="4" value="<?= e($anfrage['verlegt_von']) ?>"></label>
                <label>bis <input name="verlegt_bis" inputmode="numeric" pattern="\d{4}" maxlength="4" value="<?= e($anfrage['verlegt_bis']) ?>"></label>
            </fieldset>
            <label>Stadtteil
                <select name="stadtteil">
                    <option value="">alle</option>
                    <?php foreach ($stadtteile as $st): $slug = Format::slug($st['name']); ?>
                        <option value="<?= e($slug) ?>" <?= $anfrage['stadtteil'] === $slug ? 'selected' : '' ?>><?= e($st['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Straße <input name="strasse" value="<?= e($anfrage['strasse']) ?>"></label>
            <label class="breit">Inschrift enthält <input name="inschrift" value="<?= e($anfrage['inschrift']) ?>" placeholder="z. B. Theresienstadt"></label>
            <label class="haken"><input type="checkbox" name="mit_foto" value="1" <?= $anfrage['mit_foto'] ? 'checked' : '' ?>> nur mit Foto</label>
            <label class="haken"><input type="checkbox" name="mit_biografie" value="1" <?= $anfrage['mit_biografie'] ? 'checked' : '' ?>> nur mit ausführlicher Biografie</label>
        </div>
        <p class="gedaempft">Alle ausgefüllten Felder müssen zutreffen. Die erweiterte Suche lässt sich mit einem Suchbegriff oben kombinieren.</p>
        <p><a href="/suche">Alle Felder leeren</a></p>
    </details>
</form>

<?php if ($ergebnis !== null): ?>
    <p class="trefferzahl" role="status"><?= mz($ergebnis['gesamt'], 'Treffer', 'Treffer') ?></p>

    <?php if ($ergebnis['gesamt'] === 0): ?>
        <div class="keine-treffer">
            <p>Keine Treffer.</p>
            <?php if ($ergebnis['aehnlich'] !== []): ?>
                <p>Meinten Sie:
                    <?php foreach ($ergebnis['aehnlich'] as $i => $n): ?><?= $i ? ', ' : '' ?><a href="/suche?q=<?= e(rawurlencode($n)) ?>"><?= e($n) ?></a><?php endforeach; ?>?
                </p>
            <?php endif; ?>
            <p>Tipps: Prüfen Sie die Schreibweise, suchen Sie nur nach dem Nachnamen oder nutzen Sie die erweiterte Suche.</p>
        </div>
    <?php endif; ?>

    <?php if ($ergebnis['steine'] !== []): ?>
        <section class="treffergruppe">
            <?php $mitSchwelle = array_filter($ergebnis['steine'], fn($s) => Format::istSchwelle($s)) !== []; ?>
            <h2><?= $mitSchwelle ? 'Personen und Stolperschwellen' : 'Personen' ?> (<?= count($ergebnis['steine']) ?>)</h2>
            <ul class="trefferliste">
                <?php foreach ($ergebnis['steine'] as $s): ?>
                    <li>
                        <a href="<?= e(link_stein($s)) ?>" class="treffer-titel"><?= e(Format::name($s)) ?></a>
                        <span class="treffer-meta"><?= e(implode(' · ', array_filter([Format::lebensdaten($s), Format::adresse($s), $s['stadtteil']]))) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($ergebnis['orte'] !== []): ?>
        <section class="treffergruppe">
            <h2>Verlegeorte (<?= count($ergebnis['orte']) ?>)</h2>
            <ul class="trefferliste">
                <?php foreach ($ergebnis['orte'] as $o): ?>
                    <li>
                        <a href="<?= e(Links::ort($o)) ?>" class="treffer-titel"><?= e(Format::adresse($o)) ?></a>
                        <span class="treffer-meta"><?= e(implode(' · ', array_filter([$o['stadtteil'], mz((int) $o['steine'], 'Stein', 'Steine'), $o['familien']]))) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($ergebnis['dokumente'] !== []): ?>
        <section class="treffergruppe">
            <h2>In Biografien und Dokumenten (<?= count($ergebnis['dokumente']) ?>)</h2>
            <ul class="trefferliste">
                <?php foreach ($ergebnis['dokumente'] as $d): $s = $d['stein']; ?>
                    <li>
                        <a href="<?= e(link_stein($s)) ?>" class="treffer-titel"><?= e(Format::name($s)) ?></a>
                        <span class="treffer-meta"><?= e(implode(' · ', array_filter([Format::lebensdaten($s), Format::adresse($s)]))) ?></span>
                        <p class="treffer-ausschnitt"><?= $d['ausschnitt'] /* bereits maskiert, nur <mark> */ ?></p>
                        <span class="treffer-quelle">aus: <?= e($d['titel']) ?><?= $d['quelle'] ? ' · Quelle: ' . e($d['quelle']) : '' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
<?php endif; ?>
