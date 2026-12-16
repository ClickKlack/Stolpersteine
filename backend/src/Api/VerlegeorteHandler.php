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
    /** Höchstzahl an Rasterspalten bzw. -zeilen (Steingruppen in einer Flucht brauchen Platz für Lücken) */
    private const RASTER_MAX = 30;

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

    // PUT /verlegeorte/{id}/raster
    // { grid_n?, grid_m?, steine: [{ id, pos_x, pos_y }] }   pos_x/pos_y = null → Stein ohne Rasterposition
    // Setzt die Rasterpositionen der Steine aus dem Raster-Editor (und ggf. die Rastergröße).
    // Nicht genannte Steine behalten ihre Position; am Ende darf keine Zelle doppelt belegt sein.
    public function raster(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $body = $this->jsonBody();

        $ort = $this->repo->findById($id);
        if ($ort === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }
        // Rastergröße: aus dem Request (wird mitgespeichert) oder die gespeicherte
        $n = (int) ($ort['grid_n'] ?? 0);
        $m = (int) ($ort['grid_m'] ?? 0);
        $neuesRaster = null;
        if (isset($body['grid_n']) || isset($body['grid_m'])) {
            $gn = $body['grid_n'] ?? null;
            $gm = $body['grid_m'] ?? null;
            if (!is_numeric($gn) || !is_numeric($gm) || (int) $gn < 1 || (int) $gm < 1 || (int) $gn > self::RASTER_MAX || (int) $gm > self::RASTER_MAX) {
                Response::error('Spalten und Zeilen müssen zwischen 1 und ' . self::RASTER_MAX . ' liegen.', 422);
            }
            if ((int) $gn !== $n || (int) $gm !== $m) {
                $neuesRaster = [(int) $gn, (int) $gm];
                [$n, $m] = $neuesRaster;
            }
        }
        if ($n < 1 || $m < 1) {
            Response::error('Der Verlegeort hat kein Raster – bitte Spalten und Zeilen angeben.', 422);
        }

        $steine = $body['steine'] ?? null;
        if (!is_array($steine)) {
            Response::error('steine fehlt.', 422);
        }

        $bestand = [];
        foreach ($this->steinRepo->findAll(['verlegeort_id' => $id]) as $s) {
            $bestand[(int) $s['id']] = $s;
        }

        // --- Prüfen, bevor irgendetwas geschrieben wird ---
        $neu = [];
        foreach ($steine as $i => $s) {
            $nr      = 'Stein ' . ($i + 1);
            $steinId = (int) ($s['id'] ?? 0);
            if (!isset($bestand[$steinId])) {
                Response::error("$nr: Stein $steinId liegt nicht an diesem Verlegeort.", 422);
            }
            if (array_key_exists($steinId, $neu)) {
                Response::error("$nr: Stein $steinId ist doppelt angegeben.", 422);
            }
            $x = $s['pos_x'] ?? null;
            $y = $s['pos_y'] ?? null;
            if ($x === null && $y === null) {
                $neu[$steinId] = null;
                continue;
            }
            if (!is_numeric($x) || !is_numeric($y)) {
                Response::error("$nr: pos_x und pos_y müssen beide gesetzt oder beide leer sein.", 422);
            }
            $x = (int) $x;
            $y = (int) $y;
            if ($x < 1 || $x > $n || $y < 1 || $y > $m) {
                Response::error("$nr: Position $x/$y liegt außerhalb des Rasters {$n}×{$m}.", 422);
            }
            $breite = self::rasterBreite($bestand[$steinId]);
            if ($x + $breite - 1 > $n) {
                Response::error("$nr: Die Schwelle ist $breite Zellen breit und ragt ab Spalte $x über das Raster {$n}×{$m} hinaus.", 422);
            }
            $neu[$steinId] = [$x, $y];
        }

        // Endzustand aller Steine des Orts auf doppelt belegte Zellen prüfen
        $belegt = [];
        foreach ($bestand as $steinId => $s) {
            $p = array_key_exists($steinId, $neu)
                ? $neu[$steinId]
                : ($s['pos_x'] !== null && $s['pos_y'] !== null ? [(int) $s['pos_x'], (int) $s['pos_y']] : null);
            if ($p === null) {
                continue;
            }
            // Eine Schwelle belegt die Zellen pos_x … pos_x + Breite − 1
            for ($i = 0; $i < self::rasterBreite($s); $i++) {
                $k = ($p[0] + $i) . '/' . $p[1];
                if (isset($belegt[$k])) {
                    Response::error("Zelle $k wäre doppelt belegt (Steine {$belegt[$k]} und $steinId).", 422);
                }
                $belegt[$k] = $steinId;
            }
        }

        // --- Schreiben (nur was sich geändert hat) ---
        $pdo       = Database::connection();
        $geaendert = [];
        try {
            $pdo->beginTransaction();
            if ($neuesRaster !== null) {
                $this->repo->setRastergroesse($id, $neuesRaster[0], $neuesRaster[1], $user['benutzername']);
                AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeorte', $id, $ort, $this->repo->findById($id));
            }
            foreach ($neu as $steinId => $p) {
                $s   = $bestand[$steinId];
                $alt = $s['pos_x'] !== null && $s['pos_y'] !== null ? [(int) $s['pos_x'], (int) $s['pos_y']] : null;
                if ($alt === $p) {
                    continue;
                }
                $vorher = $this->steinRepo->findById($steinId);
                $this->steinRepo->setRasterPosition($steinId, $p[0] ?? null, $p[1] ?? null, $user['benutzername']);
                AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $steinId, $vorher, $this->steinRepo->findById($steinId));
                $geaendert[$steinId] = ['alt' => $alt, 'neu' => $p];
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            Logger::get()->error('Raster konnte nicht gespeichert werden', ['verlegeort_id' => $id, 'fehler' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error('Raster konnte nicht gespeichert werden: ' . $e->getMessage(), 500);
        }

        Logger::get()->info('Raster gespeichert', [
            'verlegeort_id' => $id,
            'raster'        => $n . '×' . $m . ($neuesRaster !== null ? ' (neu)' : ''),
            'steine'        => count($neu),
            'geaendert'     => count($geaendert),
            'von'           => $user['benutzername'],
        ]);
        Logger::get()->debug('Raster-Änderungen', ['verlegeort_id' => $id, 'aenderungen' => $geaendert]);

        Response::success([
            'geaendert' => count($geaendert),
            'grid_n'    => $n,
            'grid_m'    => $m,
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

    /** Breite im Raster: Stein 1, Schwelle raster_breite (leer = Standard) */
    private static function rasterBreite(array $stein): int
    {
        if (($stein['typ'] ?? 'stein') !== 'schwelle') {
            return 1;
        }
        $b = (int) ($stein['raster_breite'] ?? 0);
        return $b >= 1 ? $b : StolpersteinRepository::SCHWELLE_BREITE_STANDARD;
    }
}
