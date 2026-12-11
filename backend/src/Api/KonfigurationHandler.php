<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;

class KonfigurationHandler extends BaseHandler
{
    // GET /konfiguration  – gibt alle Schlüssel/Wert-Paare zurück
    public function index(array $params): void
    {
        Auth::required();

        $pdo  = Database::connection();
        $stmt = $pdo->query('SELECT schluessel, wert FROM konfiguration ORDER BY schluessel');
        $rows = $stmt->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['schluessel']] = $row['wert'];
        }

        Response::success($result);
    }

    // GET /konfiguration/details – alle Einträge mit Beschreibung (für die Bearbeitung)
    public function details(array $params): void
    {
        Auth::requireAdmin();
        $rows = Database::connection()->query('SELECT schluessel, wert, beschreibung FROM konfiguration ORDER BY schluessel')->fetchAll();
        Response::success($rows);
    }

    // PUT /konfiguration  {schluessel: wert, …} – nur vorhandene Schlüssel, nur Admins
    public function update(array $params): void
    {
        $user = Auth::requireAdmin();
        $body = $this->jsonBody();
        if ($body === []) {
            Response::error('Keine Werte übergeben.', 422);
        }

        $pdo       = Database::connection();
        $vorhanden = $pdo->query('SELECT schluessel, wert FROM konfiguration')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $unbekannt = array_diff(array_keys($body), array_keys($vorhanden));
        if ($unbekannt !== []) {
            Response::error('Unbekannte Schlüssel: ' . implode(', ', $unbekannt), 422);
        }

        $stmt      = $pdo->prepare('UPDATE konfiguration SET wert = ? WHERE schluessel = ?');
        $geaendert = [];
        foreach ($body as $schluessel => $wert) {
            $wert = $wert === null ? null : trim((string) $wert);
            $wert = $wert === '' ? null : $wert;
            if ($wert === $vorhanden[$schluessel]) {
                continue;
            }
            $stmt->execute([$wert, $schluessel]);
            $geaendert[$schluessel] = $wert;
        }

        if ($geaendert !== []) {
            AuditRepository::log($user['benutzername'], 'UPDATE', 'konfiguration', 0,
                array_intersect_key($vorhanden, $geaendert), $geaendert);
        }
        Logger::get()->info('Konfiguration geändert', ['schluessel' => array_keys($geaendert), 'benutzer' => $user['benutzername']]);
        Response::success(['geaendert' => array_keys($geaendert)]);
    }
}
