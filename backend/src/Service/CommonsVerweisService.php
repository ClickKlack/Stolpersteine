<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Gegenseitige Verweise („other versions“) zwischen einem Gesamtbild (Verlegeort-Foto) und den
 * Einzelbildern (Zuschnitte → Stein-Fotos) auf Commons.
 *
 * Berücksichtigt nur eigene Fotos: das Gesamtbild muss als eigenes markiert sein, und das Stein-Foto
 * muss inhaltlich der gespeicherte Zuschnitt sein (gleiche SHA-1). Fremde Seiten werden nicht angefasst.
 */
class CommonsVerweisService
{
    private CommonsUploadService $commons;
    private string $uploadDir;
    /** true: nichts speichern, nur sagen, was auf welcher Seite einzutragen ist (Server gesperrt) */
    private bool $nurPlanen = false;

    public function __construct(CommonsUploadService $commons)
    {
        $this->commons   = $commons;
        $this->uploadDir = rtrim((string) (Config::get('app')['upload_dir'] ?? ''), '/');
    }

    /** Gesamtbild (eigenes, auf Commons) zu einem Stein, dessen Foto ein Zuschnitt daraus ist – sonst null */
    public function fotoZuStein(int $steinId): ?int
    {
        foreach ($this->paareWo('z.stolperstein_id = ?', [$steinId]) as $p) {
            return $p['foto_id'];
        }
        return null;
    }

    /**
     * Verweise für ein Verlegeort-Foto in beide Richtungen ergänzen.
     * Ist der Server bei Commons gesperrt (bekannt oder beim ersten Speichern erkannt), wird nichts
     * gespeichert: 'manuell' sagt dann je Seite, welche Zeile von Hand einzutragen ist.
     * @return array{geaendert: string[], unveraendert: string[], hinweise: string[],
     *               manuell: array<array{datei: string, bearbeiten: string, zeile: string}>, gesperrt: ?string}
     */
    public function synchronisieren(int $fotoId, bool $nurPlanen = false): array
    {
        $this->nurPlanen = $nurPlanen;
        $paare = $this->paareWo('z.verlegeort_foto_id = ?', [$fotoId]);
        $ergebnis = ['geaendert' => [], 'unveraendert' => [], 'hinweise' => [], 'manuell' => [],
                     'gesperrt' => $nurPlanen && ($s = CommonsUploadService::bekannteSperre()) ? CommonsUploadService::sperreMeldung($s) : null];
        if ($paare === []) {
            return $ergebnis;
        }
        $gesamt = $paare[0]['gesamt'];

        // Gesamtbild → alle Einzelbilder (eine Bearbeitung)
        $this->ergaenzen($gesamt, array_column($paare, 'einzel'), 'Einzelbilder der Stolpersteine verlinkt', $ergebnis);
        // Einzelbild → Gesamtbild
        foreach ($paare as $p) {
            $this->ergaenzen($p['einzel'], [$gesamt], 'Gesamtbild verlinkt', $ergebnis, ' (Gesamtbild)');
        }
        Logger::get()->info('Commons-Verweise abgeglichen', ['foto_id' => $fotoId] + $ergebnis);
        return $ergebnis;
    }

    /**
     * Fügt Links in |other versions= der {{Information}}-Vorlage ein.
     * Gibt null zurück, wenn nichts zu tun ist oder die Seite nicht sicher bearbeitet werden kann.
     */
    public static function verweiseEinfuegen(string $text, array $dateien, string $zusatz = ''): ?string
    {
        $vergleich = str_replace('_', ' ', $text);
        $fehlend = array_values(array_filter($dateien, function ($d) use ($vergleich) {
            $name = str_replace('_', ' ', $d);
            return stripos($vergleich, 'File:' . $name) === false && stripos($vergleich, 'Datei:' . $name) === false;
        }));
        if ($fehlend === []) {
            return null;
        }
        $links = implode('<br>', array_map(fn($d) => '[[:File:' . str_replace('_', ' ', $d) . ']]' . $zusatz, $fehlend));

        // Vorhandener Parameter in einer Zeile: anhängen
        if (preg_match('/^(\s*\|\s*other[ _]versions\s*=)(.*)$/mi', $text, $m, PREG_OFFSET_CAPTURE)) {
            $wert = rtrim($m[2][0]);
            // Mehrzeilige Werte (z. B. <gallery>) nicht automatisch anfassen
            if (preg_match('/<gallery|\{\{\s*other/i', $wert)) {
                return null;
            }
            $neu = $m[1][0] . ($wert === '' ? $links : $wert . '<br>' . $links);
            return substr_replace($text, $neu, $m[0][1], strlen($m[0][0]));
        }
        // Sonst nach |source= oder |author= innerhalb {{Information}} einfügen
        if (stripos($text, '{{Information') !== false
            && preg_match('/^\s*\|\s*(author|source)\s*=.*$/mi', $text, $m, PREG_OFFSET_CAPTURE)) {
            $ende = $m[0][1] + strlen($m[0][0]);
            return substr($text, 0, $ende) . "\n|other versions=" . $links . substr($text, $ende);
        }
        return null;
    }

    // ----- intern ------------------------------------------------------

    private function ergaenzen(string $datei, array $links, string $grund, array &$ergebnis, string $zusatz = ''): void
    {
        $titel = 'File:' . str_replace('_', ' ', $datei);
        $seite = $this->commons->seiteLesen($titel);
        if ($seite === null) {
            $ergebnis['hinweise'][] = "„{$datei}“ gibt es auf Commons nicht.";
            return;
        }
        $neu = self::verweiseEinfuegen($seite['text'], $links, $zusatz);
        if ($neu === null) {
            $alleDa = array_filter($links, fn($l) => stripos(str_replace('_', ' ', $seite['text']), 'File:' . str_replace('_', ' ', $l)) === false) === [];
            if ($alleDa) {
                $ergebnis['unveraendert'][] = $datei;
            } else {
                $ergebnis['hinweise'][] = "„{$datei}“: „other versions“ hat ein Format, das nicht automatisch ergänzt wird – bitte von Hand.";
            }
            return;
        }
        if (!$this->nurPlanen) {
            try {
                $this->commons->bearbeiten($titel, $neu, $grund . ' (Stolpersteine-App)', $seite);
                $ergebnis['geaendert'][] = $datei;
                return;
            } catch (CommonsSperreException $e) {
                // Ab hier nur noch planen – Bearbeitungen von diesem Server gehen nicht
                $this->nurPlanen = true;
                $ergebnis['gesperrt'] = $e->getMessage();
            }
        }
        // Zeile "|other versions=…" aus dem neuen Text – die trägt man von Hand ein
        preg_match('/^\s*\|\s*other[ _]versions\s*=.*$/mi', $neu, $m);
        $basis = preg_replace('#/w/api\.php$#', '', $this->commons->apiUrl());
        $ergebnis['manuell'][] = [
            'datei'      => $datei,
            'bearbeiten' => $basis . '/w/index.php?title=' . rawurlencode(str_replace(' ', '_', $titel)) . '&action=edit',
            'zeile'      => trim($m[0] ?? ''),
        ];
    }

    /** Paare (Gesamtbild, Einzelbild), beide eigene Fotos auf Commons, Einzelbild = gespeicherter Zuschnitt */
    private function paareWo(string $bedingung, array $werte): array
    {
        $q = Database::connection()->prepare(
            "SELECT f.id AS foto_id, f.wikimedia_commons AS gesamt, s.wikimedia_commons AS einzel,
                    s.foto_pfad AS stein_pfad, z.dateipfad AS zuschnitt_pfad
             FROM verlegeort_foto_zuschnitte z
             JOIN verlegeort_fotos f ON f.id = z.verlegeort_foto_id
             JOIN stolpersteine s    ON s.id = z.stolperstein_id
             WHERE {$bedingung}
               AND f.foto_eigenes = 1 AND f.wikimedia_commons IS NOT NULL
               AND s.foto_eigenes = 1 AND s.wikimedia_commons IS NOT NULL AND s.foto_pfad IS NOT NULL
             ORDER BY z.reihenfolge"
        );
        $q->execute($werte);
        $paare = [];
        foreach ($q->fetchAll() as $r) {
            $a = $this->uploadDir . '/' . $r['stein_pfad'];
            $b = $this->uploadDir . '/' . $r['zuschnitt_pfad'];
            if (is_file($a) && is_file($b) && sha1_file($a) === sha1_file($b)) {
                $paare[] = ['foto_id' => (int) $r['foto_id'], 'gesamt' => $r['gesamt'], 'einzel' => $r['einzel']];
            }
        }
        return $paare;
    }
}
