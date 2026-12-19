<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Gegenseitige Verweise zwischen einem Gesamtbild (Verlegeort-Foto) und den Einzelbildern
 * (Zuschnitte → Stein-Fotos) auf Commons, mit den dafür vorgesehenen Vorlagen:
 * Gesamtbild {{Image extracted|…}} in |other versions=, Einzelbild {{Extracted from|…}} in |source=.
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
     * Verweise für ein Verlegeort-Foto in beide Richtungen ergänzen:
     * Gesamtbild → {{Image extracted|…}} in |other versions=, Einzelbild → {{Extracted from|…}} in |source=.
     * Ältere eigene Links ([[:File:…]] in |other versions=) werden dabei durch die Vorlagen ersetzt.
     * Ist der Server bei Commons gesperrt (bekannt oder beim ersten Speichern erkannt), wird nichts
     * gespeichert: 'manuell' sagt dann je Seite, welche Zeilen von Hand einzutragen sind.
     * @return array{geaendert: string[], unveraendert: string[], hinweise: string[],
     *               seiten: array<array{datei: string, rolle: string, verweis: string, status: string, url: string}>,
     *               manuell: array<array{datei: string, bearbeiten: string, zeile: string}>, gesperrt: ?string}
     */
    public function synchronisieren(int $fotoId, bool $nurPlanen = false): array
    {
        $this->nurPlanen = $nurPlanen;
        $paare = $this->paareWo('z.verlegeort_foto_id = ?', [$fotoId]);
        $ergebnis = ['geaendert' => [], 'unveraendert' => [], 'hinweise' => [], 'manuell' => [], 'seiten' => [],
                     'gesperrt' => $nurPlanen && ($s = CommonsUploadService::bekannteSperre()) ? CommonsUploadService::sperreMeldung($s) : null];
        if ($paare === []) {
            return $ergebnis;
        }
        $gesamt = $paare[0]['gesamt'];
        $einzel = array_column($paare, 'einzel');

        // Gesamtbild → alle Einzelbilder (eine Bearbeitung)
        $this->bearbeiteSeite($gesamt, fn(string $t) => self::gesamtbildVerweise($t, $einzel),
            'Ausschnitte mit {{Image extracted}} verlinkt', $ergebnis,
            'Gesamtbild', '{{Image extracted}} mit ' . count($einzel) . (count($einzel) === 1 ? ' Ausschnitt' : ' Ausschnitten'));
        // Einzelbild → Gesamtbild
        foreach ($einzel as $datei) {
            $this->bearbeiteSeite($datei, fn(string $t) => self::einzelbildVerweis($t, $gesamt),
                'Gesamtbild mit {{Extracted from}} verlinkt', $ergebnis, 'Ausschnitt', '{{Extracted from}} → Gesamtbild');
        }
        Logger::get()->info('Commons-Verweise abgeglichen', ['foto_id' => $fotoId] + $ergebnis);
        return $ergebnis;
    }

    /**
     * Gesamtbild: Ausschnitte in {{Image extracted|A.jpg|B.jpg}} führen.
     * Gibt es die Vorlage schon, werden fehlende Dateien angehängt; sonst kommt sie nach |other versions=,
     * und dort stehende Links auf genau diese Ausschnitte (ältere App-Fassung) entfallen.
     * @return ?string neuer Text, unveränderter Text (nichts zu tun) oder null (nicht sicher automatisch möglich)
     */
    public static function gesamtbildVerweise(string $text, array $einzel): ?string
    {
        $einzel = array_values(array_unique(array_map([self::class, 'dateiname'], $einzel)));

        // Vorhandene Vorlage (auch Kurzformen) ergänzen
        if (preg_match(self::IMAGE_EXTRACTED, $text, $m, PREG_OFFSET_CAPTURE)) {
            $params = self::parameter($m[2][0] ?? '');
            $fehlend = array_values(array_filter($einzel, fn($d) => !in_array($d, $params, true)));
            if ($fehlend !== []) {
                $innen = rtrim($m[2][0] ?? '');
                $trenner = str_contains($innen, "\n") ? "\n|" : '|';
                $neu = '{{' . $m[1][0] . $innen . $trenner . implode($trenner, $fehlend)
                    . (str_contains($innen, "\n") && preg_match('/\n\s*\}\}$/', $m[0][0]) ? "\n" : '') . '}}';
                $text = substr_replace($text, $neu, $m[0][1], strlen($m[0][0]));
            }
            return self::linksEntfernen($text, $einzel);
        }

        $vorlage = '{{Image extracted|' . implode('|', $einzel) . '}}';
        $param = self::otherVersions($text);
        if ($param !== null) {
            [$start, $laenge, $kopf, $wert] = $param;
            $rest = self::ohneLinks($wert, $einzel);
            if (preg_match('/<gallery|\{\{\s*other/i', $rest)) {
                return null;
            }
            $neu = $kopf . ($rest === '' ? $vorlage : $rest . "\n" . $vorlage);
            return substr_replace($text, $neu, $start, $laenge);
        }
        return self::parameterEinfuegen($text, 'other versions', $vorlage);
    }

    /**
     * Einzelbild: Herkunft als {{Extracted from|Gesamt.jpg}} in |source= (hinter {{own}} o. Ä.),
     * dazu entfällt ein älterer Link „[[:File:Gesamt.jpg]] (Gesamtbild)“ in |other versions=.
     * Nennt die Seite schon ein anderes Ausgangsbild, wird nichts geändert (null).
     * @return ?string neuer Text, unveränderter Text (nichts zu tun) oder null (nicht sicher automatisch möglich)
     */
    public static function einzelbildVerweis(string $text, string $gesamt): ?string
    {
        $gesamt = self::dateiname($gesamt);
        if (preg_match_all(self::EXTRACTED_FROM, $text, $alle)) {
            $quellen = array_map([self::class, 'dateiname'], $alle[1]);
            if (!in_array($gesamt, $quellen, true)) {
                return null;
            }
            return self::linksEntfernen($text, [$gesamt]);
        }
        $vorlage = '{{Extracted from|' . $gesamt . '}}';
        if (preg_match('/^(\s*\|\s*source\s*=)(.*)$/mi', $text, $m, PREG_OFFSET_CAPTURE)) {
            $wert = rtrim($m[2][0]);
            $neu = $m[1][0] . ($wert === '' ? $vorlage : $wert . '<br>' . $vorlage);
            $text = substr_replace($text, $neu, $m[0][1], strlen($m[0][0]));
        } else {
            $text = self::parameterEinfuegen($text, 'source', $vorlage);
            if ($text === null) {
                return null;
            }
        }
        return self::linksEntfernen($text, [$gesamt]);
    }

    /** Zeilen, die im neuen Text anders sind – zum Eintragen von Hand */
    public static function geaenderteZeilen(string $alt, string $neu): array
    {
        return array_values(array_diff(explode("\n", $neu), explode("\n", $alt)));
    }

    // ----- intern ------------------------------------------------------

    /** {{Image extracted|…}} samt Kurzformen; Gruppe 1: Vorlagenname, Gruppe 2: Parameter ab „|“ */
    private const IMAGE_EXTRACTED = '/\{\{\s*(Image[ _]extracted|ImageExtracted|Extracted|IE)[ \t]*((?:\s*\|[^{}]*)?)\}\}/i';
    /** {{Extracted from|Datei}}; Gruppe 1: Datei */
    private const EXTRACTED_FROM = '/\{\{\s*Extracted[ _]from\s*\|\s*([^|}]+?)\s*[|}]/i';

    /** Einheitlicher Dateiname: ohne Namensraum, Leerzeichen statt Unterstrich, erster Buchstabe groß */
    private static function dateiname(string $d): string
    {
        $d = trim(str_replace('_', ' ', $d));
        $d = preg_replace('/^:?\s*(File|Datei|Image|Bild)\s*:\s*/i', '', $d);
        $d = trim(preg_replace('/\s+/u', ' ', $d));
        return mb_strtoupper(mb_substr($d, 0, 1)) . mb_substr($d, 1);
    }

    /** Positionsparameter einer Vorlage (Text ab dem ersten „|“) als Dateinamen */
    private static function parameter(string $innen): array
    {
        $teile = array_map('trim', explode('|', $innen));
        $teile = array_filter($teile, fn($t) => $t !== '' && !str_contains($t, '='));
        return array_values(array_map([self::class, 'dateiname'], $teile));
    }

    /**
     * |other versions= in {{Information}}: Wert bis zum nächsten Parameter oder Vorlagenende.
     * @return ?array{0: int, 1: int, 2: string, 3: string} [Start, Länge, „|other versions=“, Wert]
     */
    private static function otherVersions(string $text): ?array
    {
        if (!preg_match('/^([ \t]*\|\s*other[ _]versions\s*=)(.*?)(?=\n\s*\||\n\s*\}\}|\z)/msi', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        return [$m[0][1], strlen($m[0][0]), $m[1][0], trim($m[2][0])];
    }

    /** Links [[:File:X]] (mit Zusatz „(Gesamtbild)“) auf die genannten Dateien und überzählige <br> entfernen */
    private static function ohneLinks(string $wert, array $dateien): string
    {
        $wert = preg_replace_callback('/\[\[\s*:\s*(?:File|Datei|Image|Bild)\s*:\s*([^\]|]+)(?:\|[^\]]*)?\]\](\s*\(Gesamtbild\))?/i',
            fn($m) => in_array(self::dateiname($m[1]), $dateien, true) ? '' : $m[0], $wert);
        $wert = preg_replace('#^(\s*<br\s*/?>\s*)+|(\s*<br\s*/?>\s*)+$#i', '', trim($wert));
        $wert = preg_replace('#(\s*<br\s*/?>\s*){2,}#i', '<br>', $wert);
        return trim($wert);
    }

    /** Alte Links auf die Dateien aus |other versions= entfernen (Rest bleibt stehen) */
    private static function linksEntfernen(string $text, array $dateien): string
    {
        $param = self::otherVersions($text);
        if ($param === null) {
            return $text;
        }
        [$start, $laenge, $kopf, $wert] = $param;
        $rest = self::ohneLinks($wert, $dateien);
        return $rest === $wert ? $text : substr_replace($text, $kopf . $rest, $start, $laenge);
    }

    /** Neuen Parameter in {{Information}} einfügen: nach |author=/|source=, sonst direkt nach {{Information */
    private static function parameterEinfuegen(string $text, string $name, string $wert): ?string
    {
        if (!preg_match('/\{\{\s*Information\s*/i', $text, $info, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        if (preg_match('/^[ \t]*\|\s*author\s*=.*$/mi', $text, $m, PREG_OFFSET_CAPTURE, $info[0][1])
            || preg_match('/^[ \t]*\|\s*source\s*=.*$/mi', $text, $m, PREG_OFFSET_CAPTURE, $info[0][1])) {
            $ende = $m[0][1] + strlen($m[0][0]);
        } else {
            $ende = $info[0][1] + strlen(rtrim($info[0][0]));
        }
        return substr($text, 0, $ende) . "\n|{$name}=" . $wert . substr($text, $ende);
    }

    /** Seite lesen, mit $aendern umbauen, speichern – oder bei Sperre die Zeilen zum Eintragen sammeln */
    private function bearbeiteSeite(string $datei, callable $aendern, string $grund, array &$ergebnis, string $rolle, string $verweis): void
    {
        $titel = 'File:' . str_replace('_', ' ', $datei);
        $basis = preg_replace('#/w/api\.php$#', '', $this->commons->apiUrl());
        // Übersicht je Seite für die Anzeige: Rolle, Vorlage, Ergebnis, Link
        // Achtung: keine Pfeilfunktion – die sähe $ergebnis nur als Kopie
        $eintrag = function (string $status) use (&$ergebnis, $datei, $rolle, $verweis, $basis, $titel): void {
            $ergebnis['seiten'][] = [
                'datei' => str_replace('_', ' ', $datei), 'rolle' => $rolle, 'verweis' => $verweis, 'status' => $status,
                'url' => $basis . '/wiki/' . str_replace('%3A', ':', rawurlencode(str_replace(' ', '_', $titel))),
            ];
        };
        $seite = $this->commons->seiteLesen($titel);
        if ($seite === null) {
            $ergebnis['hinweise'][] = "„{$datei}“ gibt es auf Commons nicht.";
            $eintrag('fehlt');
            return;
        }
        $neu = $aendern($seite['text']);
        if ($neu === null) {
            $ergebnis['hinweise'][] = "„{$datei}“: Die Seite hat ein Format, das nicht automatisch ergänzt wird – bitte von Hand.";
            $eintrag('Format unklar – von Hand');
            return;
        }
        if ($neu === $seite['text']) {
            $ergebnis['unveraendert'][] = $datei;
            $eintrag('schon vorhanden');
            return;
        }
        if (!$this->nurPlanen) {
            try {
                $this->commons->bearbeiten($titel, $neu, $grund . ' (Stolpersteine-App)', $seite);
                $ergebnis['geaendert'][] = $datei;
                $eintrag('eingetragen');
                return;
            } catch (CommonsSperreException $e) {
                // Ab hier nur noch planen – Bearbeitungen von diesem Server gehen nicht
                $this->nurPlanen = true;
                $ergebnis['gesperrt'] = $e->getMessage();
            }
        }
        $eintrag($ergebnis['gesperrt'] ? 'von Hand eintragen' : 'würde eingetragen');
        $ergebnis['manuell'][] = [
            'datei'      => $datei,
            'bearbeiten' => $basis . '/w/index.php?title=' . rawurlencode(str_replace(' ', '_', $titel)) . '&action=edit',
            'zeile'      => implode("\n", array_map('trim', self::geaenderteZeilen($seite['text'], $neu))),
        ];
    }

    /** Paare (Gesamtbild, Einzelbild), beide eigene Fotos auf Commons, Einzelbild = gespeicherter Zuschnitt */
    protected function paareWo(string $bedingung, array $werte): array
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
