<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Service\SpeicherService;

/**
 * Seite „Speicher“ (nur Admin): Übersicht über den belegten Speicher und dessen Verlauf.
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
        } catch (\Throwable $e) {
            Logger::get()->error('Speicherübersicht fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Speicherübersicht konnte nicht berechnet werden.', 500);
        }
        Logger::get()->debug('Speicherübersicht abgerufen', ['neu' => $neu, 'von' => $user['benutzername']]);
        Response::success($daten);
    }
}
