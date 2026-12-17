<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Service\AuditService;

/**
 * Änderungsprotokoll: Audit-Log lesen. Ausschließlich für Admins – Editoren erhalten 403.
 */
class AuditHandler extends BaseHandler
{
    /**
     * GET /audit?von=&bis=&benutzer=a,b&typ=stein,person&aktion=UPDATE&technisch=1&id=&q=&seite=&pro_seite=
     * von/bis: Zeitpunkt in UTC (YYYY-MM-DD[ HH:MM:SS]), bis exklusiv.
     */
    public function index(array $params): void
    {
        $user = Auth::requireAdmin();

        $liste = fn(string $k): array => array_values(array_filter(array_map('trim', explode(',', (string) $this->queryParam($k, ''))), 'strlen'));
        $zeit  = function (string $k): ?string {
            $v = trim((string) $this->queryParam($k, ''));
            if ($v === '') {
                return null;
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v)) {
                Response::error("$k: Datum im Format JJJJ-MM-TT [hh:mm:ss] erwartet.", 422);
            }
            return $v;
        };

        $typen = $liste('typ');
        $unbekannt = array_diff($typen, array_keys(AuditService::TYPEN));
        if ($unbekannt) {
            Response::error('Unbekannter Typ: ' . implode(', ', $unbekannt), 422);
        }

        $filter = [
            'von'          => $zeit('von'),
            'bis'          => $zeit('bis'),
            'benutzer'     => $liste('benutzer'),
            'typ'          => $typen,
            'aktion'       => array_map('strtoupper', $liste('aktion')),
            'technisch'    => $this->queryParam('technisch') === '1',
            'datensatz_id' => $this->queryParam('id') !== null && $this->queryParam('id') !== '' ? (int) $this->queryParam('id') : null,
            'q'            => $this->queryParam('q'),
            'seite'        => (int) $this->queryParam('seite', 1),
            'pro_seite'    => (int) $this->queryParam('pro_seite', 50),
        ];

        try {
            $ergebnis = (new AuditService())->suchen($filter);
        } catch (\Throwable $e) {
            Logger::get()->error('Änderungsprotokoll fehlgeschlagen', ['fehler' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error('Änderungsprotokoll konnte nicht geladen werden.', 500);
        }
        Logger::get()->debug('Änderungsprotokoll abgerufen', ['filter' => $filter, 'treffer' => $ergebnis['gesamt'], 'von' => $user['benutzername']]);
        Response::success($ergebnis);
    }

    // GET /audit/optionen – Auswahllisten für die Filter (Benutzer, Typen)
    public function optionen(array $params): void
    {
        $user = Auth::requireAdmin();
        Logger::get()->debug('Änderungsprotokoll: Optionen abgerufen', ['von' => $user['benutzername']]);
        Response::success((new AuditService())->optionen());
    }
}
