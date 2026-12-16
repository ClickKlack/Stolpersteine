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
            'foto'       => $foto,
            'verlegeort' => $ort,
            'zuschnitte' => $this->repo->findByFoto((int) $foto['id']),
            'bestand'    => $this->repo->bestandFuerVerlegeort((int) $foto['verlegeort_id']),
        ];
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
        foreach ($this->fotoRepo->findByVerlegeort($ortId) as $f) {
            // Ohne Datei und ohne Commons-Link gibt es nichts zu bearbeiten
            if (empty($f['foto_pfad']) && empty($f['wikimedia_commons'])) {
                continue;
            }
            $fotos[] = [
                'id'                => (int) $f['id'],
                'typ'               => $f['typ'],
                'beschreibung'      => $f['beschreibung'],
                'hauptbild'         => (bool) $f['hauptbild'],
                'reihenfolge'       => (int) $f['reihenfolge'],
                'foto_pfad'         => $f['foto_pfad'],
                'wikimedia_commons' => $f['wikimedia_commons'],
                'zuschnitte'        => $anzahl[(int) $f['id']]['gesamt'] ?? 0,
                'zugeordnet'        => $anzahl[(int) $f['id']]['zugeordnet'] ?? 0,
            ];
        }
        // Steinfotos zuerst, sonst Reihenfolge der Galerie (stabil sortieren)
        usort($fotos, fn($a, $b) => [$a['typ'] !== 'steine', $a['hauptbild'] ? 0 : 1, $a['reihenfolge'], $a['id']]
                                   <=> [$b['typ'] !== 'steine', $b['hauptbild'] ? 0 : 1, $b['reihenfolge'], $b['id']]);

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
    // Lädt ein nur auf Commons liegendes Foto als lokale Datei herunter (für die Extraktion)
    public function arbeitskopie(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);

        if (!empty($alt['foto_pfad'])) {
            Response::success($alt);
        }
        if (empty($alt['wikimedia_commons'])) {
            Response::error('Kein Commons-Link vorhanden.', 422);
        }

        try {
            $import = $this->fotoService->commonsImport($alt['wikimedia_commons']);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $daten = ['foto_pfad' => $import['foto_pfad'], 'hash' => $import['hash']];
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

        Response::success($neu);
    }

    // POST /verlegeort-fotos/{id}/zuschnitte  (multipart)
    //   zuschnitte = JSON [{ id: int|null, ecken: [[x,y]×4], reihenfolge: int, datei: "<Feldname>"|null }]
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
            $eintraege[] = [
                'id'          => $zid,
                'ecken'       => $ecken,
                'reihenfolge' => (int) ($eintrag['reihenfolge'] ?? $i + 1),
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
                $behalten[] = $this->repo->create($fotoId, $pfad, $e['ecken'], $e['reihenfolge'], $user['benutzername']);
                $neuAngelegt++;
                continue;
            }

            $alt = $vorhanden[$e['id']];
            $this->repo->update($e['id'], $e['ecken'], $e['reihenfolge'], $pfad, $user['benutzername']);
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
        Logger::get()->info('Zuschnitte gespeichert', [
            'foto_id' => $fotoId, 'neu' => $neuAngelegt, 'datei_geaendert' => $geaendert,
            'geloescht' => $geloescht, 'gesamt' => count($behalten), 'von' => $user['benutzername'],
        ]);

        Response::success($this->repo->findByFoto($fotoId));
    }

    // GET /verlegeort-fotos/{id}/zuschnitte.zip
    // Einzelbilder + manifest.json (inkl. Bestandssteine) für den Inschrift-Skill
    public function zip(array $params): void
    {
        Auth::required();
        $foto       = $this->fotoOder404($this->intParam($params, 'id'));
        $zuschnitte = $this->repo->findByFoto((int) $foto['id']);

        if ($zuschnitte === []) {
            Response::error('Noch keine Zuschnitte gespeichert.', 422);
        }

        $ort     = $this->ortRepo->findById((int) $foto['verlegeort_id']);
        $bestand = $this->repo->bestandFuerVerlegeort((int) $foto['verlegeort_id']);

        $tmp = tempnam(sys_get_temp_dir(), 'zuschnitte_');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            Logger::get()->error('ZIP konnte nicht angelegt werden', ['foto_id' => $foto['id']]);
            Response::error('ZIP konnte nicht erstellt werden.', 500);
        }

        $eintraege = [];
        foreach ($zuschnitte as $z) {
            $datei = 'z' . $z['id'] . '.jpg';
            $pfad  = $this->dateiService->fullPath($z['dateipfad']);
            if (!is_file($pfad)) {
                Logger::get()->warning('Zuschnitt-Datei fehlt', ['zuschnitt_id' => $z['id'], 'pfad' => $z['dateipfad']]);
                continue;
            }
            $zip->addFile($pfad, $datei);
            $eintraege[] = [
                'zuschnitt_id'    => (int) $z['id'],
                'datei'           => $datei,
                'reihenfolge'     => (int) $z['reihenfolge'],
                'stolperstein_id' => $z['stolperstein_id'] !== null ? (int) $z['stolperstein_id'] : null,
            ];
        }

        $manifest = [
            'format'             => 'stolpersteine-zuschnitte/1',
            'erstellt_am'        => date('c'),
            'instanz'            => InstanzService::kennung(),
            'verlegeort_foto_id' => (int) $foto['id'],
            'verlegeort'         => [
                'id'         => (int) $ort['id'],
                'adresse'    => trim(($ort['strasse_aktuell'] ?? '') . ' ' . ($ort['hausnummer_aktuell'] ?? '')),
                'stadtteil'  => $ort['stadtteil'] ?? null,
                'stadt'      => $ort['stadt'] ?? null,
                'hinweis'    => $ort['beschreibung'] ?? null,
            ],
            'zuschnitte'         => $eintraege,
            'bestand'            => $bestand,
            'ausgabe'            => 'inschriften.json im Format stolpersteine-inschriften/1',
        ];
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->close();

        Logger::get()->info('Zuschnitt-ZIP erstellt', ['foto_id' => $foto['id'], 'zuschnitte' => count($eintraege), 'bestand' => count($bestand)]);

        $name = 'zuschnitte_foto' . $foto['id'] . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        unlink($tmp);
        exit;
    }

    // POST /verlegeort-fotos/{id}/inschriften  (JSON = Inhalt von inschriften.json aus dem Skill)
    public function inschriftenImport(array $params): void
    {
        $user   = Auth::required();
        $fotoId = $this->intParam($params, 'id');
        $this->fotoOder404($fotoId);
        $body = $this->jsonBody();

        if (($body['format'] ?? '') !== 'stolpersteine-inschriften/1') {
            Response::error('Unbekanntes Dateiformat – erwartet wird inschriften.json aus dem Skill stolperstein-inschrift.', 422);
        }
        // Stammt die Datei aus diesem System? (IDs können in lokal und Produktion zufällig gleich sein)
        $hinweise = [];
        $herkunft = $body['instanz'] ?? null;
        if (is_array($herkunft) && !empty($herkunft['id'])) {
            if ((string) $herkunft['id'] !== InstanzService::id()) {
                Logger::get()->warning('Inschriften-Import aus fremder Instanz abgelehnt', ['foto_id' => $fotoId, 'herkunft' => $herkunft, 'von' => $user['benutzername']]);
                Response::error('Die Datei stammt aus einem anderen System („' . ($herkunft['name'] ?? '?') . '“), nicht aus diesem („'
                    . InstanzService::name() . '“). Bitte das ZIP hier herunterladen und den Skill erneut ausführen.', 422);
            }
        } else {
            $hinweise[] = 'Die Datei enthält keine Systemkennung (ältere Skill-Version) – Herkunft nicht geprüft.';
        }
        if ((int) ($body['verlegeort_foto_id'] ?? 0) !== $fotoId) {
            Response::error('Die Datei gehört zu Foto ' . (int) ($body['verlegeort_foto_id'] ?? 0) . ', nicht zu diesem Foto (' . $fotoId . ').', 422);
        }
        if (!is_array($body['zuschnitte'] ?? null)) {
            Response::error('zuschnitte fehlt.', 422);
        }

        $vorhanden = [];
        foreach ($this->repo->findByFoto($fotoId) as $z) {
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

        Logger::get()->info('Inschriften importiert', ['foto_id' => $fotoId, 'importiert' => $importiert, 'hinweise' => count($hinweise), 'von' => $user['benutzername']]);
        Response::success(['importiert' => $importiert, 'hinweise' => $hinweise] + $this->zuordnungsDaten($fotoId));
    }

    // GET /verlegeort-fotos/{id}/zuordnung
    public function zuordnung(array $params): void
    {
        Auth::required();
        $fotoId = $this->intParam($params, 'id');
        $this->fotoOder404($fotoId);
        Response::success($this->zuordnungsDaten($fotoId));
    }

    // POST /verlegeort-fotos/{id}/zuordnen
    // { eintraege: [{ zuschnitt_id, aktion: bestand|person|neu|ueberspringen, stein_id, person_id,
    //                 foto: bool, inschrift: bool, inschrift_text, person: {titel, vorname, nachname, geburtsname, jahrgang},
    //                 pos_x, pos_y }] }
    public function zuordnen(array $params): void
    {
        $user   = Auth::required();
        $fotoId = $this->intParam($params, 'id');
        $foto   = $this->fotoOder404($fotoId);
        $ortId  = (int) $foto['verlegeort_id'];
        $eintraege = $this->jsonBody()['eintraege'] ?? null;
        if (!is_array($eintraege)) {
            Response::error('eintraege fehlt.', 422);
        }

        $zuschnitte = [];
        foreach ($this->repo->findByFoto($fotoId) as $z) {
            $zuschnitte[(int) $z['id']] = $z;
        }
        $bestand = [];
        foreach ($this->repo->bestandFuerVerlegeort($ortId) as $b) {
            $bestand[(int) $b['stein_id']] = $b;
        }
        $personRepo = new PersonRepository();
        $steinRepo  = new StolpersteinRepository();

        // --- Prüfen, bevor irgendetwas geschrieben wird ---
        $plan = [];
        $steineVergeben = [];
        foreach ($eintraege as $i => $e) {
            $nr     = 'Eintrag ' . ($i + 1);
            $zid    = (int) ($e['zuschnitt_id'] ?? 0);
            $aktion = (string) ($e['aktion'] ?? '');
            if (!isset($zuschnitte[$zid])) {
                Response::error("$nr: Zuschnitt $zid gehört nicht zu diesem Foto.", 422);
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
                    if (isset($steineVergeben[$steinId])) {
                        Response::error("$nr: Stein $steinId ist mehreren Zuschnitten zugeordnet.", 422);
                    }
                    $steineVergeben[$steinId] = true;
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

        $lizenz = $this->lizenzVomFoto($foto);

        $pdo          = Database::connection();
        $kopien       = [];   // bei Fehler wieder löschen
        $altDateien   = [];   // nach Erfolg löschen (ersetzte Stein-Fotos)
        $indexUpdate  = [];
        $zaehler      = ['bestand' => 0, 'foto' => 0, 'inschrift' => 0, 'person' => 0, 'neu' => 0];
        $log          = [];

        $pdo->beginTransaction();
        try {
            foreach ($plan as $e) {
                $z        = $e['_zuschnitt'];
                $aktion   = $e['aktion'];
                $text     = trim((string) ($e['inschrift_text'] ?? ''));
                $text     = $text !== '' ? $text : null;
                $fotoNeu  = null;
                $name     = 'stein';

                if ($aktion === 'bestand') {
                    $steinId = (int) $e['stein_id'];
                    $alt     = $steinRepo->findById($steinId);
                    $name    = trim(($alt['vorname'] ?? '') . '_' . ($alt['nachname'] ?? '')) ?: 'stein';
                    if (!empty($e['foto'])) {
                        $fotoNeu  = $this->fotoService->dateiKopieren($z['dateipfad'], 'Stolperstein_' . $name);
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
                    $zaehler['bestand']++;
                    $log[] = ['zuschnitt' => $z['id'], 'bestand' => $steinId];
                    continue;
                }

                // Person: vorhandene oder neue
                if ($aktion === 'person') {
                    $personId = (int) $e['person_id'];
                    $person   = $personRepo->findById($personId);
                    $zaehler['person']++;
                } else {
                    $p   = $e['person'] ?? [];
                    $jg  = isset($p['jahrgang']) && preg_match('/^\d{4}$/', (string) $p['jahrgang']) ? (int) $p['jahrgang'] : null;
                    $personId = $personRepo->create([
                        'titel'                    => $this->leerAlsNull($p['titel'] ?? null),
                        'vorname'                  => $this->leerAlsNull($p['vorname'] ?? null),
                        'nachname'                 => trim((string) $p['nachname']),
                        'geburtsname'              => $this->leerAlsNull($p['geburtsname'] ?? null),
                        'geburtsdatum'             => $jg !== null ? sprintf('%04d-01-01', $jg) : null,
                        'geburtsdatum_genauigkeit' => $jg !== null ? 'jahr' : null,
                        'status'                   => 'validierung',
                    ], $user['benutzername']);
                    $person = $personRepo->findById($personId);
                    AuditRepository::log($user['benutzername'], 'INSERT', 'personen', $personId, null, $person);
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
                $log[] = ['zuschnitt' => $z['id'], 'stein_neu' => $steinId, 'person' => $personId, 'person_neu' => $aktion === 'neu'];
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            foreach ($kopien as $pfad) {
                $this->dateiService->delete($pfad);
            }
            Logger::get()->error('Zuordnung fehlgeschlagen', ['foto_id' => $fotoId, 'fehler' => $e->getMessage()]);
            Response::error('Zuordnung fehlgeschlagen: ' . $e->getMessage(), $e instanceof FotoException ? ($e->getCode() ?: 500) : 500);
        }

        foreach ($altDateien as $pfad) {
            $this->dateiService->delete($pfad);
        }
        $suchindex = new SuchindexService();
        foreach (array_keys($indexUpdate) as $steinId) {
            $suchindex->update($steinId);
        }

        Logger::get()->info('Zuschnitte zugeordnet', ['foto_id' => $fotoId, 'zaehler' => $zaehler, 'details' => $log, 'von' => $user['benutzername']]);
        Response::success(['zaehler' => $zaehler] + $this->zuordnungsDaten($fotoId));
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
        Response::success($this->zuordnungsDaten($fotoId));
    }

    // --- Hilfsmethoden ---

    /** Lizenz und Aufnahmedatum eines Zuschnitts = die des Ausgangsfotos */
    private function lizenzVomFoto(array $foto): array
    {
        $lizenz = !empty($foto['foto_eigenes'])
            ? ['foto_eigenes' => 1, 'foto_lizenz_autor' => null, 'foto_lizenz_name' => null, 'foto_lizenz_url' => null]
            : ['foto_eigenes' => 0, 'foto_lizenz_autor' => $foto['foto_lizenz_autor'], 'foto_lizenz_name' => $foto['foto_lizenz_name'], 'foto_lizenz_url' => $foto['foto_lizenz_url']];
        $lizenz['foto_aufnahme_datum'] = $foto['aufnahme_datum'] ?? null;
        return $lizenz;
    }

    /** Zuschnitte mit Erkennung, Bestand und Vorschläge für die Zuordnungsansicht */
    private function zuordnungsDaten(int $fotoId): array
    {
        $foto       = $this->fotoRepo->findById($fotoId);
        $zuschnitte = $this->repo->findByFoto($fotoId);
        $bestand    = $this->repo->bestandFuerVerlegeort((int) $foto['verlegeort_id']);
        $vorschlaege = (new ZuordnungService())->vorschlaege($zuschnitte, $bestand, (int) $foto['verlegeort_id']);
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
