<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\PersonRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\WikidataAkzeptiertRepository;
use Stolpersteine\Service\SuchindexService;
use Stolpersteine\Service\WikidataAbgleichService;

/**
 * Wikidata-Abgleich (Export → Wikidata). Nur für Admins.
 *
 * Nach Wikidata wird nichts geschrieben – dafür erzeugt der Abgleich QuickStatements.
 * Übernahmen in die DB: QID des Steins, OSM-Knoten, Verlegedatum, Personen-QID.
 * Bilder übernimmt die Oberfläche über den Commons-Abgleich (mit Lizenzangaben).
 */
class WikidataHandler extends BaseHandler
{
    /** Übernahme-Ziel → [Tabelle, Spalte] */
    private const ZIELE = [
        'STEIN.WIKIDATA_ID'  => ['stolpersteine', 'wikidata_id_stein'],
        'STEIN.OSM_ID'       => ['stolpersteine', 'osm_id'],
        'STEIN.VERLEGEDATUM' => ['stolpersteine', 'verlegedatum'],
        'PERSON.WIKIDATA_ID' => ['personen', 'wikidata_id_person'],
    ];

    /** GET /wikidata/abgleich?neu=1 – neu=1 lädt den Stand frisch von Wikidata (dauert etwa eine Minute) */
    public function abgleich(array $params): void
    {
        $user = Auth::requireAdmin();
        $neu  = $this->queryParam('neu') === '1';
        if ($neu) {
            @set_time_limit(600);
        }
        try {
            $daten = (new WikidataAbgleichService())->abgleich($neu);
        } catch (\Throwable $e) {
            Logger::get()->error('Wikidata-Abgleich fehlgeschlagen', ['fehler' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error('Wikidata-Abgleich fehlgeschlagen: ' . $e->getMessage(), 502);
        }
        Logger::get()->debug('Wikidata-Abgleich abgerufen', ['neu' => $neu, 'von' => $user['benutzername']]);
        // Die Antwort ist groß (ca. 2 MB) – komprimiert, wenn der Browser es kann
        if (!headers_sent() && str_contains((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')
            && !ini_get('zlib.output_compression')) {
            ob_start('ob_gzhandler');
        }
        Response::success($daten);
    }

    /**
     * POST /wikidata/uebernehmen
     * Body: {"eintraege": [{"stein_id": 12, "ziel": "STEIN.OSM_ID", "wert": "123", "alt": null}, …]}
     * „alt“ ist der Wert, den die Oberfläche in der DB gesehen hat – hat er sich inzwischen geändert,
     * wird der Eintrag abgelehnt.
     */
    public function uebernehmen(array $params): void
    {
        $user = Auth::requireAdmin();
        $eintraege = $this->jsonBody()['eintraege'] ?? null;
        if (!is_array($eintraege) || $eintraege === [] || count($eintraege) > 500) {
            Response::error('eintraege (1–500 Einträge aus stein_id, ziel, wert) ist erforderlich.', 422);
        }

        $steine    = new StolpersteinRepository();
        $personen  = new PersonRepository();
        $suchindex = new SuchindexService();
        $benutzer  = $user['benutzername'];
        $ergebnis  = [];

        foreach ($eintraege as $e) {
            $steinId = $e['stein_id'] ?? null;
            $ziel    = (string) ($e['ziel'] ?? '');
            $zeile   = ['stein_id' => $steinId, 'ziel' => $ziel, 'ok' => false];
            try {
                if (!is_int($steinId) || $steinId <= 0 || !isset(self::ZIELE[$ziel])) {
                    throw new \InvalidArgumentException('stein_id oder ziel ungültig');
                }
                $wert  = self::wertPruefen($ziel, $e['wert'] ?? null);
                $stein = $steine->findById($steinId);
                if ($stein === null) {
                    throw new \InvalidArgumentException('Stein nicht gefunden');
                }
                [$tabelle, $spalte] = self::ZIELE[$ziel];

                if ($tabelle === 'personen') {
                    $personId = (int) ($stein['person_id'] ?? 0);
                    $person   = $personId > 0 ? $personen->findById($personId) : null;
                    if ($person === null) {
                        throw new \InvalidArgumentException('Stein ohne Person');
                    }
                    self::altPruefen($person[$spalte] ?? null, $e['alt'] ?? null);
                    $personen->setWikidataId($personId, (string) $wert, $benutzer);
                    AuditRepository::log($benutzer, 'UPDATE', 'personen', $personId, $person, $personen->findById($personId));
                    $suchindex->updateForPerson($personId);
                } else {
                    self::altPruefen($stein[$spalte] ?? null, $e['alt'] ?? null);
                    if ($ziel === 'STEIN.WIKIDATA_ID') {
                        $andere = $steine->findIdsByWikidataId((string) $wert, $steinId);
                        if ($andere !== []) {
                            throw new \InvalidArgumentException($wert . ' ist schon bei Stein ' . implode(', ', $andere) . ' eingetragen');
                        }
                    }
                    $steine->setWikidataFeld($steinId, $spalte, $wert, $benutzer);
                    AuditRepository::log($benutzer, 'UPDATE', 'stolpersteine', $steinId, $stein, $steine->findById($steinId));
                    $suchindex->update($steinId);
                }
                $zeile['ok']   = true;
                $zeile['wert'] = $wert;
            } catch (\InvalidArgumentException $ex) {
                $zeile['fehler'] = $ex->getMessage();
                Logger::get()->warning('Wikidata-Übernahme abgelehnt', ['stein_id' => $steinId, 'ziel' => $ziel, 'grund' => $ex->getMessage(), 'von' => $benutzer]);
            } catch (\Throwable $ex) {
                Logger::get()->error('Wikidata-Übernahme fehlgeschlagen', ['stein_id' => $steinId, 'ziel' => $ziel, 'fehler' => $ex->getMessage(), 'von' => $benutzer]);
                Response::error('Übernahme fehlgeschlagen: ' . $ex->getMessage(), 500);
            }
            $ergebnis[] = $zeile;
        }

        $ok = count(array_filter($ergebnis, fn($r) => $r['ok']));
        Logger::get()->info('Wikidata-Werte übernommen', [
            'anzahl' => $ok, 'abgelehnt' => count($ergebnis) - $ok,
            'ziele'  => array_count_values(array_column($ergebnis, 'ziel')), 'von' => $benutzer,
        ]);
        Response::success(['uebernommen' => $ok, 'ergebnis' => $ergebnis]);
    }

    /** GET /wikidata/akzeptiert */
    public function akzeptiertListe(array $params): void
    {
        $user = Auth::requireAdmin();
        $liste = (new WikidataAkzeptiertRepository())->alle();
        Logger::get()->debug('Wikidata: akzeptierte Unterschiede gelesen', ['anzahl' => count($liste), 'von' => $user['benutzername']]);
        Response::success($liste);
    }

    /**
     * POST /wikidata/akzeptieren
     * Body: {"stein_id": 12|null, "qid": "Q1", "feld": "P625"|"_kandidat"|"_objekt", "soll": "…", "ist": ["…"], "begruendung": "…"}
     */
    public function akzeptieren(array $params): void
    {
        $user = Auth::requireAdmin();
        $b    = $this->jsonBody();

        $steinId = $b['stein_id'] ?? null;
        $qid     = WikidataAbgleichService::qid((string) ($b['qid'] ?? ''));
        $feld    = trim((string) ($b['feld'] ?? ''));
        $begr    = trim((string) ($b['begruendung'] ?? ''));
        if ($steinId !== null && (!is_int($steinId) || $steinId <= 0)) {
            Response::error('stein_id ungültig.', 422);
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,100}$/', $feld)) {
            Response::error('feld ungültig.', 422);
        }
        if ($steinId === null && $feld !== '_objekt') {
            Response::error('Ohne Stein lässt sich nur ein Objekt („_objekt“) akzeptieren.', 422);
        }
        if ($qid === '' && $feld !== '_anlage') {
            Response::error('qid ungültig.', 422);
        }
        if ($steinId !== null && (new StolpersteinRepository())->findById($steinId) === null) {
            Response::error('Stein nicht gefunden.', 404);
        }
        if (mb_strlen($begr) > 500) {
            Response::error('Begründung zu lang (max. 500 Zeichen).', 422);
        }

        $ist = is_array($b['ist'] ?? null) ? array_map('strval', $b['ist']) : [];
        try {
            $repo = new WikidataAkzeptiertRepository();
            ['neu' => $neu, 'alt' => $alt] = $repo->speichern(
                $steinId, $qid, $feld,
                isset($b['soll']) ? (string) $b['soll'] : null,
                $ist !== [] ? WikidataAbgleichService::istRepr($ist) : null,
                $begr !== '' ? $begr : null,
                $user['benutzername']
            );
            if ($alt !== null) {
                AuditRepository::log($user['benutzername'], 'DELETE', 'wikidata_akzeptiert', (int) $alt['id'], $alt, null);
            }
            AuditRepository::log($user['benutzername'], 'INSERT', 'wikidata_akzeptiert', (int) $neu['id'], null, $neu);
        } catch (\Throwable $e) {
            Logger::get()->error('Wikidata: Akzeptieren fehlgeschlagen', ['fehler' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error('Speichern fehlgeschlagen: ' . $e->getMessage(), 500);
        }
        Logger::get()->info('Wikidata: Unterschied akzeptiert', [
            'stein_id' => $steinId, 'qid' => $qid, 'feld' => $feld, 'von' => $user['benutzername'],
        ]);
        Response::created($neu);
    }

    /** DELETE /wikidata/akzeptiert/{id} */
    public function akzeptanzAufheben(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');
        $repo = new WikidataAkzeptiertRepository();
        $alt  = $repo->findById($id);
        if ($alt === null) {
            Response::error('Eintrag nicht gefunden.', 404);
        }
        try {
            $repo->loeschen($id);
            AuditRepository::log($user['benutzername'], 'DELETE', 'wikidata_akzeptiert', $id, $alt, null);
        } catch (\Throwable $e) {
            Logger::get()->error('Wikidata: Akzeptanz aufheben fehlgeschlagen', ['id' => $id, 'fehler' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error('Löschen fehlgeschlagen: ' . $e->getMessage(), 500);
        }
        Logger::get()->warning('Wikidata: Akzeptanz aufgehoben', ['id' => $id, 'feld' => $alt['feld'], 'qid' => $alt['qid'], 'von' => $user['benutzername']]);
        Response::noContent();
    }

    /** Wert je Ziel prüfen und normalisieren */
    private static function wertPruefen(string $ziel, mixed $wert): string|int
    {
        $w = trim((string) $wert);
        switch ($ziel) {
            case 'STEIN.WIKIDATA_ID':
            case 'PERSON.WIKIDATA_ID':
                $q = WikidataAbgleichService::qid($w);
                if ($q === '') {
                    throw new \InvalidArgumentException('Keine gültige QID: ' . $w);
                }
                return $q;
            case 'STEIN.OSM_ID':
                if (!preg_match('/^[1-9]\d{0,18}$/', $w)) {
                    throw new \InvalidArgumentException('Keine gültige OSM-Knoten-ID: ' . $w);
                }
                return (int) $w;
            case 'STEIN.VERLEGEDATUM':
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $w);
                if ($d === false || $d->format('Y-m-d') !== $w) {
                    throw new \InvalidArgumentException('Kein gültiges Datum (JJJJ-MM-TT): ' . $w);
                }
                return $w;
        }
        throw new \InvalidArgumentException('Ziel unbekannt');
    }

    /** Hat sich der DB-Wert seit dem Abgleich geändert? */
    private static function altPruefen(mixed $istInDb, mixed $alt): void
    {
        $norm = fn($v) => $v === null ? '' : trim((string) $v);
        if ($norm($istInDb) !== $norm($alt)) {
            throw new \InvalidArgumentException('Wert in der DB hat sich inzwischen geändert („' . $norm($istInDb) . '“) – bitte neu abgleichen');
        }
    }
}
