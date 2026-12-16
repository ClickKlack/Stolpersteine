<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Service\SpeicherService;
use Stolpersteine\Service\SpeicherTaeglich;
use Stolpersteine\Service\SpiegelAufraeumen;
use Stolpersteine\Service\VollbildService;

/**
 * Seite „Speicher“ (nur Admin): Übersicht über den belegten Speicher und dessen Verlauf,
 * Vollbilder löschen, die auf Commons liegen (Probelauf, Ausführen).
 */
class SpeicherHandler extends BaseHandler
{
    // GET /speicher[?neu=1]   neu=1 rechnet neu statt den Zwischenspeicher (10 Minuten) zu nutzen
    public function uebersicht(array $params): void
    {
        $user = Auth::requireAdmin();
        // Durchlaufen und Hashen kann dauern: Sitzung freigeben, Zeitlimit großzügig
        session_write_close();
        set_time_limit(300);

        $neu = ($this->queryParam('neu') ?? '') === '1';
        try {
            $service = new SpeicherService();
            $daten   = $service->uebersicht($neu);
            $daten['verlauf'] = $service->verlauf();
            $daten['taeglich'] = SpeicherTaeglich::letzter();
            $daten['vollbild_auto'] = SpeicherTaeglich::automatischAn();
        } catch (\Throwable $e) {
            Logger::get()->error('Speicherübersicht fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Speicherübersicht konnte nicht berechnet werden.', 500);
        }
        Logger::get()->debug('Speicherübersicht abgerufen', ['neu' => $neu, 'von' => $user['benutzername']]);
        Response::success($daten);
    }

    // GET /speicher/vollbilder   Probelauf: welche Vollbilder könnten weg (ändert nichts)
    public function vollbilderPruefen(array $params): void
    {
        $user = Auth::requireAdmin();
        session_write_close();
        set_time_limit(300);
        try {
            $daten = (new VollbildService())->pruefen();
        } catch (\Throwable $e) {
            Logger::get()->error('Probelauf Vollbilder fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Probelauf fehlgeschlagen.', 500);
        }
        Logger::get()->info('Probelauf Vollbilder löschen', [
            'loeschbar' => count($daten['loeschbar']), 'bytes' => $daten['loeschbar_bytes'], 'von' => $user['benutzername'],
        ]);
        Response::success($daten);
    }

    // POST /speicher/vollbilder/loeschen  {pfade: [...]}   prüft jede Datei erneut (Commons frisch) und löscht sie
    public function vollbilderLoeschen(array $params): void
    {
        $user  = Auth::requireAdmin();
        $body  = $this->jsonBody();
        $pfade = $body['pfade'] ?? null;
        if (!is_array($pfade) || $pfade === []) {
            Logger::get()->warning('Vollbilder löschen ohne Auswahl abgelehnt', ['von' => $user['benutzername']]);
            Response::error('Keine Dateien ausgewählt.', 422);
        }
        session_write_close();
        set_time_limit(300);
        try {
            $daten = (new VollbildService())->loeschen($pfade, $user['benutzername']);
        } catch (\Throwable $e) {
            Logger::get()->error('Vollbilder löschen fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Löschen fehlgeschlagen.', 500);
        }
        Response::success($daten);
    }

    // POST /speicher/taeglich   Täglicher Lauf ohne Cron (stößt die Verwaltung bei Admins an; höchstens einmal je Tag wirksam)
    public function taeglich(array $params): void
    {
        $user = Auth::requireAdmin();
        session_write_close();
        set_time_limit(600);
        ignore_user_abort(true);   // läuft weiter, auch wenn der Browser die Seite verlässt
        try {
            $daten = (new SpeicherTaeglich())->ausfuehren($user['benutzername']);
        } catch (\Throwable $e) {
            Logger::get()->error('Täglicher Speicherlauf fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Täglicher Speicherlauf fehlgeschlagen.', 500);
        }
        Response::success($daten);
    }

    // GET /speicher/spiegel   Probelauf: doppelte Spiegelkopien der Dokumente (ändert nichts)
    public function spiegelPruefen(array $params): void
    {
        $user = Auth::requireAdmin();
        session_write_close();
        set_time_limit(300);
        try {
            $daten = (new SpiegelAufraeumen())->pruefen();
        } catch (\Throwable $e) {
            Logger::get()->error('Probelauf Spiegelkopien fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Probelauf fehlgeschlagen.', 500);
        }
        Logger::get()->info('Probelauf Spiegelkopien', ['loeschbar' => count($daten['loeschbar']), 'bytes' => $daten['loeschbar_bytes'], 'von' => $user['benutzername']]);
        Response::success($daten);
    }

    // POST /speicher/spiegel/loeschen  {dateien: [...]}   prüft erneut und löscht doppelte Kopien
    public function spiegelLoeschen(array $params): void
    {
        $user    = Auth::requireAdmin();
        $dateien = $this->jsonBody()['dateien'] ?? null;
        if (!is_array($dateien) || $dateien === []) {
            Logger::get()->warning('Spiegelkopien löschen ohne Auswahl abgelehnt', ['von' => $user['benutzername']]);
            Response::error('Keine Dateien ausgewählt.', 422);
        }
        session_write_close();
        set_time_limit(300);
        try {
            $daten = (new SpiegelAufraeumen())->ausfuehren($dateien, $user['benutzername']);
        } catch (\Throwable $e) {
            Logger::get()->error('Spiegelkopien löschen fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Löschen fehlgeschlagen.', 500);
        }
        Response::success($daten);
    }
}
