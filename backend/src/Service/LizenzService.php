<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;

/**
 * Lädt Urheber und Lizenz von Commons-Fotos nach (Steinfotos und Verlegeort-Fotos),
 * damit die öffentliche Website einen Bildnachweis zeigen kann.
 *
 * Ohne Lizenzangaben (und ohne foto_eigenes) zeigt die Website ein Foto nicht.
 */
class LizenzService
{
    /** Maximale Titel je Commons-Abfrage (API-Grenze für normale Konten) */
    public const MAX_JE_ABFRAGE = 50;

    private \PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /**
     * Fotos auf Commons ohne Lizenzangabe.
     * @return array<int, array{typ: string, id: int, datei: string}>
     */
    public function offene(): array
    {
        $eintraege = [];
        foreach (['stein' => 'stolpersteine', 'ortfoto' => 'verlegeort_fotos'] as $typ => $tabelle) {
            $rows = $this->pdo->query(
                "SELECT id, wikimedia_commons FROM $tabelle
                 WHERE wikimedia_commons IS NOT NULL AND wikimedia_commons <> ''
                   AND foto_eigenes = 0
                   AND (foto_lizenz_name IS NULL OR foto_lizenz_name = '')
                 ORDER BY id"
            )->fetchAll();
            foreach ($rows as $r) {
                $eintraege[] = ['typ' => $typ, 'id' => (int) $r['id'], 'datei' => $r['wikimedia_commons']];
            }
        }
        Logger::get()->debug('Fotos ohne Lizenzangabe ermittelt', ['anzahl' => count($eintraege)]);
        return $eintraege;
    }

    /**
     * Fragt Commons für die Einträge ab (eine Abfrage) und speichert Urheber/Lizenz.
     *
     * @param array<int, array{typ: string, id: int}> $eintraege
     * @return array<int, array{typ: string, id: int, ergebnis: string, lizenz?: ?string, autor?: ?string}>
     * @throws FotoException bei Drosselung (503) oder wenn Commons nicht erreichbar ist
     */
    public function nachladen(array $eintraege, string $benutzer): array
    {
        $eintraege = array_slice($eintraege, 0, self::MAX_JE_ABFRAGE);
        $tabellen  = ['stein' => 'stolpersteine', 'ortfoto' => 'verlegeort_fotos'];

        // Dateinamen aus der DB lesen (nie dem Client vertrauen)
        $zeilen = [];
        foreach ($eintraege as $e) {
            $typ = (string) ($e['typ'] ?? '');
            $id  = (int) ($e['id'] ?? 0);
            if (!isset($tabellen[$typ]) || $id <= 0) {
                continue;
            }
            $stmt = $this->pdo->prepare("SELECT wikimedia_commons FROM {$tabellen[$typ]} WHERE id = ?");
            $stmt->execute([$id]);
            $datei = $stmt->fetchColumn();
            if ($datei) {
                $zeilen[] = ['typ' => $typ, 'id' => $id, 'datei' => (string) $datei];
            }
        }
        if ($zeilen === []) {
            return [];
        }

        $commons = new CommonsService();
        $treffer = [];
        foreach ($commons->dateien(array_column($zeilen, 'datei')) as $k) {
            $treffer[CommonsService::vergleichsname($k['datei'])] = $k;
        }

        $foto      = new FotoService();
        $ergebnis  = [];
        foreach ($zeilen as $z) {
            $k = $treffer[CommonsService::vergleichsname($z['datei'])] ?? null;
            if ($k === null) {
                Logger::get()->warning('Commons-Datei für Lizenz nicht gefunden', $z);
                $ergebnis[] = ['typ' => $z['typ'], 'id' => $z['id'], 'ergebnis' => 'nicht_gefunden'];
                continue;
            }
            $felder = $foto->lizenzFelder([
                'autor'           => $k['autor'] ?? '',
                'lizenz_name'     => $k['lizenz_name'] ?? null,
                'lizenz_url'      => $k['lizenz_url'] ?? null,
                'hochgeladen_von' => $k['hochgeladen_von'] ?? null,
            ]);
            if ($felder['foto_eigenes'] === 0 && empty($felder['foto_lizenz_name'])) {
                Logger::get()->warning('Commons-Datei ohne Lizenzangabe', $z);
                $ergebnis[] = ['typ' => $z['typ'], 'id' => $z['id'], 'ergebnis' => 'ohne_lizenz'];
                continue;
            }

            $tabelle = $tabellen[$z['typ']];
            $this->pdo->prepare(
                "UPDATE $tabelle SET foto_eigenes = ?, foto_lizenz_autor = ?, foto_lizenz_name = ?, foto_lizenz_url = ?,
                        geaendert_von = ? WHERE id = ?"
            )->execute([
                $felder['foto_eigenes'],
                $felder['foto_lizenz_autor'] !== null ? mb_substr($felder['foto_lizenz_autor'], 0, 255) : null,
                $felder['foto_lizenz_name'] !== null ? mb_substr($felder['foto_lizenz_name'], 0, 100) : null,
                $felder['foto_lizenz_url'] !== null ? mb_substr($felder['foto_lizenz_url'], 0, 255) : null,
                $benutzer,
                $z['id'],
            ]);
            $ergebnis[] = [
                'typ'      => $z['typ'],
                'id'       => $z['id'],
                'ergebnis' => $felder['foto_eigenes'] ? 'eigen' : 'aktualisiert',
                'lizenz'   => $felder['foto_lizenz_name'],
                'autor'    => $felder['foto_lizenz_autor'],
            ];
        }

        Logger::get()->info('Lizenzangaben nachgeladen', [
            'angefragt'    => count($zeilen),
            'aktualisiert' => count(array_filter($ergebnis, fn($e) => in_array($e['ergebnis'], ['aktualisiert', 'eigen'], true))),
        ]);
        return $ergebnis;
    }
}
