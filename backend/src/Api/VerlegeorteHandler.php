<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Service\DateiService;
use Stolpersteine\Service\SuchindexService;

class VerlegeorteHandler extends BaseHandler
{
    private VerlegeortRepository $repo;
    private StolpersteinRepository $steinRepo;
    private SuchindexService $suchindex;

    public function __construct()
    {
        $this->repo      = new VerlegeortRepository();
        $this->steinRepo = new StolpersteinRepository();
        $this->suchindex = new SuchindexService();
    }

    // GET /verlegeorte?q=&stadtteil=&strasse=&plz=&status=
    // q = kombinierte Adresssuche "Straße Hausnummer" (z. B. "Jakobstraße 7b")
    public function index(array $params): void
    {
        Auth::required();

        $filter = array_filter([
            'q'         => $this->queryParam('q'),
            'stadtteil' => $this->queryParam('stadtteil'),
            'strasse'   => $this->queryParam('strasse'),
            'plz'       => $this->queryParam('plz'),
            'status'    => $this->queryParam('status'),
        ]);

        $orte = $this->repo->findAll($filter);
        Logger::get()->debug('Verlegeorte-Liste abgerufen', ['filter' => $filter, 'anzahl' => count($orte)]);
        Response::success($orte);
    }

    // GET /verlegeorte/{id}
    public function show(array $params): void
    {
        Auth::required();

        $id  = $this->intParam($params, 'id');
        $ort = $this->repo->findById($id);

        if ($ort === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }

        Response::success($ort);
    }

    // POST /verlegeorte
    public function create(array $params): void
    {
        $user = Auth::required();
        $body = $this->jsonBody();

        $id  = $this->repo->create($body, $user['benutzername']);
        $ort = $this->repo->findById($id);

        AuditRepository::log($user['benutzername'], 'INSERT', 'verlegeorte', $id, null, $ort);
        Logger::get()->info('Verlegeort erstellt', ['id' => $id, 'adresse' => ($ort['strasse_aktuell'] ?? '') . ' ' . ($ort['hausnummer_aktuell'] ?? ''), 'von' => $user['benutzername']]);

        Response::created($ort);
    }

    // PUT /verlegeorte/{id}
    public function update(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $body = $this->jsonBody();

        $alt = $this->repo->findById($id);
        if ($alt === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }

        $this->repo->update($id, $body, $user['benutzername']);
        $neu = $this->repo->findById($id);

        // Wenn Verlegeort auf "validierung" gesetzt wird → alle zugehörigen Stolpersteine ebenfalls
        if (($neu['status'] ?? '') === 'validierung') {
            $this->steinRepo->setStatusForVerlegeort($id, 'validierung');
        }

        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeorte', $id, $alt, $neu);
        $this->suchindex->updateForLayingLocation($id);
        Logger::get()->info('Verlegeort aktualisiert', ['id' => $id, 'adresse' => ($neu['strasse_aktuell'] ?? '') . ' ' . ($neu['hausnummer_aktuell'] ?? ''), 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // PUT /verlegeorte/{id}/lageplan
    // { drehung: float|null, steine: [{ id, lat, lon }] }
    // Setzt die Koordinaten der Steine (lat_override/lon_override) aus dem Lageplan-Editor
    // und die Ausrichtung des Rasters. Alle Steine müssen zu diesem Verlegeort gehören.
    public function lageplan(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $body = $this->jsonBody();

        $ort = $this->repo->findById($id);
        if ($ort === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }

        $steine = $body['steine'] ?? null;
        if (!is_array($steine)) {
            Response::error('steine fehlt.', 422);
        }

        $drehung = $body['drehung'] ?? null;
        if ($drehung !== null) {
            if (!is_numeric($drehung)) {
                Response::error('drehung muss eine Zahl sein.', 422);
            }
            $drehung = round(fmod(fmod((float) $drehung, 360.0) + 360.0, 360.0), 2);
            if ($drehung >= 360.0) {
                $drehung = 0.0;
            }
        }

        $bestand = [];
        foreach ($this->steinRepo->findAll(['verlegeort_id' => $id]) as $s) {
            $bestand[(int) $s['id']] = $s;
        }

        // --- Prüfen, bevor irgendetwas geschrieben wird ---
        $plan = [];
        foreach ($steine as $i => $s) {
            $nr      = 'Stein ' . ($i + 1);
            $steinId = (int) ($s['id'] ?? 0);
            if (!isset($bestand[$steinId])) {
                Response::error("$nr: Stein $steinId liegt nicht an diesem Verlegeort.", 422);
            }
            if (isset($plan[$steinId])) {
                Response::error("$nr: Stein $steinId ist doppelt angegeben.", 422);
            }
            $lat = $s['lat'] ?? null;
            $lon = $s['lon'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180) {
                Response::error("$nr: ungültige Koordinaten.", 422);
            }
            $lat = round((float) $lat, 8);
            $lon = round((float) $lon, 8);
            // Plausibilität: Der Lageplan arbeitet im Zentimeterbereich um den Verlegeort
            if ($ort['lat'] !== null && $ort['lon'] !== null) {
                $abstand = $this->abstandMeter((float) $ort['lat'], (float) $ort['lon'], $lat, $lon);
                if ($abstand > 100) {
                    Response::error(sprintf('%s: liegt %.0f m vom Verlegeort entfernt – das ist für einen Lageplan unplausibel.', $nr, $abstand), 422);
                }
            }
            $plan[$steinId] = ['lat' => $lat, 'lon' => $lon];
        }

        // --- Schreiben (nur was sich geändert hat) ---
        $pdo       = Database::connection();
        $geaendert = [];
        try {
            $pdo->beginTransaction();
            foreach ($plan as $steinId => $k) {
                $altLat = $bestand[$steinId]['lat_override'];
                $altLon = $bestand[$steinId]['lon_override'];
                if ($altLat !== null && $altLon !== null
                    && round((float) $altLat, 8) === $k['lat'] && round((float) $altLon, 8) === $k['lon']) {
                    continue;
                }
                $alt = $this->steinRepo->findById($steinId);
                $this->steinRepo->setKoordinaten($steinId, $k['lat'], $k['lon'], $user['benutzername']);
                AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $steinId, $alt, $this->steinRepo->findById($steinId));
                $geaendert[] = $steinId;
            }

            $altDrehung = $ort['lageplan_drehung'] !== null ? (float) $ort['lageplan_drehung'] : null;
            if ($altDrehung !== $drehung) {
                $this->repo->setLageplanDrehung($id, $drehung, $user['benutzername']);
                AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeorte', $id, $ort, $this->repo->findById($id));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            Logger::get()->error('Lageplan konnte nicht gespeichert werden', ['verlegeort_id' => $id, 'fehler' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error('Lageplan konnte nicht gespeichert werden: ' . $e->getMessage(), 500);
        }

        Logger::get()->info('Lageplan gespeichert', [
            'verlegeort_id' => $id,
            'drehung'       => $drehung,
            'steine'        => count($plan),
            'geaendert'     => $geaendert,
            'von'           => $user['benutzername'],
        ]);
        Logger::get()->debug('Lageplan-Koordinaten', ['verlegeort_id' => $id, 'plan' => $plan]);

        Response::success([
            'geaendert' => count($geaendert),
            'drehung'   => $drehung,
            'steine'    => $this->steinRepo->findAll(['verlegeort_id' => $id]),
        ]);
    }

    /** Abstand zweier WGS84-Punkte in Metern (Haversine). */
    private function abstandMeter(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r    = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    // DELETE /verlegeorte/{id}
    public function delete(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');

        $alt = $this->repo->findById($id);
        if ($alt === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }

        // Lokale Dateien der Verlegeort-Fotos merken – die DB-Zeilen fallen per CASCADE weg
        $fotoPfade = (new VerlegeortFotoRepository())->allePfadeFuerVerlegeort($id);

        try {
            $this->repo->delete($id);
        } catch (\RuntimeException $e) {
            Logger::get()->warning('Verlegeort konnte nicht gelöscht werden', ['id' => $id, 'grund' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error($e->getMessage(), 409);
        }

        $dateiService = new DateiService();
        foreach ($fotoPfade as $pfad) {
            $dateiService->delete($pfad);
        }
        if ($fotoPfade !== []) {
            Logger::get()->info('Fotodateien des Verlegeorts entfernt', ['id' => $id, 'anzahl' => count($fotoPfade)]);
        }

        AuditRepository::log($user['benutzername'], 'DELETE', 'verlegeorte', $id, $alt, null);
        Logger::get()->warning('Verlegeort gelöscht', ['id' => $id, 'adresse' => ($alt['strasse_aktuell'] ?? '') . ' ' . ($alt['hausnummer_aktuell'] ?? ''), 'von' => $user['benutzername']]);

        Response::noContent();
    }
}
