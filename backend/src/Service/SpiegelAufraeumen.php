<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Website\Konfig;

/**
 * Spiegelkopien der Dokumente bereinigen (Seite „Speicher“).
 *
 * Spiegel heißen dok_<id>_<JJJJMMTT>.<ext> und liegen flach in spiegel_dir; jedes erneute Spiegeln legt
 * eine neue Kopie an. Je Dokument werden die Kopien nach Inhalt (SHA-1) gruppiert; je Gruppe bleibt eine:
 * die, auf die dokumente.spiegel_pfad verweist, sonst die jüngste. Kopien mit anderem Inhalt
 * (frühere Fassungen) bleiben ebenso wie Kopien von Dokumenten, die es nicht mehr gibt.
 */
final class SpiegelAufraeumen
{
    private PDO $pdo;
    private string $dir;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->dir = rtrim((string) (Config::get('app', [])['spiegel_dir'] ?? ''), '/');
    }

    /**
     * Probelauf, ändert nichts.
     *
     * @param list<string>|null $nurDateien nur diese Dateien als Kandidaten (Ausführen)
     * @return array{loeschbar: list<array>, loeschbar_bytes: int, dokumente: int, fassungen: array{anzahl:int, bytes:int}}
     */
    public function pruefen(?array $nurDateien = null): array
    {
        $doks = [];
        foreach ($this->pdo->query('SELECT id, titel, spiegel_pfad FROM dokumente')->fetchAll() as $d) {
            $doks[(int) $d['id']] = $d;
        }

        $jeDok = [];
        foreach ($this->dir !== '' && is_dir($this->dir) ? (scandir($this->dir) ?: []) : [] as $datei) {
            if (preg_match('/^dok_(\d+)_/', $datei, $m) && is_file($this->dir . '/' . $datei) && isset($doks[(int) $m[1]])) {
                $jeDok[(int) $m[1]][] = $datei;
            }
        }

        $loeschbar = [];
        $betroffen = 0;
        $fassungen = ['anzahl' => 0, 'bytes' => 0];
        foreach ($jeDok as $id => $dateien) {
            if (count($dateien) < 2) {
                continue;
            }
            $aktuell = basename((string) $doks[$id]['spiegel_pfad']);
            $gruppen = [];
            foreach ($dateien as $datei) {
                $gruppen[sha1_file($this->dir . '/' . $datei) ?: $datei][] = $datei;
            }
            if (count($gruppen) > 1) {
                // Frühere Fassungen mit anderem Inhalt bleiben
                foreach ($gruppen as $gruppe) {
                    if (!in_array($aktuell, $gruppe, true)) {
                        $fassungen['anzahl']++;
                        $fassungen['bytes'] += (int) filesize($this->dir . '/' . $this->juengste($gruppe));
                    }
                }
            }
            $vorher = count($loeschbar);
            foreach ($gruppen as $gruppe) {
                if (count($gruppe) < 2) {
                    continue;
                }
                $bleibt = in_array($aktuell, $gruppe, true) ? $aktuell : $this->juengste($gruppe);
                foreach ($gruppe as $datei) {
                    if ($datei === $bleibt || ($nurDateien !== null && !in_array($datei, $nurDateien, true))) {
                        continue;
                    }
                    $loeschbar[] = [
                        'datei'   => $datei,
                        'bytes'   => (int) filesize($this->dir . '/' . $datei),
                        'bleibt'  => $bleibt,
                        'aktuell' => $bleibt === $aktuell,
                        'dokument' => ['typ' => 'dokument', 'id' => $id, 'ort_id' => null, 'name' => (string) $doks[$id]['titel']],
                    ];
                }
            }
            if (count($loeschbar) > $vorher) {
                $betroffen++;
            }
        }
        usort($loeschbar, static fn(array $a, array $b): int => [$a['dokument']['id'], $a['datei']] <=> [$b['dokument']['id'], $b['datei']]);

        Logger::get()->debug('Spiegelkopien geprüft', ['loeschbar' => count($loeschbar), 'dokumente' => $betroffen]);
        return [
            'loeschbar'       => $loeschbar,
            'loeschbar_bytes' => array_sum(array_column($loeschbar, 'bytes')),
            'dokumente'       => $betroffen,
            'fassungen'       => $fassungen,
        ];
    }

    /**
     * Löscht die angegebenen Kopien, wenn sie (frisch geprüft) noch doppelt sind.
     *
     * @param list<string> $dateien
     * @return array{geloescht: list<array>, bytes: int, uebersprungen: list<string>}
     */
    public function ausfuehren(array $dateien, string $benutzer): array
    {
        $dateien = array_values(array_unique(array_map(static fn($d): string => basename((string) $d), $dateien)));
        $pruef   = $this->pruefen($dateien);
        $geloescht = [];
        foreach ($pruef['loeschbar'] as $k) {
            // Die behaltene Kopie muss noch da sein
            if (!is_file($this->dir . '/' . $k['bleibt']) || !@unlink($this->dir . '/' . $k['datei'])) {
                Logger::get()->error('Spiegelkopie nicht gelöscht', ['datei' => $k['datei'], 'bleibt' => $k['bleibt']]);
                continue;
            }
            $geloescht[] = $k;
        }
        $uebersprungen = array_values(array_diff($dateien, array_column($geloescht, 'datei')));

        if ($geloescht) {
            AuditRepository::log($benutzer, 'DELETE', 'spiegelkopien', 0,
                ['dateien' => array_map(static fn(array $k): array => ['datei' => $k['datei'], 'gleich_wie' => $k['bleibt'], 'dokument_id' => $k['dokument']['id']], $geloescht)],
                null
            );
            @unlink(Konfig::cacheDir() . '/speicher/uebersicht.json');
        }
        Logger::get()->warning('Doppelte Spiegelkopien gelöscht', [
            'geloescht' => count($geloescht), 'bytes' => array_sum(array_column($geloescht, 'bytes')),
            'uebersprungen' => count($uebersprungen), 'von' => $benutzer,
        ]);
        return [
            'geloescht'     => $geloescht,
            'bytes'         => array_sum(array_column($geloescht, 'bytes')),
            'uebersprungen' => $uebersprungen,
        ];
    }

    /** Jüngste Kopie: Datum im Namen (dok_<id>_<JJJJMMTT>), dann Änderungszeit */
    private function juengste(array $gruppe): string
    {
        usort($gruppe, fn(string $a, string $b): int => [$this->datum($b), filemtime($this->dir . '/' . $b)] <=> [$this->datum($a), filemtime($this->dir . '/' . $a)]);
        return $gruppe[0];
    }

    private function datum(string $datei): string
    {
        return preg_match('/^dok_\d+_(\d{8})/', $datei, $m) ? $m[1] : '';
    }
}
