<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Service\DateiService;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;

class FotoHandler extends BaseHandler
{
    private StolpersteinRepository $repo;
    private DateiService $dateiService;
    private FotoService $fotoService;

    public function __construct()
    {
        $this->repo         = new StolpersteinRepository();
        $this->dateiService = new DateiService();
        $this->fotoService  = new FotoService();
    }

    // POST /stolpersteine/{id}/foto/upload
    // Alle eingeloggten Nutzer dürfen hochladen
    public function upload(array $params): void
    {
        $user  = Auth::required();
        $id    = $this->intParam($params, 'id');
        $stein = $this->steinOder404($id);

        if (empty($_FILES['foto'])) {
            Response::error('Keine Datei übermittelt.', 422);
        }

        try {
            $dateiInfo = $this->dateiService->save($_FILES['foto']);
        } catch (\InvalidArgumentException $e) {
            Logger::get()->warning('Foto-Upload abgelehnt', ['stein_id' => $id, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            Logger::get()->error('Foto-Upload fehlgeschlagen', ['stein_id' => $id, 'fehler' => $e->getMessage()]);
            Response::error($e->getMessage(), 500);
        }

        // Altes lokales Foto löschen
        if (!empty($stein['foto_pfad'])) {
            $this->dateiService->delete($stein['foto_pfad']);
        }

        // Aufnahmedatum jetzt sichern: Drehen/Zuschneiden kodiert das Bild neu, dann ist EXIF weg
        $exif = $this->fotoService->exifLesen($dateiInfo['dateipfad']);

        $this->repo->updateFoto($id, [
            'foto_pfad'           => $dateiInfo['dateipfad'],
            'foto_eigenes'        => (int) ($_POST['foto_eigenes'] ?? 0),
            'foto_aufnahme_datum' => $exif['aufnahme_datum'],
            'foto_lizenz_autor' => null,
            'foto_lizenz_name'  => null,
            'foto_lizenz_url'   => null,
        ], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $id, $stein, $neu);
        Logger::get()->info('Foto für Stolperstein hochgeladen', [
            'stein_id' => $id, 'pfad' => $dateiInfo['dateipfad'], 'eigenes' => (int) ($_POST['foto_eigenes'] ?? 0),
            'aufnahme_datum' => $exif['aufnahme_datum'], 'von' => $user['benutzername'],
        ]);

        Response::success($neu);
    }

    // POST /stolpersteine/{id}/foto/commons-import
    // Nur Admins
    public function commonsImport(array $params): void
    {
        $user  = Auth::requireAdmin();
        $id    = $this->intParam($params, 'id');
        $stein = $this->steinOder404($id);

        $body      = $this->jsonBody();
        $dateiname = $this->fotoService->parseCommonsDateiname($body['commons_datei'] ?? '');

        if ($dateiname === '') {
            Response::error('commons_datei ist erforderlich.', 422);
        }

        try {
            $import = $this->fotoService->commonsImport($dateiname);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        // Altes lokales Foto löschen
        if (!empty($stein['foto_pfad'])) {
            $this->dateiService->delete($stein['foto_pfad']);
        }

        $this->repo->updateFoto($id, [
            'foto_pfad'         => $import['foto_pfad'],
            'wikimedia_commons' => $import['wikimedia_commons'],
            'commons_sha1'      => $import['commons_sha1'],
            'foto_lizenz_autor' => $import['foto_lizenz_autor'],
            'foto_lizenz_name'  => $import['foto_lizenz_name'],
            'foto_lizenz_url'   => $import['foto_lizenz_url'],
            'foto_eigenes'      => $import['foto_eigenes'],
            'foto_aufnahme_datum' => $this->fotoService->exifLesen($import['foto_pfad'])['aufnahme_datum'],
        ], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $id, $stein, $neu);
        Logger::get()->info('Commons-Foto für Stolperstein importiert', ['stein_id' => $id, 'datei' => $dateiname, 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // DELETE /stolpersteine/{id}/foto
    // Alle eingeloggten Nutzer
    public function delete(array $params): void
    {
        $user  = Auth::required();
        $id    = $this->intParam($params, 'id');
        $stein = $this->steinOder404($id);

        if (!empty($stein['foto_pfad'])) {
            $this->dateiService->delete($stein['foto_pfad']);
        }

        $this->repo->updateFoto($id, [
            'foto_pfad'         => null,
            'foto_aufnahme_datum' => null,
            'foto_lizenz_autor' => null,
            'foto_lizenz_name'  => null,
            'foto_lizenz_url'   => null,
            // wikimedia_commons und foto_eigenes bleiben erhalten
        ], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $id, $stein, $neu);
        Logger::get()->warning('Foto von Stolperstein entfernt', ['stein_id' => $id, 'pfad' => $stein['foto_pfad'] ?? null, 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // POST /stolpersteine/{id}/foto/drehen  (JSON: grad = 90 | 180 | 270, im Uhrzeigersinn)
    public function drehen(array $params): void
    {
        $user  = Auth::required();
        $id    = $this->intParam($params, 'id');
        $stein = $this->steinOder404($id);
        $grad  = (int) ($this->jsonBody()['grad'] ?? 0);

        if (empty($stein['foto_pfad'])) {
            Response::error('Kein lokales Foto vorhanden.', 422);
        }

        try {
            $ergebnis = $this->fotoService->drehen($stein['foto_pfad'], $grad);
        } catch (FotoException $e) {
            Logger::get()->warning('Stein-Foto nicht gedreht', ['stein_id' => $id, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $this->repo->updateFoto($id, ['foto_pfad' => $ergebnis['dateipfad']], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $id, $stein, $neu);
        Logger::get()->info('Stein-Foto gedreht', ['stein_id' => $id, 'grad' => $grad, 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // POST /stolpersteine/{id}/foto/zuschneiden  (JSON: x, y, breite, hoehe – Anteile 0–1 der angezeigten Ausrichtung)
    public function zuschneiden(array $params): void
    {
        $user  = Auth::required();
        $id    = $this->intParam($params, 'id');
        $stein = $this->steinOder404($id);
        $body  = $this->jsonBody();

        if (empty($stein['foto_pfad'])) {
            Response::error('Kein lokales Foto vorhanden.', 422);
        }

        try {
            $ergebnis = $this->fotoService->zuschneiden(
                $stein['foto_pfad'],
                (float) ($body['x'] ?? -1), (float) ($body['y'] ?? -1),
                (float) ($body['breite'] ?? -1), (float) ($body['hoehe'] ?? -1)
            );
        } catch (FotoException $e) {
            Logger::get()->warning('Stein-Foto nicht zugeschnitten', ['stein_id' => $id, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $this->repo->updateFoto($id, ['foto_pfad' => $ergebnis['dateipfad']], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $id, $stein, $neu);
        Logger::get()->info('Stein-Foto zugeschnitten', [
            'stein_id' => $id, 'groesse' => $ergebnis['breite'] . '×' . $ergebnis['hoehe'],
            'vorher' => $ergebnis['alt_breite'] . '×' . $ergebnis['alt_hoehe'], 'von' => $user['benutzername'],
        ]);

        Response::success($neu);
    }

    // GET /stolpersteine/{id}/foto/vergleich
    public function vergleich(array $params): void
    {
        Auth::required();
        $id    = $this->intParam($params, 'id');
        $stein = $this->steinOder404($id);

        if (empty($stein['wikimedia_commons'])) {
            Response::error('Kein Commons-Link vorhanden.', 422);
        }

        try {
            Response::success($this->fotoService->vergleich($stein['foto_pfad'] ?? null, $stein['wikimedia_commons']));
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    // --- Hilfsmethoden ---

    private function steinOder404(int $id): array
    {
        $stein = $this->repo->findById($id);
        if ($stein === null) {
            Response::error('Stolperstein nicht gefunden.', 404);
        }
        return $stein;
    }
}
