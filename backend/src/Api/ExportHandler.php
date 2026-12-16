<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Service\ExportService;
use Stolpersteine\Service\SuchindexService;

class ExportHandler extends BaseHandler
{
    private ExportService $service;

    public function __construct()
    {
        $this->service = new ExportService();
    }

    /**
     * GET /api/export/wikipedia?stadtteil_id=
     * GET /api/export/wikipedia?stadtteil_id=&raw=1  → Wikitext als text/plain
     * GET /api/export/wikipedia?uebersicht=1          → Übersichtsseite der Stadt
     *
     * Weitere Formate (osm, csv, …) noch nicht implementiert.
     */
    public function export(array $params): void
    {
        Auth::requireAdmin();

        $format = $params['format'] ?? '';

        if ($format !== 'wikipedia') {
            Response::error("Export-Format '$format' wird noch nicht unterstützt.", 501);
        }

        $uebersicht  = $this->queryParam('uebersicht') === '1';
        $stadtteilId = $this->queryParam('stadtteil_id');
        if (!$uebersicht && ($stadtteilId === null || !ctype_digit((string) $stadtteilId))) {
            Response::error('stadtteil_id oder uebersicht=1 ist erforderlich.', 422);
        }

        try {
            $result = $uebersicht
                ? $this->service->wikipediaUebersicht()
                : $this->service->wikipedia((int) $stadtteilId);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 404);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }

        unset($result['register_links']);

        // Mit ?raw=1 wird reiner Wikitext als text/plain ausgegeben
        if ($this->queryParam('raw') === '1') {
            header('Content-Type: text/plain; charset=utf-8');
            echo $result['wikitext'];
            exit;
        }

        Response::success($result);
    }

    /**
     * GET /api/export/wikipedia/diff?stadtteil_id=
     * GET /api/export/wikipedia/diff?uebersicht=1
     * Gibt lokal generierten und live Wikipedia-Wikitext zurück.
     */
    public function diff(array $params): void
    {
        Auth::requireAdmin();

        $uebersicht  = $this->queryParam('uebersicht') === '1';
        $stadtteilId = $this->queryParam('stadtteil_id');
        if (!$uebersicht && ($stadtteilId === null || !ctype_digit((string) $stadtteilId))) {
            Response::error('stadtteil_id oder uebersicht=1 ist erforderlich.', 422);
        }

        try {
            $result = $uebersicht
                ? $this->service->wikipediaUebersichtDiff()
                : $this->service->wikipediaDiff((int) $stadtteilId);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 404);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }

        Response::success($result);
    }

    /**
     * GET /api/export/osm/diff
     * GET /api/export/osm/diff?stadtteil_id=N
     * Stadtweiter Overpass-Abruf + feldweiser Vergleich mit lokalen Daten.
     */
    public function osmDiff(array $params): void
    {
        Auth::requireAdmin();
        // Der Abgleich wartet bis zu einer Minute auf Overpass: Sitzung vorher freigeben,
        // sonst hängen alle anderen Anfragen derselben Sitzung so lange mit
        session_write_close();

        $stadtteilIdRaw = $this->queryParam('stadtteil_id');
        $stadtteilId    = null;
        if ($stadtteilIdRaw !== null) {
            if (!ctype_digit((string) $stadtteilIdRaw)) {
                Response::error('stadtteil_id muss eine Zahl sein.', 422);
            }
            $stadtteilId = (int) $stadtteilIdRaw;
        }

        try {
            $result = $this->service->osmDiff($stadtteilId);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 404);
        } catch (\RuntimeException $e) {
            // Unterscheide Overpass-Fehler von Template-Fehler
            $msg = $e->getMessage();
            if (str_contains($msg, 'Overpass') || str_contains($msg, 'cURL')) {
                Response::error($msg, 502);
            }
            Response::error($msg, 409);
        }

        Response::success($result);
    }

    /**
     * GET /api/export/osm/datei
     * GET /api/export/osm/datei?stadtteil_id=N
     * Download einer JOSM-kompatiblen .osm XML-Datei.
     */
    public function osmDatei(array $params): void
    {
        Auth::requireAdmin();

        $stadtteilIdRaw = $this->queryParam('stadtteil_id');
        $stadtteilId    = null;
        $dateiSuffix    = 'gesamt';

        if ($stadtteilIdRaw !== null) {
            if (!ctype_digit((string) $stadtteilIdRaw)) {
                Response::error('stadtteil_id muss eine Zahl sein.', 422);
            }
            $stadtteilId = (int) $stadtteilIdRaw;
            $dateiSuffix = 'stadtteil-' . $stadtteilId;
        }

        try {
            $xml = $this->service->osmDatei($stadtteilId);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }

        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="stolpersteine-' . $dateiSuffix . '.osm"');
        echo $xml;
        exit;
    }

    /**
     * POST /api/export/osm/ids
     * Body: {"zuordnungen": [{"lokal_id": 12, "osm_id": 2118454901}, …]}
     * Setzt nur die OSM-IDs (Übernahme aus dem OSM-Abgleich), andere Felder bleiben unberührt.
     */
    public function osmIdsUebernehmen(array $params): void
    {
        $user = Auth::requireAdmin();
        $body = $this->jsonBody();
        $zuordnungen = $body['zuordnungen'] ?? null;
        if (!is_array($zuordnungen) || $zuordnungen === []) {
            Response::error('zuordnungen (Liste aus lokal_id und osm_id) ist erforderlich.', 422);
        }

        $paare  = [];
        $osmIds = [];
        foreach ($zuordnungen as $z) {
            $lokalId = $z['lokal_id'] ?? null;
            $osmId   = $z['osm_id'] ?? null;
            if (!is_int($lokalId) || !is_int($osmId) || $lokalId <= 0 || $osmId <= 0) {
                Response::error('lokal_id und osm_id müssen positive Zahlen sein.', 422);
            }
            if (isset($paare[$lokalId]) || isset($osmIds[$osmId])) {
                Response::error("Doppelte Zuordnung (Stein $lokalId / OSM $osmId).", 422);
            }
            $paare[$lokalId] = $osmId;
            $osmIds[$osmId]  = true;
        }

        $repo      = new StolpersteinRepository();
        $suchindex = new SuchindexService();
        $benutzer  = $user['benutzername'];
        $ergebnis  = [];

        try {
            foreach ($paare as $lokalId => $osmId) {
                $alt = $repo->findById($lokalId);
                if ($alt === null) {
                    $ergebnis[] = ['lokal_id' => $lokalId, 'osm_id' => $osmId, 'ok' => false, 'fehler' => 'Stein nicht gefunden'];
                    continue;
                }
                $repo->setOsmId($lokalId, $osmId, $benutzer);
                $neu = $repo->findById($lokalId);
                AuditRepository::log($benutzer, 'UPDATE', 'stolpersteine', $lokalId, $alt, $neu);
                $suchindex->update($lokalId);
                $ergebnis[] = ['lokal_id' => $lokalId, 'osm_id' => $osmId, 'ok' => true];
            }
        } catch (\Throwable $e) {
            Logger::get()->error('OSM-IDs übernehmen fehlgeschlagen', ['fehler' => $e->getMessage(), 'von' => $benutzer]);
            Response::error('OSM-IDs konnten nicht übernommen werden: ' . $e->getMessage(), 500);
        }

        $ok = count(array_filter($ergebnis, fn($r) => $r['ok']));
        Logger::get()->info('OSM-IDs übernommen', [
            'anzahl'  => $ok,
            'fehler'  => count($ergebnis) - $ok,
            'steine'  => array_keys($paare),
            'von'     => $benutzer,
        ]);

        Response::success(['uebernommen' => $ok, 'ergebnis' => $ergebnis]);
    }
}
