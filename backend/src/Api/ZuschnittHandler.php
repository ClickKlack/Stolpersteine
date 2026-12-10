<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Repository\ZuschnittRepository;
use Stolpersteine\Service\DateiService;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;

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

    // --- Hilfsmethoden ---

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
