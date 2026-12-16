<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Config\Database;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\PersonRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Repository\ZuschnittRepository;
use Stolpersteine\Service\DateiService;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;
use Stolpersteine\Service\InstanzService;
use Stolpersteine\Service\SuchindexService;
use Stolpersteine\Service\ZuordnungService;

/**
 * Stein-Extraktion aus einem Verlegeort-Foto: Zuschnitte speichern und als ZIP
 * (mit Manifest) für den Inschrift-Skill bereitstellen.
 */
class ZuschnittHandler extends BaseHandler
{
    private const MAX_ZUSCHNITTE = 80;

    private VerlegeortFotoRepository $fotoRepo;
    private VerlegeortRepository $ortRepo;
    private ZuschnittRepository $repo;
    private DateiService $dateiService;
    private FotoService $fotoService;

    public function __construct()
    {
        $this->fotoRepo     = new VerlegeortFotoRepository();
        $this->ortRepo      = new VerlegeortRepository();
        $this->repo         = new ZuschnittRepository();
        $this->dateiService = new DateiService();
        $this->fotoService  = new FotoService();
    }

    // GET /verlegeort-fotos/{id}/erfassung
    // Alles, was der Zuschnitt-Editor braucht: Foto, Verlegeort, Zuschnitte, Bestandssteine
    public function erfassung(array $params): void
    {
        Auth::required();
        $foto = $this->fotoOder404($this->intParam($params, 'id'));
        $ort  = $this->ortRepo->findById((int) $foto['verlegeort_id']);

        $daten = [
            'foto'       => $foto + ['datei_vorhanden' => $this->dateiVorhanden($foto)],
            'verlegeort' => $ort,
            'zuschnitte' => $this->repo->findByFoto((int) $foto['id']),
            'bestand'    => $this->repo->bestandFuerVerlegeort((int) $foto['verlegeort_id']),
        ];
        // Im Editor geöffnet: Frist bis zum Löschen des Vollbilds (Seite „Speicher“) beginnt neu
        $this->fotoRepo->benutzt([(int) $foto['id']]);
        Logger::get()->debug('Erfassung geladen', ['foto_id' => $foto['id'], 'zuschnitte' => count($daten['zuschnitte'])]);
        Response::success($daten);
    }

    // GET /verlegeorte/{id}/erfassung
    // Übersicht für den Editor über alle Fotos eines Verlegeorts: Fotos (Steinfotos zuerst) mit Anzahl
    // ihrer Zuschnitte. Bearbeitet wird je Foto über /verlegeort-fotos/{id}/erfassung.
    public function erfassungOrt(array $params): void
    {
        Auth::required();
        $ortId = $this->intParam($params, 'id');
        $ort   = $this->ortRepo->findById($ortId);
        if ($ort === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }
        $anzahl = $this->repo->anzahlJeFoto($ortId);
        $fotos  = [];
        foreach ($this->fotosImEditor($ortId) as $f) {
            $fotos[] = [
                'id'                => (int) $f['id'],
                'typ'               => $f['typ'],
                'beschreibung'      => $f['beschreibung'],
                'hauptbild'         => (bool) $f['hauptbild'],
                'reihenfolge'       => (int) $f['reihenfolge'],
                'foto_pfad'         => $f['foto_pfad'],
                'datei_vorhanden'   => $this->dateiVorhanden($f),
                'wikimedia_commons' => $f['wikimedia_commons'],
                'zuschnitte'        => $anzahl[(int) $f['id']]['gesamt'] ?? 0,
                'zugeordnet'        => $anzahl[(int) $f['id']]['zugeordnet'] ?? 0,
            ];
        }
        Logger::get()->debug('Erfassung (Verlegeort) geladen', ['verlegeort_id' => $ortId, 'fotos' => count($fotos)]);
        Response::success(['verlegeort' => $ort, 'fotos' => $fotos]);
    }

    // GET /verlegeort-fotos/{id}/bild
    // Liefert die lokale Datei über die API aus (für Canvas-Verarbeitung ohne CORS-Probleme)
    public function bild(array $params): void
    {
        Auth::required();
        $foto = $this->fotoOder404($this->intParam($params, 'id'));

        $pfad = !empty($foto['foto_pfad']) ? $this->dateiService->fullPath($foto['foto_pfad']) : null;
        if ($pfad === null || !is_file($pfad)) {
            Response::error('Keine lokale Datei vorhanden.', 404);
        }

        header('Content-Type: ' . (mime_content_type($pfad) ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($pfad));
        header('Cache-Control: private, max-age=3600');
        readfile($pfad);
        exit;
    }

    // POST /verlegeort-fotos/{id}/arbeitskopie
    // Lädt ein nur auf Commons liegendes Foto in voller Auflösung als lokale Datei herunter (für den Steineditor;
    // der Editor ruft das beim Öffnen eines solchen Fotos selbst auf)
    public function arbeitskopie(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);

        if ($this->dateiVorhanden($alt)) {
            Response::success($alt + ['datei_vorhanden' => true]);
        }
        if (empty($alt['wikimedia_commons'])) {
            Response::error('Kein Commons-Link vorhanden.', 422);
        }
        if (!empty($alt['foto_pfad'])) {
            // Datensatz verweist auf eine Datei, die es nicht (mehr) gibt: Original neu holen
            Logger::get()->warning('Arbeitskopie: lokale Datei fehlt, wird von Commons neu geladen', ['foto_id' => $id, 'pfad' => $alt['foto_pfad']]);
        }
        // Große Originale brauchen länger als das PHP-Standardlimit (sonst bricht der Prozess ab);
        // Sitzung freigeben, damit die übrige Verwaltung währenddessen weiter antwortet
        set_time_limit(FotoService::DOWNLOAD_TIMEOUT + 30);
        session_write_close();

        try {
            $import = $this->fotoService->commonsImport($alt['wikimedia_commons']);
        } catch (FotoException $e) {
            Logger::get()->warning('Arbeitskopie von Commons fehlgeschlagen', ['foto_id' => $id, 'datei' => $alt['wikimedia_commons'], 'fehler' => $e->getMessage()]);
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $daten = ['foto_pfad' => $import['foto_pfad'], 'hash' => $import['hash'], 'commons_sha1' => $import['commons_sha1']];

        // Vollbild war gelöscht (Seite „Speicher“): Ist es noch dieselbe Datei wie damals? Sonst passen
        // die gespeicherten Rahmen womöglich nicht mehr (Datei auf Commons überschrieben).
        $hinweis = null;
        if (!empty($alt['commons_sha1']) && $import['commons_sha1'] !== null && $alt['commons_sha1'] !== $import['commons_sha1']) {
            $anzahl  = count($this->repo->findByFoto($id));
            $hinweis = 'Die Datei auf Commons wurde seit dem letzten Abgleich geändert (anderer SHA-1).'
                . ($anzahl > 0 ? " Bitte die $anzahl Rahmen der Zuschnitte prüfen." : '');
            Logger::get()->warning('Arbeitskopie: Commons-Datei weicht vom gemerkten SHA-1 ab', [
                'foto_id' => $id, 'datei' => $alt['wikimedia_commons'], 'alt' => $alt['commons_sha1'],
                'neu' => $import['commons_sha1'], 'zuschnitte' => $anzahl,
            ]);
        }
        // Lizenzdaten nur ergänzen, nicht überschreiben
        foreach (['foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url'] as $feld) {
            if (empty($alt[$feld])) {
                $daten[$feld] = $import[$feld];
            }
        }
        $exif = $this->fotoService->exifLesen($import['foto_pfad']);
        foreach ($exif as $feld => $wert) {
            if ($wert !== null && empty($alt[$feld])) {
                $daten[$feld] = $wert;
            }
        }

        $this->fotoRepo->update($id, $daten, $user['benutzername']);
        $neu = $this->fotoRepo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->info('Arbeitskopie von Commons geladen', ['foto_id' => $id, 'datei' => $alt['wikimedia_commons'], 'von' => $user['benutzername']]);

        Response::success($neu + ['datei_vorhanden' => true, 'hinweis' => $hinweis]);
    }

    /** Liegt die lokale Datei des Fotos wirklich vor? (foto_pfad kann auf eine fehlende Datei zeigen) */
    private function dateiVorhanden(array $foto): bool
    {
        return !empty($foto['foto_pfad']) && is_file($this->dateiService->fullPath($foto['foto_pfad']));
    }

    // POST /verlegeort-fotos/{id}/zuschnitte  (multipart)
    //   zuschnitte = JSON [{ id: int|null, ecken: [[x,y]×4], reihenfolge: int, typ: stein|schwelle, datei: "<Feldname>"|null }]
    //   ecken: oben links, oben rechts, unten rechts, unten links – bei gedrehten Rahmen (Schwelle) entsprechend gedreht
    //   <Feldname> = JPEG des entzerrten Zuschnitts (Pflicht bei neuen, optional bei geänderten)
    // Gleicht die Zuschnitte des Fotos mit der Liste ab: neue anlegen, vorhandene aktualisieren,
    // nicht mehr enthaltene löschen.
    public function speichern(array $params): void
    {
        $user   = Auth::required();
        $fotoId = $this->intParam($params, 'id');
        $foto   = $this->fotoOder404($fotoId);

        $liste = json_decode((string) ($_POST['zuschnitte'] ?? ''), true);
        if (!is_array($liste)) {
            Response::error('zuschnitte fehlt oder ist kein gültiges JSON.', 422);
        }
        if (count($liste) > self::MAX_ZUSCHNITTE) {
            Response::error('Zu viele Zuschnitte (max. ' . self::MAX_ZUSCHNITTE . ').', 422);
        }

        $vorhanden = [];
        foreach ($this->repo->findByFoto($fotoId) as $z) {
            $vorhanden[(int) $z['id']] = $z;
        }

        // Erst alles prüfen, dann schreiben
        $eintraege = [];
        foreach ($liste as $i => $eintrag) {
            $zid   = isset($eintrag['id']) ? (int) $eintrag['id'] : null;
            $ecken = $this->eckenPruefen($eintrag['ecken'] ?? null, $i);
            $feld  = $eintrag['datei'] ?? null;
            $datei = $feld !== null ? ($_FILES[$feld] ?? null) : null;

            if ($zid !== null && !isset($vorhanden[$zid])) {
                Response::error("Zuschnitt $zid gehört nicht zu diesem Foto.", 422);
            }
            if ($zid === null && $datei === null) {
                Response::error('Für neue Zuschnitte fehlt die Bilddatei (Eintrag ' . ($i + 1) . ').', 422);
            }
            $typ = (string) ($eintrag['typ'] ?? 'stein');
            if (!in_array($typ, ['stein', 'schwelle'], true)) {
                Response::error('Unbekannter Typ „' . $typ . '“ (Eintrag ' . ($i + 1) . ').', 422);
            }
            $eintraege[] = [
                'id'          => $zid,
                'ecken'       => $ecken,
                'reihenfolge' => (int) ($eintrag['reihenfolge'] ?? $i + 1),
                'typ'         => $typ,
                'datei'       => $datei,
            ];
        }

        $neuAngelegt = 0;
        $geaendert   = 0;
        $behalten    = [];

        foreach ($eintraege as $e) {
            $pfad = null;
            if ($e['datei'] !== null) {
                $pfad = $this->bildSpeichern($e['datei'], $fotoId);
            }

            if ($e['id'] === null) {
                $behalten[] = $this->repo->create($fotoId, $pfad, $e['ecken'], $e['reihenfolge'], $user['benutzername'], $e['typ']);
                $neuAngelegt++;
                continue;
            }

            $alt = $vorhanden[$e['id']];
            $this->repo->update($e['id'], $e['ecken'], $e['reihenfolge'], $pfad, $user['benutzername'], $e['typ']);
            if ($pfad !== null && $alt['dateipfad'] !== $pfad) {
                $this->dateiService->delete($alt['dateipfad']);
                $geaendert++;
            }
            $behalten[] = $e['id'];
        }

        // Nicht mehr enthaltene Zuschnitte löschen
        $geloescht = 0;
        foreach ($vorhanden as $zid => $alt) {
            if (in_array($zid, $behalten, true)) {
                continue;
            }
            $this->repo->delete($zid);
            $this->dateiService->delete($alt['dateipfad']);
            $geloescht++;
            if ($alt['stolperstein_id'] !== null) {
                Logger::get()->warning('Zugeordneten Zuschnitt gelöscht', ['zuschnitt_id' => $zid, 'stein_id' => $alt['stolperstein_id']]);
            }
        }

        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_foto_zuschnitte', $fotoId,
            ['anzahl' => count($vorhanden)],
            ['anzahl' => count($behalten), 'neu' => $neuAngelegt, 'datei_geaendert' => $geaendert, 'geloescht' => $geloescht]
        );
        $this->fotoRepo->benutzt([$fotoId]);
        Logger::get()->info('Zuschnitte gespeichert', [
            'foto_id' => $fotoId, 'neu' => $neuAngelegt, 'datei_geaendert' => $geaendert,
            'geloescht' => $geloescht, 'gesamt' => count($behalten), 'von' => $user['benutzername'],
        ]);

        Response::success($this->repo->findByFoto($fotoId));
    }

    // GET /verlegeort-fotos/{id}/zuschnitte.zip
    // Einzelbilder + manifest.json (Format 1, ein Foto) für den Inschrift-Skill
    public function zip(array $params): void
    {
        Auth::required();
        $this->zipAusgeben($this->kontextFoto($this->intParam($params, 'id')));
    }

    // GET /verlegeorte/{id}/zuschnitte.zip
    // Einzelbilder aller Fotos des Verlegeorts + manifest.json (Format 2)
    public function zipOrt(array $params): void
    {
        Auth::required();
        $this->zipAusgeben($this->kontextOrt($this->intParam($params, 'id')));
    }

    // POST /verlegeort-fotos/{id}/inschriften  (JSON = inschriften.json aus dem Skill, Format 1)
    public function inschriftenImport(array $params): void
    {
        $user = Auth::required();
        $this->inschriftenEinlesen($this->kontextFoto($this->intParam($params, 'id')), $this->jsonBody(), $user);
    }

    // POST /verlegeorte/{id}/inschriften  (Format 2 für den Verlegeort; Format 1 eines seiner Fotos geht auch)
    public function inschriftenImportOrt(array $params): void
    {
        $user = Auth::required();
        $this->inschriftenEinlesen($this->kontextOrt($this->intParam($params, 'id')), $this->jsonBody(), $user);
    }

    // GET /verlegeort-fotos/{id}/zuordnung
    public function zuordnung(array $params): void
    {
        Auth::required();
        Response::success($this->zuordnungsDaten($this->kontextFoto($this->intParam($params, 'id'))));
    }

    // GET /verlegeorte/{id}/zuordnung
    public function zuordnungOrt(array $params): void
    {
        Auth::required();
        Response::success($this->zuordnungsDaten($this->kontextOrt($this->intParam($params, 'id'))));
    }

    // POST /verlegeort-fotos/{id}/zuordnen
    // { eintraege: [{ zuschnitt_id, aktion: bestand|person|neu|schwelle|ueberspringen, stein_id, person_id,
    //                 foto: bool, inschrift: bool, inschrift_text, person: {titel, vorname, nachname, geburtsname, jahrgang},
    //                 bezeichnung (nur schwelle),
    //                 personen: [{person_id} | {neu: {titel, vorname, nachname, geburtsname, jahrgang}}] (schwelle bzw. Bestandsschwelle),
    //                 pos_x, pos_y }] }
    public function zuordnen(array $params): void
    {
        $user = Auth::required();
        $this->zuordnenAusfuehren($this->kontextFoto($this->intParam($params, 'id')), $user);
    }

    // POST /verlegeorte/{id}/zuordnen  (wie oben, für Zuschnitte aller Fotos des Verlegeorts)
    public function zuordnenOrt(array $params): void
    {
        $user = Auth::required();
        $this->zuordnenAusfuehren($this->kontextOrt($this->intParam($params, 'id')), $user);
    }

    // --- gemeinsame Abläufe für ein Foto bzw. den ganzen Verlegeort -------------------------

    /**
     * Kontext eines Fotos: Verlegeort, dieses Foto und seine Zuschnitte.
     * @return array{ort_id: int, ort: array, foto_id: int|null, fotos: array<int, array>, zuschnitte: list<array>}
     */
    private function kontextFoto(int $fotoId): array
    {
        $foto = $this->fotoOder404($fotoId);
        $ortId = (int) $foto['verlegeort_id'];
        return [
            'ort_id'     => $ortId,
            'ort'        => $this->ortRepo->findById($ortId) ?? [],
            'foto_id'    => $fotoId,
            'fotos'      => [$fotoId => $foto],
            'zuschnitte' => $this->repo->findByFoto($fotoId),
        ];
    }

    /** Kontext eines Verlegeorts: alle Fotos (Editor-Reihenfolge) und alle ihre Zuschnitte */
    private function kontextOrt(int $ortId): array
    {
        $ort = $this->ortRepo->findById($ortId);
        if ($ort === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }
        $fotos = [];
        foreach ($this->fotosImEditor($ortId) as $f) {
            $fotos[(int) $f['id']] = $f;
        }
        $zuschnitte = $this->repo->findByVerlegeort($ortId);
        // Zuschnitte eines Fotos, dessen Datei inzwischen entfernt wurde: Foto trotzdem kennen (Lizenz, Manifest)
        foreach ($zuschnitte as $z) {
            $fid = (int) $z['verlegeort_foto_id'];
            if (!isset($fotos[$fid])) {
                $fotos[$fid] = $this->fotoRepo->findById($fid);
            }
        }
        return [
            'ort_id'     => $ortId,
            'ort'        => $ort,
            'foto_id'    => null,
            'fotos'      => $fotos,
            'zuschnitte' => $zuschnitte,
        ];
    }

    /**
     * Bearbeitbare Fotos eines Verlegeorts (mit Datei oder Commons-Link) in der Reihenfolge des Editors:
     * Steinfotos zuerst, darin das Hauptbild, dann wie in der Galerie (wie ZuschnittRepository::FOTO_REIHENFOLGE).
     * Die Position in dieser Liste ist die Fotonummer in Fotoleiste und Manifest.
     */
    private function fotosImEditor(int $ortId): array
    {
        $fotos = array_values(array_filter($this->fotoRepo->findByVerlegeort($ortId),
            fn($f) => !empty($f['foto_pfad']) || !empty($f['wikimedia_commons'])));
        usort($fotos, fn($a, $b) => [$a['typ'] !== 'steine', $a['hauptbild'] ? 0 : 1, (int) $a['reihenfolge'], (int) $a['id']]
                                   <=> [$b['typ'] !== 'steine', $b['hauptbild'] ? 0 : 1, (int) $b['reihenfolge'], (int) $b['id']]);
        return $fotos;
    }

    private function zipAusgeben(array $k): void
    {
        if ($k['zuschnitte'] === []) {
            Response::error('Noch keine Zuschnitte gespeichert.', 422);
        }
        $ort     = $k['ort'];
        $bestand = $this->repo->bestandFuerVerlegeort($k['ort_id']);
        $proOrt  = $k['foto_id'] === null;
        $log     = $proOrt ? ['verlegeort_id' => $k['ort_id']] : ['foto_id' => $k['foto_id']];

        $tmp = tempnam(sys_get_temp_dir(), 'zuschnitte_');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            Logger::get()->error('ZIP konnte nicht angelegt werden', $log);
            Response::error('ZIP konnte nicht erstellt werden.', 500);
        }

        // Fotonummer (1, 2, …) wie in der Fotoleiste des Editors; nur Fotos mit Zuschnitten im Manifest
        $fotoNr = [];
        foreach (array_keys($k['fotos']) as $i => $fid) {
            $fotoNr[$fid] = $i + 1;
        }
        $eintraege = [];
        $jeFoto    = [];
        foreach ($k['zuschnitte'] as $z) {
            $datei = 'z' . $z['id'] . '.jpg';
            $pfad  = $this->dateiService->fullPath($z['dateipfad']);
            if (!is_file($pfad)) {
                Logger::get()->warning('Zuschnitt-Datei fehlt', ['zuschnitt_id' => $z['id'], 'pfad' => $z['dateipfad']]);
                continue;
            }
            $zip->addFile($pfad, $datei);
            $eintrag = [
                'zuschnitt_id'    => (int) $z['id'],
                'datei'           => $datei,
                'reihenfolge'     => (int) $z['reihenfolge'],
                'typ'             => $z['typ'] ?? 'stein',
                'stolperstein_id' => $z['stolperstein_id'] !== null ? (int) $z['stolperstein_id'] : null,
            ];
            if ($proOrt) {
                $fid = (int) $z['verlegeort_foto_id'];
                $eintrag = ['zuschnitt_id' => $eintrag['zuschnitt_id'], 'verlegeort_foto_id' => $fid,
                            'nummer' => count($eintraege) + 1] + $eintrag;
                $jeFoto[$fid] = ($jeFoto[$fid] ?? 0) + 1;
            }
            $eintraege[] = $eintrag;
        }

        $ortInfo = [
            'id'        => (int) $ort['id'],
            'adresse'   => trim(($ort['strasse_aktuell'] ?? '') . ' ' . ($ort['hausnummer_aktuell'] ?? '')),
            'stadtteil' => $ort['stadtteil'] ?? null,
            'stadt'     => $ort['stadt'] ?? null,
            'hinweis'   => $ort['beschreibung'] ?? null,
        ];
        if ($proOrt) {
            $fotos = [];
            foreach ($jeFoto as $fid => $anzahl) {
                $f = $k['fotos'][$fid];
                $fotos[] = [
                    'verlegeort_foto_id' => $fid,
                    'nummer'             => $fotoNr[$fid],
                    'typ'                => $f['typ'],
                    'beschreibung'       => $f['beschreibung'] ?? null,
                    'zuschnitte'         => $anzahl,
                ];
            }
            $manifest = [
                'format'        => 'stolpersteine-zuschnitte/2',
                'erstellt_am'   => date('c'),
                'instanz'       => InstanzService::kennung(),
                'verlegeort_id' => $k['ort_id'],
                'verlegeort'    => $ortInfo,
                'fotos'         => $fotos,
                'zuschnitte'    => $eintraege,
                'bestand'       => $bestand,
                'ausgabe'       => 'inschriften.json im Format stolpersteine-inschriften/2',
            ];
            $name = 'zuschnitte_ort' . $k['ort_id'] . '.zip';
        } else {
            $manifest = [
                'format'             => 'stolpersteine-zuschnitte/1',
                'erstellt_am'        => date('c'),
                'instanz'            => InstanzService::kennung(),
                'verlegeort_foto_id' => $k['foto_id'],
                'verlegeort'         => $ortInfo,
                'zuschnitte'         => $eintraege,
                'bestand'            => $bestand,
                'ausgabe'            => 'inschriften.json im Format stolpersteine-inschriften/1',
            ];
            $name = 'zuschnitte_foto' . $k['foto_id'] . '.zip';
        }
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->close();

        Logger::get()->info('Zuschnitt-ZIP erstellt', $log + ['zuschnitte' => count($eintraege), 'fotos' => $proOrt ? count($jeFoto) : 1, 'bestand' => count($bestand)]);

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        unlink($tmp);
        exit;
    }

    private function inschriftenEinlesen(array $k, array $body, array $user): void
    {
        $log    = $k['foto_id'] === null ? ['verlegeort_id' => $k['ort_id']] : ['foto_id' => $k['foto_id']];
        $format = (string) ($body['format'] ?? '');
        if (!in_array($format, ['stolpersteine-inschriften/1', 'stolpersteine-inschriften/2'], true)) {
            Response::error('Unbekanntes Dateiformat – erwartet wird inschriften.json aus dem Skill stolperstein-inschrift.', 422);
        }
        // Stammt die Datei aus diesem System? (IDs können in lokal und Produktion zufällig gleich sein)
        $hinweise = [];
        $herkunft = $body['instanz'] ?? null;
        if (is_array($herkunft) && !empty($herkunft['id'])) {
            if ((string) $herkunft['id'] !== InstanzService::id()) {
                Logger::get()->warning('Inschriften-Import aus fremder Instanz abgelehnt', $log + ['herkunft' => $herkunft, 'von' => $user['benutzername']]);
                Response::error('Die Datei stammt aus einem anderen System („' . ($herkunft['name'] ?? '?') . '“), nicht aus diesem („'
                    . InstanzService::name() . '“). Bitte das ZIP hier herunterladen und den Skill erneut ausführen.', 422);
            }
        } else {
            $hinweise[] = 'Die Datei enthält keine Systemkennung (ältere Skill-Version) – Herkunft nicht geprüft.';
        }

        // Format 1 gehört zu einem Foto, Format 2 zu einem Verlegeort
        if ($format === 'stolpersteine-inschriften/2') {
            if ($k['foto_id'] !== null) {
                Response::error('Die Datei gehört zu einem ganzen Verlegeort – bitte im Steineditor des Verlegeorts importieren.', 422);
            }
            if ((int) ($body['verlegeort_id'] ?? 0) !== $k['ort_id']) {
                Response::error('Die Datei gehört zu Verlegeort ' . (int) ($body['verlegeort_id'] ?? 0) . ', nicht zu diesem (' . $k['ort_id'] . ').', 422);
            }
        } else {
            $dateiFoto = (int) ($body['verlegeort_foto_id'] ?? 0);
            if ($k['foto_id'] !== null ? $dateiFoto !== $k['foto_id'] : !isset($k['fotos'][$dateiFoto])) {
                Response::error('Die Datei gehört zu Foto ' . $dateiFoto . ', nicht zu '
                    . ($k['foto_id'] !== null ? 'diesem Foto (' . $k['foto_id'] . ')' : 'diesem Verlegeort') . '.', 422);
            }
        }
        if (!is_array($body['zuschnitte'] ?? null)) {
            Response::error('zuschnitte fehlt.', 422);
        }

        $vorhanden = [];
        foreach ($k['zuschnitte'] as $z) {
            // Format 1 im Verlegeort: nur die Zuschnitte des Fotos aus der Datei erwarten
            if ($format === 'stolpersteine-inschriften/1' && $k['foto_id'] === null
                && (int) $z['verlegeort_foto_id'] !== (int) $body['verlegeort_foto_id']) {
                continue;
            }
            $vorhanden[(int) $z['id']] = $z;
        }

        $importiert = 0;
        foreach ($body['zuschnitte'] as $e) {
            $zid = (int) ($e['zuschnitt_id'] ?? 0);
            if (!isset($vorhanden[$zid])) {
                $hinweise[] = "Zuschnitt $zid gibt es (nicht mehr) – übersprungen.";
                continue;
            }
            $this->repo->setErkennung($zid, $this->erkennungBereinigen($e), $user['benutzername']);
            $importiert++;
        }
        $fehlend = count($vorhanden) - $importiert;
        if ($fehlend > 0) {
            $hinweise[] = "$fehlend Zuschnitt(e) ohne Eintrag in der Datei.";
        }

        Logger::get()->info('Inschriften importiert', $log + ['format' => $format, 'importiert' => $importiert, 'hinweise' => count($hinweise), 'von' => $user['benutzername']]);
        // Erkennung neu laden
        $k['zuschnitte'] = $k['foto_id'] !== null ? $this->repo->findByFoto($k['foto_id']) : $this->repo->findByVerlegeort($k['ort_id']);
        Response::success(['importiert' => $importiert, 'hinweise' => $hinweise] + $this->zuordnungsDaten($k));
    }

    private function zuordnenAusfuehren(array $k, array $user): void
    {
        $ortId     = $k['ort_id'];
        $log       = $k['foto_id'] === null ? ['verlegeort_id' => $ortId] : ['foto_id' => $k['foto_id']];
        $eintraege = $this->jsonBody()['eintraege'] ?? null;
        if (!is_array($eintraege)) {
            Response::error('eintraege fehlt.', 422);
        }

        $zuschnitte = [];
        foreach ($k['zuschnitte'] as $z) {
            $zuschnitte[(int) $z['id']] = $z;
        }
        $bestand = [];
        foreach ($this->repo->bestandFuerVerlegeort($ortId) as $b) {
            $bestand[(int) $b['stein_id']] = $b;
        }
        $personRepo = new PersonRepository();
        $steinRepo  = new StolpersteinRepository();
        $wo         = $k['foto_id'] !== null ? 'diesem Foto' : 'diesem Verlegeort';

        // --- Prüfen, bevor irgendetwas geschrieben wird ---
        // Derselbe Stein darf mehrfach vorkommen (z. B. auf Übersichts- und Nahaufnahme),
        // aber Foto und Inschrift kommen jeweils nur aus einem Zuschnitt.
        $plan = [];
        $steinFoto = [];
        $steinInschrift = [];
        foreach ($eintraege as $i => $e) {
            $nr     = 'Eintrag ' . ($i + 1);
            $zid    = (int) ($e['zuschnitt_id'] ?? 0);
            $aktion = (string) ($e['aktion'] ?? '');
            if (!isset($zuschnitte[$zid])) {
                Response::error("$nr: Zuschnitt $zid gehört nicht zu $wo.", 422);
            }
            if ($aktion === 'ueberspringen') {
                continue;
            }
            if ($zuschnitte[$zid]['stolperstein_id'] !== null) {
                Response::error("$nr: Zuschnitt $zid ist bereits einem Stein zugeordnet.", 422);
            }
            switch ($aktion) {
                case 'bestand':
                    $steinId = (int) ($e['stein_id'] ?? 0);
                    if (!isset($bestand[$steinId])) {
                        Response::error("$nr: Stein $steinId liegt nicht an diesem Verlegeort.", 422);
                    }
                    if (!empty($e['foto']) && isset($steinFoto[$steinId])) {
                        Response::error("$nr: Für Stein $steinId soll das Foto aus mehreren Zuschnitten kommen – bitte nur bei einem wählen.", 422);
                    }
                    if (!empty($e['inschrift']) && trim((string) ($e['inschrift_text'] ?? '')) !== '' && isset($steinInschrift[$steinId])) {
                        Response::error("$nr: Für Stein $steinId soll die Inschrift aus mehreren Zuschnitten kommen – bitte nur bei einem wählen.", 422);
                    }
                    if (!empty($e['foto'])) {
                        $steinFoto[$steinId] = true;
                    }
                    if (!empty($e['inschrift']) && trim((string) ($e['inschrift_text'] ?? '')) !== '') {
                        $steinInschrift[$steinId] = true;
                    }
                    if (!empty($e['personen']) && ($bestand[$steinId]['typ'] ?? 'stein') !== 'schwelle') {
                        Response::error("$nr: Personen lassen sich nur einer Stolperschwelle zuordnen.", 422);
                    }
                    $this->schwellenPersonenPruefen($e['personen'] ?? [], $nr, $personRepo);
                    break;
                case 'schwelle':
                    if (trim((string) ($e['bezeichnung'] ?? '')) === '') {
                        Response::error("$nr: Für eine Stolperschwelle ist die Bezeichnung nötig.", 422);
                    }
                    $this->schwellenPersonenPruefen($e['personen'] ?? [], $nr, $personRepo);
                    break;
                case 'person':
                    $personId = (int) ($e['person_id'] ?? 0);
                    if ($personRepo->findById($personId) === null) {
                        Response::error("$nr: Person $personId nicht gefunden.", 422);
                    }
                    if (in_array($personId, array_map(fn($b) => (int) $b['person_id'], $bestand), true)) {
                        Response::error("$nr: Person $personId hat an diesem Verlegeort schon einen Stein – bitte „Bestand“ wählen.", 422);
                    }
                    break;
                case 'neu':
                    if (trim((string) ($e['person']['nachname'] ?? '')) === '') {
                        Response::error("$nr: Für eine neue Person ist der Nachname nötig.", 422);
                    }
                    break;
                default:
                    Response::error("$nr: Unbekannte Aktion „{$aktion}“.", 422);
            }
            $plan[] = $e + ['_zuschnitt' => $zuschnitte[$zid]];
        }

        $pdo          = Database::connection();
        $kopien       = [];   // bei Fehler wieder löschen
        $altDateien   = [];   // nach Erfolg löschen (ersetzte Stein-Fotos)
        $indexUpdate  = [];
        $zaehler      = ['bestand' => 0, 'foto' => 0, 'inschrift' => 0, 'person' => 0, 'neu' => 0, 'schwelle' => 0, 'verknuepft' => 0];
        $protokoll    = [];

        $pdo->beginTransaction();
        try {
            foreach ($plan as $e) {
                $z        = $e['_zuschnitt'];
                $aktion   = $e['aktion'];
                $text     = trim((string) ($e['inschrift_text'] ?? ''));
                $text     = $text !== '' ? $text : null;
                $fotoNeu  = null;
                // Lizenz und Aufnahmedatum kommen vom Ursprungsfoto des Zuschnitts
                $lizenz   = $this->lizenzVomFoto($k['fotos'][(int) $z['verlegeort_foto_id']] ?? $this->fotoOder404((int) $z['verlegeort_foto_id']));

                if ($aktion === 'bestand') {
                    $steinId = (int) $e['stein_id'];
                    $alt     = $steinRepo->findById($steinId);
                    $name    = ($alt['typ'] ?? 'stein') === 'schwelle'
                        ? 'Stolperschwelle_' . ($alt['bezeichnung'] ?? 'schwelle')
                        : 'Stolperstein_' . (trim(($alt['vorname'] ?? '') . '_' . ($alt['nachname'] ?? '')) ?: 'stein');
                    if (!empty($e['foto'])) {
                        $fotoNeu  = $this->fotoService->dateiKopieren($z['dateipfad'], $name);
                        $kopien[] = $fotoNeu;
                        // Ein Stein hat genau ein Foto: ersetzt der Zuschnitt ein Commons-Foto (z. B. ein Gruppenbild),
                        // wird die Commons-Verknüpfung gelöst (der alte Dateiname steht im Audit-Log)
                        $steinRepo->updateFoto($steinId, ['foto_pfad' => $fotoNeu, 'wikimedia_commons' => null] + $lizenz, $user['benutzername']);
                        if (!empty($alt['wikimedia_commons'])) {
                            Logger::get()->info('Commons-Foto durch Zuschnitt ersetzt', ['stein_id' => $steinId, 'commons_alt' => $alt['wikimedia_commons']]);
                        }
                        if (!empty($alt['foto_pfad'])) {
                            $altDateien[] = $alt['foto_pfad'];
                        }
                        $zaehler['foto']++;
                    }
                    if (!empty($e['inschrift']) && $text !== null) {
                        $steinRepo->updateInschrift($steinId, $text, $user['benutzername']);
                        $indexUpdate[$steinId] = true;
                        $zaehler['inschrift']++;
                    }
                    $this->repo->setStein((int) $z['id'], $steinId, $user['benutzername']);
                    AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $steinId, $alt, $steinRepo->findById($steinId));
                    if (!empty($e['personen'])) {
                        $zaehler['verknuepft'] += $this->schwellenPersonenVerknuepfen($steinId, $e['personen'], $user, $zaehler);
                        $indexUpdate[$steinId] = true;
                    }
                    $zaehler['bestand']++;
                    $protokoll[] = ['zuschnitt' => $z['id'], 'bestand' => $steinId];
                    continue;
                }

                // Neue Stolperschwelle (ohne Person; genannte Personen nach Bestätigung verknüpfen)
                if ($aktion === 'schwelle') {
                    $bezeichnung = trim((string) $e['bezeichnung']);
                    if (!empty($e['foto'])) {
                        $fotoNeu  = $this->fotoService->dateiKopieren($z['dateipfad'], 'Stolperschwelle_' . $bezeichnung);
                        $kopien[] = $fotoNeu;
                    }
                    $steinId = $steinRepo->create([
                        'typ'           => 'schwelle',
                        'bezeichnung'   => $bezeichnung,
                        'verlegeort_id' => $ortId,
                        'inschrift'     => !empty($e['inschrift']) ? $text : null,
                        'pos_x'         => isset($e['pos_x']) ? (int) $e['pos_x'] : null,
                        'pos_y'         => isset($e['pos_y']) ? (int) $e['pos_y'] : null,
                        'foto_pfad'     => $fotoNeu,
                        'status'        => 'neu',
                    ] + ($fotoNeu !== null ? $lizenz : []), $user['benutzername']);
                    $this->repo->setStein((int) $z['id'], $steinId, $user['benutzername']);
                    AuditRepository::log($user['benutzername'], 'INSERT', 'stolpersteine', $steinId, null, $steinRepo->findById($steinId));
                    $zaehler['verknuepft'] += $this->schwellenPersonenVerknuepfen($steinId, $e['personen'] ?? [], $user, $zaehler);
                    $indexUpdate[$steinId] = true;
                    $zaehler['schwelle']++;
                    $protokoll[] = ['zuschnitt' => $z['id'], 'schwelle_neu' => $steinId];
                    continue;
                }

                // Person: vorhandene oder neue
                if ($aktion === 'person') {
                    $personId = (int) $e['person_id'];
                    $person   = $personRepo->findById($personId);
                    $zaehler['person']++;
                } else {
                    $personId = $this->personAnlegen($e['person'] ?? [], $personRepo, $user);
                    $person   = $personRepo->findById($personId);
                    $zaehler['neu']++;
                }
                $name = trim(($person['vorname'] ?? '') . '_' . ($person['nachname'] ?? '')) ?: 'stein';

                if (!empty($e['foto'])) {
                    $fotoNeu  = $this->fotoService->dateiKopieren($z['dateipfad'], 'Stolperstein_' . $name);
                    $kopien[] = $fotoNeu;
                }
                $steinId = $steinRepo->create([
                    'person_id'     => $personId,
                    'verlegeort_id' => $ortId,
                    'inschrift'     => !empty($e['inschrift']) ? $text : null,
                    'pos_x'         => isset($e['pos_x']) ? (int) $e['pos_x'] : null,
                    'pos_y'         => isset($e['pos_y']) ? (int) $e['pos_y'] : null,
                    'foto_pfad'     => $fotoNeu,
                    'status'        => 'neu',
                ] + ($fotoNeu !== null ? $lizenz : []), $user['benutzername']);
                $this->repo->setStein((int) $z['id'], $steinId, $user['benutzername']);
                AuditRepository::log($user['benutzername'], 'INSERT', 'stolpersteine', $steinId, null, $steinRepo->findById($steinId));
                $indexUpdate[$steinId] = true;
                $protokoll[] = ['zuschnitt' => $z['id'], 'stein_neu' => $steinId, 'person' => $personId, 'person_neu' => $aktion === 'neu'];
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            foreach ($kopien as $pfad) {
                $this->dateiService->delete($pfad);
            }
            Logger::get()->error('Zuordnung fehlgeschlagen', $log + ['fehler' => $e->getMessage()]);
            Response::error('Zuordnung fehlgeschlagen: ' . $e->getMessage(), $e instanceof FotoException ? ($e->getCode() ?: 500) : 500);
        }

        foreach ($altDateien as $pfad) {
            $this->dateiService->delete($pfad);
        }
        $suchindex = new SuchindexService();
        foreach (array_keys($indexUpdate) as $steinId) {
            $suchindex->update($steinId);
        }

        Logger::get()->info('Zuschnitte zugeordnet', $log + ['zaehler' => $zaehler, 'details' => $protokoll, 'von' => $user['benutzername']]);
        $k['zuschnitte'] = $k['foto_id'] !== null ? $this->repo->findByFoto($k['foto_id']) : $this->repo->findByVerlegeort($ortId);
        Response::success(['zaehler' => $zaehler] + $this->zuordnungsDaten($k));
    }

    // POST /verlegeort-fotos/{id}/zuschnitte/{zid}/foto-uebernehmen
    // Nachträglich: Zuschnitt eines bereits zugeordneten Steins als dessen Foto übernehmen (ersetzt das alte Foto)
    public function fotoUebernehmen(array $params): void
    {
        $user   = Auth::required();
        $fotoId = $this->intParam($params, 'id');
        $zid    = $this->intParam($params, 'zid');
        $foto   = $this->fotoOder404($fotoId);

        $z = $this->repo->findById($zid);
        if ($z === null || (int) $z['verlegeort_foto_id'] !== $fotoId) {
            Logger::get()->warning('Foto-Übernahme: Zuschnitt nicht gefunden', ['foto_id' => $fotoId, 'zuschnitt_id' => $zid]);
            Response::error('Zuschnitt nicht gefunden.', 404);
        }
        if ($z['stolperstein_id'] === null) {
            Response::error('Der Zuschnitt ist noch keinem Stein zugeordnet.', 422);
        }
        $steinId   = (int) $z['stolperstein_id'];
        $steinRepo = new StolpersteinRepository();
        $alt       = $steinRepo->findById($steinId);
        if ($alt === null) {
            Logger::get()->error('Foto-Übernahme: Stein fehlt', ['zuschnitt_id' => $zid, 'stein_id' => $steinId]);
            Response::error('Stein nicht gefunden.', 404);
        }
        $shaZuschnitt = $this->fotoService->sha1Lokal($z['dateipfad']);
        if ($shaZuschnitt !== null && $shaZuschnitt === $this->fotoService->sha1Lokal($alt['foto_pfad'] ?: null)) {
            Response::error('Das Steinfoto ist bereits dieser Zuschnitt.', 422);
        }

        $name = trim(($alt['vorname'] ?? '') . '_' . ($alt['nachname'] ?? '')) ?: 'stein';
        try {
            $fotoNeu = $this->fotoService->dateiKopieren($z['dateipfad'], 'Stolperstein_' . $name);
        } catch (FotoException $e) {
            Logger::get()->error('Foto-Übernahme: Kopieren fehlgeschlagen', ['zuschnitt_id' => $zid, 'fehler' => $e->getMessage()]);
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }
        try {
            // Wie bei der Zuordnung: ein Stein hat genau ein Foto, eine Commons-Verknüpfung wird gelöst
            $steinRepo->updateFoto($steinId, ['foto_pfad' => $fotoNeu, 'wikimedia_commons' => null] + $this->lizenzVomFoto($foto), $user['benutzername']);
        } catch (\Throwable $e) {
            $this->dateiService->delete($fotoNeu);
            Logger::get()->error('Foto-Übernahme fehlgeschlagen', ['zuschnitt_id' => $zid, 'stein_id' => $steinId, 'fehler' => $e->getMessage()]);
            Response::error('Foto konnte nicht übernommen werden.', 500);
        }
        if (!empty($alt['foto_pfad']) && $alt['foto_pfad'] !== $fotoNeu) {
            $this->dateiService->delete($alt['foto_pfad']);
        }
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $steinId, $alt, $steinRepo->findById($steinId));
        Logger::get()->info('Zuschnitt nachträglich als Steinfoto übernommen', [
            'foto_id' => $fotoId, 'zuschnitt_id' => $zid, 'stein_id' => $steinId,
            'foto_alt' => $alt['foto_pfad'] ?? null, 'commons_alt' => $alt['wikimedia_commons'] ?? null, 'von' => $user['benutzername'],
        ]);
        Response::success($this->zuordnungsDaten($this->kontextFoto($fotoId)));
    }

    // --- Hilfsmethoden ---

    /** Personen für eine Schwelle prüfen: vorhandene (person_id) oder neu (Nachname nötig) */
    private function schwellenPersonenPruefen(mixed $personen, string $nr, PersonRepository $personRepo): void
    {
        if (!is_array($personen)) {
            Response::error("$nr: personen muss eine Liste sein.", 422);
        }
        foreach ($personen as $j => $p) {
            if (isset($p['person_id'])) {
                if ($personRepo->findById((int) $p['person_id']) === null) {
                    Response::error("$nr: Person " . (int) $p['person_id'] . ' nicht gefunden.', 422);
                }
            } elseif (!is_array($p['neu'] ?? null) || trim((string) ($p['neu']['nachname'] ?? '')) === '') {
                Response::error("$nr: Genannte Person " . ($j + 1) . ' braucht eine Person oder einen Nachnamen.', 422);
            }
        }
    }

    /** Neue Person aus Feldern der Maske anlegen (Status validierung) */
    private function personAnlegen(array $p, PersonRepository $personRepo, array $user): int
    {
        $jg = isset($p['jahrgang']) && preg_match('/^\d{4}$/', (string) $p['jahrgang']) ? (int) $p['jahrgang'] : null;
        $personId = $personRepo->create([
            'titel'                    => $this->leerAlsNull($p['titel'] ?? null),
            'vorname'                  => $this->leerAlsNull($p['vorname'] ?? null),
            'nachname'                 => trim((string) $p['nachname']),
            'geburtsname'              => $this->leerAlsNull($p['geburtsname'] ?? null),
            'geburtsdatum'             => $jg !== null ? sprintf('%04d-01-01', $jg) : null,
            'geburtsdatum_genauigkeit' => $jg !== null ? 'jahr' : null,
            'status'                   => 'validierung',
        ], $user['benutzername']);
        AuditRepository::log($user['benutzername'], 'INSERT', 'personen', $personId, null, $personRepo->findById($personId));
        return $personId;
    }

    /** Bestätigte Personen mit einer Schwelle verknüpfen (neue vorher anlegen); liefert die Anzahl */
    private function schwellenPersonenVerknuepfen(int $steinId, array $personen, array $user, array &$zaehler): int
    {
        if ($personen === []) {
            return 0;
        }
        $personRepo = new PersonRepository();
        $steinRepo  = new StolpersteinRepository();
        $alt        = $steinRepo->personenFuer($steinId);
        $anzahl     = 0;
        foreach ($personen as $p) {
            if (isset($p['person_id'])) {
                $personId = (int) $p['person_id'];
            } else {
                $personId = $this->personAnlegen($p['neu'], $personRepo, $user);
                $zaehler['neu']++;
            }
            $steinRepo->personVerknuepfen($steinId, $personId, null, $user['benutzername']);
            $anzahl++;
        }
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolperstein_personen', $steinId, ['personen' => $alt], ['personen' => $steinRepo->personenFuer($steinId)]);
        Logger::get()->info('Personen mit Stolperschwelle verknüpft', ['stein_id' => $steinId, 'anzahl' => $anzahl, 'von' => $user['benutzername']]);
        return $anzahl;
    }

    /** Lizenz und Aufnahmedatum eines Zuschnitts = die des Ausgangsfotos */
    private function lizenzVomFoto(array $foto): array
    {
        $lizenz = !empty($foto['foto_eigenes'])
            ? ['foto_eigenes' => 1, 'foto_lizenz_autor' => null, 'foto_lizenz_name' => null, 'foto_lizenz_url' => null]
            : ['foto_eigenes' => 0, 'foto_lizenz_autor' => $foto['foto_lizenz_autor'], 'foto_lizenz_name' => $foto['foto_lizenz_name'], 'foto_lizenz_url' => $foto['foto_lizenz_url']];
        $lizenz['foto_aufnahme_datum'] = $foto['aufnahme_datum'] ?? null;
        return $lizenz;
    }

    /** Zuschnitte mit Erkennung, Bestand und Vorschläge für die Zuordnungsansicht (ein Foto oder der Verlegeort) */
    private function zuordnungsDaten(array $k): array
    {
        $zuschnitte  = $k['zuschnitte'];
        $bestand     = $this->repo->bestandFuerVerlegeort($k['ort_id']);
        $vorschlaege = (new ZuordnungService())->vorschlaege($zuschnitte, $bestand, $k['ort_id']);
        // Ist das Steinfoto eines zugeordneten Zuschnitts genau dieser Zuschnitt? (sonst „Foto übernehmen“ anbieten)
        foreach ($zuschnitte as &$z) {
            $z['foto_ist_zuschnitt'] = false;
            if ($z['stolperstein_id'] !== null && !empty($z['stein_foto_pfad'])) {
                $sha = $this->fotoService->sha1Lokal($z['dateipfad']);
                $z['foto_ist_zuschnitt'] = $sha !== null && $sha === $this->fotoService->sha1Lokal($z['stein_foto_pfad']);
            }
        }
        unset($z);
        return ['zuschnitte' => $zuschnitte, 'bestand' => $bestand, 'vorschlaege' => $vorschlaege];
    }

    /** Nur bekannte Felder aus dem Skill-Ergebnis übernehmen */
    private function erkennungBereinigen(array $e): array
    {
        // Anführungszeichen wie in der Datenbank üblich als Akut (´Polenaktion´)
        $text = fn($v) => is_string($v) && trim($v) !== '' ? str_replace(["'", '‘', '’', '`'], '´', trim($v)) : null;
        $f    = is_array($e['felder'] ?? null) ? $e['felder'] : [];
        $jg   = $f['jahrgang'] ?? null;
        return [
            'lesbar'           => ($e['lesbar'] ?? true) !== false,
            // inschrift = natürliche Schreibweise; inschrift_normal nur noch aus älteren Skill-Ausgaben
            'inschrift'        => $text($e['inschrift_normal'] ?? null) ?? $text($e['inschrift'] ?? null),
            'felder'           => [
                'einleitung'  => $text($f['einleitung'] ?? null),
                'titel'       => $text($f['titel'] ?? null),
                'vorname'     => $text($f['vorname'] ?? null),
                'nachname'    => $text($f['nachname'] ?? null),
                'geburtsname' => $text($f['geburtsname'] ?? null),
                'jahrgang'    => is_numeric($jg) ? (int) $jg : null,
                'schicksal'   => array_values(array_filter(array_map($text, is_array($f['schicksal'] ?? null) ? $f['schicksal'] : []))),
            ],
            'unsicher'         => array_values(array_filter(array_map($text, is_array($e['unsicher'] ?? null) ? $e['unsicher'] : []))),
            // Stolperschwellen: Typ, Vorschlag für die Bezeichnung und genannte Personen
            'typ'                => in_array($e['typ'] ?? null, ['stein', 'schwelle'], true) ? $e['typ'] : null,
            'bezeichnung'        => $text($e['bezeichnung'] ?? null),
            'personen_vorschlag' => array_values(array_filter(array_map(function ($p) use ($text) {
                if (!is_array($p) || $text($p['nachname'] ?? null) === null) {
                    return null;
                }
                $jg = $p['jahrgang'] ?? null;
                return [
                    'titel'       => $text($p['titel'] ?? null),
                    'vorname'     => $text($p['vorname'] ?? null),
                    'nachname'    => $text($p['nachname']),
                    'geburtsname' => $text($p['geburtsname'] ?? null),
                    'jahrgang'    => is_numeric($jg) ? (int) $jg : null,
                ];
            }, is_array($e['personen_vorschlag'] ?? null) ? $e['personen_vorschlag'] : []))),
            'bestand_stein_id' => isset($e['bestand_stein_id']) && is_numeric($e['bestand_stein_id']) ? (int) $e['bestand_stein_id'] : null,
            'importiert_am'    => date('c'),
        ];
    }

    private function leerAlsNull(mixed $wert): ?string
    {
        $wert = trim((string) $wert);
        return $wert !== '' ? $wert : null;
    }

    /** @return list<array{0: float, 1: float}> */
    private function eckenPruefen(mixed $ecken, int $index): array
    {
        if (!is_array($ecken) || count($ecken) !== 4) {
            Response::error('Jeder Zuschnitt braucht genau 4 Ecken (Eintrag ' . ($index + 1) . ').', 422);
        }
        $ergebnis = [];
        foreach ($ecken as $p) {
            if (!is_array($p) || count($p) !== 2 || !is_numeric($p[0]) || !is_numeric($p[1])) {
                Response::error('Ungültige Eckkoordinate (Eintrag ' . ($index + 1) . ').', 422);
            }
            $ergebnis[] = [round((float) $p[0], 1), round((float) $p[1], 1)];
        }
        return $ergebnis;
    }

    private function bildSpeichern(array $datei, int $fotoId): string
    {
        try {
            $info = $this->dateiService->save($datei);
        } catch (\InvalidArgumentException $e) {
            Logger::get()->warning('Zuschnitt abgelehnt', ['foto_id' => $fotoId, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            Logger::get()->error('Zuschnitt konnte nicht gespeichert werden', ['foto_id' => $fotoId, 'fehler' => $e->getMessage()]);
            Response::error($e->getMessage(), 500);
        }
        if ($info['typ'] !== 'foto') {
            $this->dateiService->delete($info['dateipfad']);
            Response::error('Zuschnitte müssen Bilddateien sein.', 422);
        }
        return $info['dateipfad'];
    }

    private function fotoOder404(int $id): array
    {
        $foto = $this->fotoRepo->findById($id);
        if ($foto === null) {
            Response::error('Foto nicht gefunden.', 404);
        }
        return $foto;
    }
}
