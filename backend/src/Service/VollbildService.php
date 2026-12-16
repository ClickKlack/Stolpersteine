<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Website\Konfig;

/**
 * Lokale Vollbilder löschen, deren Original nachweislich auf Commons liegt (Seite „Speicher“).
 *
 * Eine Datei in uploads/ ist löschbar, wenn für JEDEN Datensatz (Verlegeort-Foto, Steinfoto), der auf sie
 * verweist, gilt:
 *  - ein Commons-Dateiname ist eingetragen,
 *  - Commons meldet für diesen Namen denselben SHA-1 wie die lokale Datei (unmittelbar vorher abgefragt),
 *  - die letzte Benutzung (zuletzt_benutzt_am, ersatzweise geaendert_am) liegt länger als die Frist zurück,
 *  - bei Verlegeort-Fotos: kein Zuschnitt ist noch ohne Stein (Foto im Editor in Arbeit).
 * Zuschnitt-Dateien bleiben immer lokal; verweist ein Zuschnitt auf die Datei, bleibt sie ebenfalls.
 *
 * Gelöscht wird die Datei; foto_pfad wird NULL, commons_sha1/commons_geprueft_am/vollbild_entfernt_am
 * werden gesetzt (Audit-Log je Datensatz). Der Datensatz bleibt als „nur Commons“; der Steineditor holt
 * das Vollbild bei Bedarf wieder (gleiche Pixel, die Zuschnitt-Ecken bleiben gültig).
 */
class VollbildService
{
    public const FRIST_STANDARD = 30;
    private const COMMONS_API   = 'https://commons.wikimedia.org/w/api.php';
    private const JE_ANFRAGE    = 50;

    protected PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Frist in Tagen aus der Konfiguration (vollbild_frist_tage), 0 = sofort */
    public function frist(): int
    {
        $st = $this->pdo->prepare('SELECT wert FROM konfiguration WHERE schluessel = ?');
        $st->execute(['vollbild_frist_tage']);
        $wert = $st->fetchColumn();
        return ($wert === false || $wert === null || !is_numeric($wert)) ? self::FRIST_STANDARD : max(0, (int) $wert);
    }

    /**
     * Probelauf: ändert nichts.
     *
     * @param list<string>|null $nurPfade nur diese Dateien prüfen (Ausführen)
     * @return array{frist_tage:int, grenze:string, loeschbar:list<array>, loeschbar_bytes:int,
     *               behalten:list<array>, gruende:list<array>, ohne_commons:array{anzahl:int, bytes:int}}
     */
    public function pruefen(?array $nurPfade = null): array
    {
        $frist  = $this->frist();
        // Zeiten stammen aus NOW() der Datenbank – die Grenze daher auch dort rechnen (Zeitzonen von PHP und DB können abweichen)
        $st = $this->pdo->prepare('SELECT NOW() - INTERVAL ? DAY');
        $st->execute([$frist]);
        $grenze = (string) $st->fetchColumn();
        $dir    = Konfig::uploadDir();

        $dateien = [];
        foreach ($this->datensaetze() as $d) {
            if ($nurPfade !== null && !in_array($d['pfad'], $nurPfade, true)) {
                continue;
            }
            $dateien[$d['pfad']][] = $d;
        }
        $zuschnittPfade = array_flip($this->zuschnittPfade());

        $loeschbar = [];
        $behalten  = [];
        $ohneCommons = ['anzahl' => 0, 'bytes' => 0];
        $kandidaten  = [];   // pfad → [sha1, bytes, datensaetze]

        foreach ($dateien as $pfad => $liste) {
            $voll  = $dir . '/' . $pfad;
            $bytes = is_file($voll) ? (int) filesize($voll) : 0;
            $mitCommons = array_filter($liste, static fn(array $d): bool => $d['commons'] !== null);
            if (!is_file($voll)) {
                continue;   // fehlende Dateien zeigt die Übersicht
            }
            if (!$mitCommons) {
                $ohneCommons['anzahl']++;
                $ohneCommons['bytes'] += $bytes;
                continue;
            }

            $gruende = [];
            foreach ($liste as $d) {
                if ($d['commons'] === null) {
                    $gruende[] = ['code' => 'ohne_commons', 'text' => $this->art($d) . ' ohne Commons-Link'];
                }
                if ($d['zuletzt'] !== null && $d['zuletzt'] > $grenze) {
                    $gruende[] = ['code' => 'frist', 'text' => 'zuletzt benutzt am ' . $this->datum($d['zuletzt'])
                        . ' (löschbar ab ' . $this->datum(date('Y-m-d H:i:s', strtotime($d['zuletzt']) + $frist * 86400)) . ')'];
                }
                if ($d['offen'] > 0) {
                    $gruende[] = ['code' => 'zuschnitte', 'text' => $d['offen'] . ' Zuschnitt(e) noch keinem Stein zugeordnet'];
                }
            }
            if (isset($zuschnittPfade[$pfad])) {
                $gruende[] = ['code' => 'zuschnitt_datei', 'text' => 'Datei wird auch als Zuschnitt benutzt'];
            }

            $eintrag = ['pfad' => $pfad, 'bytes' => $bytes, 'datensaetze' => array_map([$this, 'kurz'], $liste)];
            if ($gruende) {
                $behalten[] = $eintrag + ['gruende' => $this->eindeutig($gruende)];
                continue;
            }
            $kandidaten[$pfad] = $eintrag + ['sha1' => sha1_file($voll) ?: null, 'liste' => $liste];
        }

        // Nur für die übrigen Dateien Commons fragen (gebündelt)
        $namen = [];
        foreach ($kandidaten as $k) {
            foreach ($k['liste'] as $d) {
                $namen[$d['commons']] = true;
            }
        }
        $commons = $namen ? $this->commonsSha1(array_keys($namen)) : [];

        foreach ($kandidaten as $pfad => $k) {
            $gruende = [];
            foreach ($k['liste'] as $d) {
                $c = $commons[$d['commons']] ?? ['sha1' => null, 'fehler' => 'nicht_erreichbar'];
                if ($c['fehler'] === 'fehlt') {
                    $gruende[] = ['code' => 'commons_fehlt', 'text' => 'auf Commons nicht gefunden: ' . $d['commons']];
                } elseif ($c['fehler'] !== null || $c['sha1'] === null) {
                    $gruende[] = ['code' => 'commons_fehler', 'text' => 'Commons nicht erreichbar – später noch einmal prüfen'];
                } elseif (strtolower($c['sha1']) !== $k['sha1']) {
                    $gruende[] = ['code' => 'sha1', 'text' => 'Commons-Datei hat anderen Inhalt (SHA-1 weicht ab): ' . $d['commons']];
                }
            }
            unset($k['liste']);
            if ($gruende) {
                unset($k['sha1']);
                $behalten[] = $k + ['gruende' => $this->eindeutig($gruende)];
            } else {
                $loeschbar[] = $k;
            }
        }

        usort($loeschbar, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        usort($behalten, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        // Gründe zusammengefasst (eine Datei kann mehrere haben)
        $gruende = [];
        foreach ($behalten as $b) {
            foreach (array_unique(array_column($b['gruende'], 'code')) as $code) {
                $gruende[$code] ??= ['code' => $code, 'anzahl' => 0, 'bytes' => 0];
                $gruende[$code]['anzahl']++;
                $gruende[$code]['bytes'] += $b['bytes'];
            }
        }

        Logger::get()->debug('Vollbilder geprüft', [
            'frist' => $frist, 'loeschbar' => count($loeschbar), 'behalten' => count($behalten), 'commons_abfragen' => count($namen),
        ]);
        return [
            'frist_tage'      => $frist,
            'grenze'          => $grenze,
            'loeschbar'       => $loeschbar,
            'loeschbar_bytes' => array_sum(array_column($loeschbar, 'bytes')),
            'behalten'        => $behalten,
            'gruende'         => array_values($gruende),
            'ohne_commons'    => $ohneCommons,
        ];
    }

    /**
     * Löscht die angegebenen Dateien, wenn sie die Regel (frisch geprüft) noch erfüllen.
     *
     * @param list<string> $pfade
     * @return array{geloescht:list<array>, bytes:int, uebersprungen:list<array>}
     */
    public function loeschen(array $pfade, string $benutzer): array
    {
        $pfade  = array_values(array_unique(array_filter(array_map('strval', $pfade))));
        $pruef  = $this->pruefen($pfade);
        $dir    = Konfig::uploadDir();
        $geloescht = [];
        $uebersprungen = array_map(static fn(array $b): array => ['pfad' => $b['pfad'], 'gruende' => $b['gruende']], $pruef['behalten']);
        $gefunden = array_merge(array_column($pruef['loeschbar'], 'pfad'), array_column($pruef['behalten'], 'pfad'));
        foreach (array_diff($pfade, $gefunden) as $p) {
            $uebersprungen[] = ['pfad' => $p, 'gruende' => [['code' => 'unbekannt', 'text' => 'kein Vollbild eines Fotos (mehr)']]];
        }

        foreach ($pruef['loeschbar'] as $datei) {
            $this->pdo->beginTransaction();
            try {
                foreach ($datei['datensaetze'] as $d) {
                    $this->datensatzUmstellen($d['typ'], $d['id'], $datei['pfad'], $datei['sha1'], $benutzer);
                }
                $voll = $dir . '/' . $datei['pfad'];
                if (is_file($voll) && !@unlink($voll)) {
                    throw new \RuntimeException('Datei konnte nicht gelöscht werden');
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                Logger::get()->error('Vollbild löschen fehlgeschlagen', ['pfad' => $datei['pfad'], 'fehler' => $e->getMessage()]);
                $uebersprungen[] = ['pfad' => $datei['pfad'], 'gruende' => [['code' => 'fehler', 'text' => 'Fehler: ' . $e->getMessage()]]];
                continue;
            }
            Logger::get()->warning('Vollbild gelöscht (liegt auf Commons)', [
                'pfad' => $datei['pfad'], 'bytes' => $datei['bytes'], 'sha1' => $datei['sha1'],
                'datensaetze' => array_map(static fn(array $d): string => $d['typ'] . ':' . $d['id'], $datei['datensaetze']),
                'von' => $benutzer,
            ]);
            $geloescht[] = $datei;
        }

        if ($geloescht) {
            // Speicherübersicht neu berechnen lassen
            @unlink(Konfig::cacheDir() . '/speicher/uebersicht.json');
        }
        Logger::get()->info('Vollbilder löschen ausgeführt', [
            'angefragt' => count($pfade), 'geloescht' => count($geloescht), 'uebersprungen' => count($uebersprungen), 'von' => $benutzer,
        ]);
        return [
            'geloescht'     => $geloescht,
            'bytes'         => array_sum(array_column($geloescht, 'bytes')),
            'uebersprungen' => $uebersprungen,
        ];
    }

    /**
     * SHA-1 je Commons-Dateiname (gebündelt, frisch, Weiterleitungen werden verfolgt).
     * Überschreibbar für Tests (kein Netz).
     *
     * @param list<string> $namen Dateinamen ohne „File:“, Unterstriche oder Leerzeichen
     * @return array<string, array{sha1: ?string, fehler: ?string}> fehler: null | 'fehlt' | 'nicht_erreichbar'
     */
    protected function commonsSha1(array $namen): array
    {
        $ergebnis = [];
        foreach (array_chunk($namen, self::JE_ANFRAGE) as $block) {
            $titel = [];
            foreach ($block as $n) {
                $titel[$n] = 'File:' . str_replace('_', ' ', $n);
            }
            $url = self::COMMONS_API . '?' . http_build_query([
                'action' => 'query', 'prop' => 'imageinfo', 'iiprop' => 'sha1', 'redirects' => 1,
                'titles' => implode('|', $titel), 'format' => 'json', 'formatversion' => 2,
                'maxage' => 0, 'smaxage' => 0, 'requestid' => bin2hex(random_bytes(6)),
            ]);
            $json = HttpClient::get($url, 30);
            $data = $json !== false ? json_decode($json, true) : null;
            if (!is_array($data) || !isset($data['query'])) {
                Logger::get()->warning('Commons-API: SHA-1-Abfrage fehlgeschlagen', ['anzahl' => count($block)]);
                foreach ($block as $n) {
                    $ergebnis[$n] = ['sha1' => null, 'fehler' => 'nicht_erreichbar'];
                }
                continue;
            }
            $umleitung = [];
            foreach (array_merge($data['query']['normalized'] ?? [], $data['query']['redirects'] ?? []) as $u) {
                $umleitung[$u['from']] = $u['to'];
            }
            $seiten = [];
            foreach ($data['query']['pages'] ?? [] as $s) {
                $seiten[$s['title']] = $s;
            }
            foreach ($titel as $n => $t) {
                for ($i = 0; $i < 3 && isset($umleitung[$t]); $i++) {
                    $t = $umleitung[$t];
                }
                $s = $seiten[$t] ?? null;
                $sha1 = $s['imageinfo'][0]['sha1'] ?? null;
                $ergebnis[$n] = ($s === null || !empty($s['missing']) || $sha1 === null)
                    ? ['sha1' => null, 'fehler' => 'fehlt']
                    : ['sha1' => strtolower($sha1), 'fehler' => null];
            }
        }
        return $ergebnis;
    }

    // --------------------------------------------------------------------------------------

    /** Datensätze mit lokaler Datei: Verlegeort-Fotos und Steinfotos */
    private function datensaetze(): array
    {
        $ort = "CONCAT_WS(' ', st.name, v.hausnummer_aktuell)";
        $lok = 'JOIN adress_lokationen a ON a.id = v.adress_lokation_id JOIN strassen st ON st.id = a.strasse_id';
        $sql = [
            "SELECT 'ortfoto' AS typ, f.id, f.foto_pfad, f.wikimedia_commons, COALESCE(f.zuletzt_benutzt_am, f.geaendert_am),
                    v.id, CONCAT($ort, ' (Foto ', f.id, ')'),
                    (SELECT COUNT(*) FROM verlegeort_foto_zuschnitte z WHERE z.verlegeort_foto_id = f.id AND z.stolperstein_id IS NULL)
             FROM verlegeort_fotos f JOIN verlegeorte v ON v.id = f.verlegeort_id $lok
             WHERE f.foto_pfad IS NOT NULL AND f.foto_pfad <> ''",
            "SELECT 'stein', s.id, s.foto_pfad, s.wikimedia_commons, COALESCE(s.zuletzt_benutzt_am, s.geaendert_am),
                    v.id, IF(s.typ = 'schwelle', CONCAT('Schwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname)), 0
             FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id
             JOIN verlegeorte v ON v.id = s.verlegeort_id $lok
             WHERE s.foto_pfad IS NOT NULL AND s.foto_pfad <> ''",
        ];
        $ergebnis = [];
        foreach ($sql as $q) {
            foreach ($this->pdo->query($q)->fetchAll(PDO::FETCH_NUM) as [$typ, $id, $pfad, $commons, $zuletzt, $ortId, $name, $offen]) {
                $commons = trim((string) $commons);
                $ergebnis[] = [
                    'typ' => $typ, 'id' => (int) $id, 'pfad' => $pfad,
                    'commons' => $commons !== '' ? str_replace(' ', '_', $commons) : null,
                    'zuletzt' => $zuletzt, 'ort_id' => (int) $ortId, 'name' => (string) $name, 'offen' => (int) $offen,
                ];
            }
        }
        return $ergebnis;
    }

    /** @return list<string> */
    private function zuschnittPfade(): array
    {
        return $this->pdo->query('SELECT dateipfad FROM verlegeort_foto_zuschnitte')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function datensatzUmstellen(string $typ, int $id, string $pfad, string $sha1, string $benutzer): void
    {
        $tabelle = $typ === 'ortfoto' ? 'verlegeort_fotos' : 'stolpersteine';
        $st = $this->pdo->prepare("SELECT * FROM $tabelle WHERE id = ? FOR UPDATE");
        $st->execute([$id]);
        $alt = $st->fetch(PDO::FETCH_ASSOC);
        if (!$alt || $alt['foto_pfad'] !== $pfad) {
            throw new \RuntimeException("$tabelle $id verweist nicht mehr auf die Datei");
        }
        $hash = $typ === 'ortfoto' ? ', hash = NULL' : '';
        $this->pdo->prepare(
            "UPDATE $tabelle SET foto_pfad = NULL$hash, commons_sha1 = ?, commons_geprueft_am = NOW(),
                    vollbild_entfernt_am = NOW(), geaendert_von = ? WHERE id = ?"
        )->execute([$sha1, $benutzer, $id]);
        $st->execute([$id]);
        AuditRepository::log($benutzer, 'UPDATE', $tabelle, $id, $alt, $st->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    private function kurz(array $d): array
    {
        return ['typ' => $d['typ'], 'id' => $d['id'], 'ort_id' => $d['ort_id'], 'name' => $d['name'],
                'commons' => $d['commons'], 'zuletzt' => $d['zuletzt']];
    }

    private function art(array $d): string
    {
        return ($d['typ'] === 'ortfoto' ? 'Verlegeort-Foto ' : 'Stein ') . $d['id'];
    }

    private function datum(string $zeit): string
    {
        return date('d.m.Y', strtotime($zeit));
    }

    private function eindeutig(array $gruende): array
    {
        $gesehen = [];
        foreach ($gruende as $g) {
            $gesehen[$g['code'] . "\0" . $g['text']] = $g;
        }
        return array_values($gesehen);
    }
}
