<?php
/**
 * Dokument-Link: Titel, Format, Größe, Quelle – immer zum Original beim Anbieter.
 * @var array $d  Dokumentzeile (titel, quelle_url, quelle, quelle_name, quelle_website, groesse_bytes, url_status)
 * @var string $ueberschrift  z. B. „Ausführliche Biografie“
 */
use Stolpersteine\Website\Format;

$titel  = Format::dokumentTitel($d['titel']);
$quelle = $d['quelle_name'] ?: ($d['quelle'] ?: Format::domain($d['quelle_url']));
$domain = Format::domain($d['quelle_url']);
$format = preg_match('/\.pdf(\?|$)/i', (string) $d['quelle_url']) || stripos((string) $d['titel'], '.pdf') !== false ? 'PDF' : null;
$groesse = Format::groesse($d['groesse_bytes'] !== null ? (int) $d['groesse_bytes'] : null);
$defekt = $d['url_status'] !== null && (int) $d['url_status'] !== 200;
$anbieter = $quelle ?: ($domain ?: 'eines anderen Anbieters');
$ziel     = $domain && $domain !== $quelle ? $anbieter . ' (' . $domain . ')' : $anbieter;
?>
    <div class="dokument">
        <span class="dokument-icon"><?= icon('dokument') ?></span>
        <div>
            <p class="dokument-art"><?= e($ueberschrift) ?></p>
            <p class="dokument-titel">
                <a href="<?= e($d['quelle_url']) ?>" target="_blank" rel="noopener"><?= e($titel) ?><?= icon('extern') ?><span class="visually-hidden"> (externes Angebot: Sie verlassen diese Webseite, öffnet sich in einem neuen Fenster)</span></a>
            </p>
            <p class="dokument-meta">
                <?= e(implode(' · ', array_filter([$format, $groesse]))) ?>
                <?php if ($quelle): ?>
                    <?= $format || $groesse ? '·' : '' ?> Quelle: <?php if (!empty($d['quelle_website'])): ?><a href="<?= e($d['quelle_website']) ?>" target="_blank" rel="noopener"><?= e($quelle) ?></a><?php else: ?><?= e($quelle) ?><?php endif; ?><?= $domain && $domain !== $quelle ? ' (' . e($domain) . ')' : '' ?>
                <?php endif; ?>
            </p>
            <p class="dokument-extern"><?= icon('extern') ?> <span><strong>Externes Angebot:</strong> Dieses Dokument gehört nicht zu dieser Webseite.
                Der Link führt Sie zur Webseite von <?= e($ziel) ?> – Sie verlassen damit dieses Angebot.
                Für den Inhalt ist allein der Anbieter verantwortlich.</span></p>
            <?php if ($defekt): ?>
                <p class="dokument-warnung">Das Dokument ist derzeit beim Anbieter nicht erreichbar.
                    <a href="https://web.archive.org/web/*/<?= e($d['quelle_url']) ?>" target="_blank" rel="noopener">Im Webarchiv suchen</a></p>
            <?php endif; ?>
        </div>
    </div>
