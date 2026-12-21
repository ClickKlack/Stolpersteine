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
     * GET /api/export/osm/diff         → Abgleich mit dem gespeicherten OSM-Stand
     * GET /api/export/osm/diff?neu=1   → Stand vorher neu von Overpass laden (stadtweit)
     */
    public function osmDiff(array $params): void
    {
        Auth::requireAdmin();
        // Das Neuladen wartet bis zu einer Minute auf Overpass: Sitzung vorher freigeben,
        // sonst hängen alle anderen Anfragen derselben Sitzung so lange mit
        session_write_close();

        $neu = $this->queryParam('neu') === '1';
        if ($neu) {
            set_time_limit(600);
        }

        try {
            $result = $this->service->osmDiff($neu);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 404);
        } catch (\RuntimeException $e) {
            // Unterscheide Overpass-Fehler von Template-Fehler
            $msg = $e->getMessage();
            Logger::get()->error('OSM-Abgleich fehlgeschlagen', ['fehler' => $msg, 'neu' => $neu]);
            if (str_contains($msg, 'Overpass') || str_contains($msg, 'cURL')) {
                Response::error($msg, 502);
            }
            Response::error($msg, 409);
        }

        Response::success($result);
    }

    /**
     * GET /api/export/osm/datei[?fremde_tags=behalten|entfernen]
     * Download der Gesamtdatei (alle freigegebenen Steine) als JOSM-kompatible .osm.
     */
    public function osmDatei(array $params): void
    {
        Auth::requireAdmin();
        $fremde = $this->fremdeTags($this->queryParam('fremde_tags'));
        $this->osmDateiSenden(null, $fremde, 'stolpersteine-gesamt.osm');
    }

    /**
     * POST /api/export/osm/datei
     * Body: {"stein_ids": [12, 13], "fremde_tags": "behalten"|"entfernen"}
     * Download einer .osm mit den ausgewählten Steinen.
     */
    public function osmDateiAuswahl(array $params): void
    {
        Auth::requireAdmin();
        $body = $this->jsonBody();
        $ids  = $body['stein_ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > 2000) {
            Response::error('stein_ids (Liste mit 1 bis 2000 Stein-IDs) ist erforderlich.', 422);
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                Response::error('stein_ids darf nur positive Zahlen enthalten.', 422);
            }
        }
        $fremde = $this->fremdeTags($body['fremde_tags'] ?? null);
        $this->osmDateiSenden(array_values(array_unique($ids)), $fremde, 'stolpersteine-auswahl.osm');
    }

    /** „behalten“ (Standard) oder „entfernen“; alles andere → 422 */
    private function fremdeTags(mixed $wert): bool
    {
        if ($wert === null || $wert === '' || $wert === 'behalten') {
            return true;
        }
        if ($wert === 'entfernen') {
            return false;
        }
        Response::error('fremde_tags muss „behalten“ oder „entfernen“ sein.', 422);
    }

    /** Erzeugt die .osm und sendet sie als Download; Zähler in X-Osm-*-Headern */
    private function osmDateiSenden(?array $steinIds, bool $fremdeBehalten, string $dateiname): void
    {
        try {
            $r = $this->service->osmDatei($steinIds, $fremdeBehalten);
        } catch (\RuntimeException $e) {
            Logger::get()->error('OSM-Datei fehlgeschlagen', ['fehler' => $e->getMessage()]);
            $status = str_contains($e->getMessage(), 'OSM-API') || str_contains($e->getMessage(), 'cURL') ? 502 : 409;
            Response::error($e->getMessage(), $status);
        }

        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $dateiname . '"');
        header('X-Osm-Neu: ' . $r['zaehler']['neu']);
        header('X-Osm-Geaendert: ' . $r['zaehler']['geaendert']);
        header('X-Osm-Unveraendert: ' . $r['zaehler']['unveraendert']);
        header('X-Osm-Ohne-Koordinaten: ' . $r['zaehler']['ohne_koordinaten']);
        header('X-Osm-Ausgebaut: ' . $r['zaehler']['ausgebaut']);
        header('X-Osm-Veraltet: ' . $r['veraltet']);
        header('Access-Control-Expose-Headers: X-Osm-Neu, X-Osm-Geaendert, X-Osm-Unveraendert, X-Osm-Ohne-Koordinaten, X-Osm-Ausgebaut, X-Osm-Veraltet');
        echo $r['xml'];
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
