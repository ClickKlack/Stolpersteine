<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Service\DateiService;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;

/**
 * Fotos am Verlegeort (mehrere je Ort). Ein Foto liegt lokal, nur auf Commons oder beides –
 * analog zum Foto am Stolperstein.
 */
class VerlegeortFotoHandler extends BaseHandler
{
    private VerlegeortFotoRepository $repo;
    private VerlegeortRepository $ortRepo;
    private DateiService $dateiService;
    private FotoService $fotoService;

    public function __construct()
    {
        $this->repo         = new VerlegeortFotoRepository();
        $this->ortRepo      = new VerlegeortRepository();
        $this->dateiService = new DateiService();
        $this->fotoService  = new FotoService();
    }

    // GET /verlegeorte/{id}/fotos
    public function index(array $params): void
    {
        Auth::required();
        $ortId = $this->intParam($params, 'id');
        $this->ortOder404($ortId);

        $fotos = $this->repo->findByVerlegeort($ortId);
        Logger::get()->debug('Verlegeort-Fotos abgerufen', ['verlegeort_id' => $ortId, 'anzahl' => count($fotos)]);
        Response::success($fotos);
    }

    // POST /verlegeorte/{id}/fotos  (multipart: foto, typ, beschreibung, foto_eigenes, commons_datei)
    // Neues Foto mit lokaler Datei; optional gleich mit Commons-Link
    public function upload(array $params): void
    {
        $user  = Auth::required();
        $ortId = $this->intParam($params, 'id');
        $this->ortOder404($ortId);

        if (empty($_FILES['foto'])) {
            Response::error('Keine Datei übermittelt.', 422);
        }

        $datei = $this->bildSpeichern($_FILES['foto'], $ortId);
        $exif  = $this->fotoService->exifLesen($datei['dateipfad']);

        $daten = $this->metadatenAusEingabe($_POST) + [
            'foto_pfad'      => $datei['dateipfad'],
            'hash'           => $datei['hash'],
            'reihenfolge'    => $this->repo->naechsteReihenfolge($ortId),
            'hauptbild'      => $this->repo->hatHauptbild($ortId) ? 0 : 1,
            'aufnahme_datum' => $exif['aufnahme_datum'],
            'lat'            => $exif['lat'],
            'lon'            => $exif['lon'],
        ];
        $commons = $this->fotoService->parseCommonsDateiname((string) ($_POST['commons_datei'] ?? ''));
        if ($commons !== '') {
            $daten['wikimedia_commons'] = $commons;
        }

        $id  = $this->repo->create($ortId, $daten, $user['benutzername']);
        $neu = $this->repo->findById($id);

        AuditRepository::log($user['benutzername'], 'INSERT', 'verlegeort_fotos', $id, null, $neu);
        Logger::get()->info('Verlegeort-Foto hochgeladen', [
            'id' => $id, 'verlegeort_id' => $ortId, 'pfad' => $datei['dateipfad'],
            'exif_gps' => $exif['lat'] !== null, 'von' => $user['benutzername'],
        ]);

        Response::created($neu);
    }

    // POST /verlegeorte/{id}/fotos/commons  (JSON: commons_datei, typ, beschreibung, herunterladen)
    // Neues Foto aus Commons – nur verlinkt oder (Admin) zusätzlich lokal heruntergeladen
    public function createCommons(array $params): void
    {
        $user  = Auth::required();
        $ortId = $this->intParam($params, 'id');
        $this->ortOder404($ortId);

        $body      = $this->jsonBody();
        $dateiname = $this->fotoService->parseCommonsDateiname((string) ($body['commons_datei'] ?? ''));
        if ($dateiname === '') {
            Response::error('commons_datei ist erforderlich.', 422);
        }

        $herunterladen = !empty($body['herunterladen']);
        if ($herunterladen && ($user['rolle'] ?? '') !== 'admin') {
            Response::error('Nur Admins dürfen Bilder von Commons herunterladen.', 403);
        }

        try {
            if ($herunterladen) {
                $import = $this->fotoService->commonsImport($dateiname);
                $exif   = $this->fotoService->exifLesen($import['foto_pfad']);
            } else {
                // Nur verlinken: Lizenzdaten holen, existiert die Datei überhaupt?
                $info   = $this->fotoService->fetchCommonsInfo($dateiname);
                $import = ['wikimedia_commons' => $dateiname] + $this->fotoService->lizenzFelder($info);
                $exif = ['aufnahme_datum' => null, 'lat' => null, 'lon' => null];
            }
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $daten = $this->metadatenAusEingabe($body) + $import + $exif + [
            'reihenfolge' => $this->repo->naechsteReihenfolge($ortId),
            'hauptbild'   => $this->repo->hatHauptbild($ortId) ? 0 : 1,
        ];
        // foto_eigenes kommt aus $import: eigenes Commons-Konto → eigenes Foto
        $daten['foto_eigenes'] = $import['foto_eigenes'];

        $id  = $this->repo->create($ortId, $daten, $user['benutzername']);
        $neu = $this->repo->findById($id);

        AuditRepository::log($user['benutzername'], 'INSERT', 'verlegeort_fotos', $id, null, $neu);
        Logger::get()->info('Verlegeort-Foto aus Commons angelegt', [
            'id' => $id, 'verlegeort_id' => $ortId, 'datei' => $dateiname,
            'heruntergeladen' => $herunterladen, 'von' => $user['benutzername'],
        ]);

        Response::created($neu);
    }

    // PUT /verlegeort-fotos/{id}  (JSON: typ, beschreibung, reihenfolge, foto_eigenes, wikimedia_commons, hauptbild)
    public function update(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);
        $body = $this->jsonBody();

        $daten = $this->metadatenAusEingabe($body);
        if (array_key_exists('reihenfolge', $body)) {
            $daten['reihenfolge'] = (int) $body['reihenfolge'];
        }

        if (array_key_exists('wikimedia_commons', $body)) {
            $commons = $this->fotoService->parseCommonsDateiname((string) ($body['wikimedia_commons'] ?? ''));
            if ($commons === '' && empty($alt['foto_pfad'])) {
                Response::error('Ohne lokale Datei muss ein Commons-Link gesetzt bleiben.', 422);
            }
            if ($commons !== ($alt['wikimedia_commons'] ?? '')) {
                $daten['wikimedia_commons'] = $commons !== '' ? $commons : null;
                // Lizenzdaten gehören zur alten Commons-Datei – bei eigenem Foto ohnehin leer
                if ($commons === '' || empty($alt['foto_pfad'])) {
                    $daten += ['foto_lizenz_autor' => null, 'foto_lizenz_name' => null, 'foto_lizenz_url' => null];
                }
            }
        }

        if ($daten !== []) {
            $this->repo->update($id, $daten, $user['benutzername']);
        }
        if (!empty($body['hauptbild'])) {
            $this->repo->setHauptbild((int) $alt['verlegeort_id'], $id, $user['benutzername']);
        }

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->info('Verlegeort-Foto geändert', ['id' => $id, 'felder' => array_keys($daten), 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // POST /verlegeort-fotos/{id}/upload  (multipart: foto)
    // Lokale Datei setzen oder ersetzen (z. B. für ein bisher nur auf Commons liegendes Foto)
    public function dateiHochladen(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);

        if (empty($_FILES['foto'])) {
            Response::error('Keine Datei übermittelt.', 422);
        }

        $datei = $this->bildSpeichern($_FILES['foto'], (int) $alt['verlegeort_id']);
        $exif  = $this->fotoService->exifLesen($datei['dateipfad']);

        $hinweis = $this->zuschnitteAnpassen($id, $alt['foto_pfad'] ?? null, $datei['dateipfad']);
        if (!empty($alt['foto_pfad'])) {
            $this->dateiService->delete($alt['foto_pfad']);
        }

        $this->repo->update($id, [
            'foto_pfad'      => $datei['dateipfad'],
            'hash'           => $datei['hash'],
            'aufnahme_datum' => $exif['aufnahme_datum'] ?? $alt['aufnahme_datum'],
            'lat'            => $exif['lat'] ?? $alt['lat'],
            'lon'            => $exif['lon'] ?? $alt['lon'],
        ], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->info('Datei für Verlegeort-Foto hochgeladen', ['id' => $id, 'pfad' => $datei['dateipfad'], 'von' => $user['benutzername']]);

        Response::success($neu + ['hinweis' => $hinweis]);
    }

    // POST /verlegeort-fotos/{id}/commons-import  (nur Admins)
    // Lädt das verlinkte Commons-Bild herunter und übernimmt die Lizenzdaten
    public function commonsImport(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);

        if (empty($alt['wikimedia_commons'])) {
            Response::error('Kein Commons-Link vorhanden.', 422);
        }

        try {
            $import = $this->fotoService->commonsImport($alt['wikimedia_commons']);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $hinweis = $this->zuschnitteAnpassen($id, $alt['foto_pfad'] ?? null, $import['foto_pfad']);
        if (!empty($alt['foto_pfad'])) {
            $this->dateiService->delete($alt['foto_pfad']);
        }

        $exif = $this->fotoService->exifLesen($import['foto_pfad']);
        $this->repo->update($id, $import + [
            'aufnahme_datum' => $exif['aufnahme_datum'] ?? $alt['aufnahme_datum'],
            'lat'            => $exif['lat'] ?? $alt['lat'],
            'lon'            => $exif['lon'] ?? $alt['lon'],
        ], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->info('Commons-Bild für Verlegeort-Foto importiert', ['id' => $id, 'datei' => $alt['wikimedia_commons'], 'von' => $user['benutzername']]);

        Response::success($neu + ['hinweis' => $hinweis]);
    }

    // POST /verlegeort-fotos/{id}/drehen  (JSON: grad = 90 | 180 | 270, im Uhrzeigersinn)
    public function drehen(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);
        $grad = (int) ($this->jsonBody()['grad'] ?? 0);

        if (empty($alt['foto_pfad'])) {
            Response::error('Nur Fotos mit lokaler Datei können gedreht werden.', 422);
        }

        try {
            $ergebnis = $this->fotoService->drehen($alt['foto_pfad'], $grad);
        } catch (FotoException $e) {
            Logger::get()->warning('Verlegeort-Foto nicht gedreht', ['id' => $id, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $this->repo->update($id, [
            'foto_pfad' => $ergebnis['dateipfad'],
            'hash'      => $ergebnis['hash'],
        ], $user['benutzername']);

        // Bereits gespeicherte Zuschnitt-Ecken in die neue Ausrichtung umrechnen
        $zuschnitte = $this->repo->zuschnittEckenUmrechnen($id, fn(float $x, float $y) => FotoService::punktDrehen(
            $x, $y, $grad, $ergebnis['alt_breite'], $ergebnis['alt_hoehe']
        ));

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->info('Verlegeort-Foto gedreht', ['id' => $id, 'grad' => $grad, 'zuschnitte' => $zuschnitte, 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // POST /verlegeort-fotos/{id}/zuschneiden  (JSON: x, y, breite, hoehe – Anteile 0–1 der angezeigten Ausrichtung)
    public function zuschneiden(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);
        $body = $this->jsonBody();

        if (empty($alt['foto_pfad'])) {
            Response::error('Nur Fotos mit lokaler Datei können zugeschnitten werden.', 422);
        }

        try {
            $ergebnis = $this->fotoService->zuschneiden(
                $alt['foto_pfad'],
                (float) ($body['x'] ?? -1), (float) ($body['y'] ?? -1),
                (float) ($body['breite'] ?? -1), (float) ($body['hoehe'] ?? -1)
            );
        } catch (FotoException $e) {
            Logger::get()->warning('Verlegeort-Foto nicht zugeschnitten', ['id' => $id, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }

        $this->repo->update($id, [
            'foto_pfad' => $ergebnis['dateipfad'],
            'hash'      => $ergebnis['hash'],
        ], $user['benutzername']);

        // Bereits gespeicherte Zuschnitt-Ecken (Stein-Extraktion) um den Ausschnitt verschieben
        $dx = $ergebnis['versatz_x'];
        $dy = $ergebnis['versatz_y'];
        $zuschnitte = $this->repo->zuschnittEckenUmrechnen($id, fn(float $x, float $y) => [$x - $dx, $y - $dy]);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->info('Verlegeort-Foto zugeschnitten', [
            'id' => $id, 'groesse' => $ergebnis['breite'] . '×' . $ergebnis['hoehe'],
            'vorher' => $ergebnis['alt_breite'] . '×' . $ergebnis['alt_hoehe'],
            'zuschnitte' => $zuschnitte, 'von' => $user['benutzername'],
        ]);

        Response::success($neu);
    }

    // GET /verlegeort-fotos/{id}/vergleich
    public function vergleich(array $params): void
    {
        Auth::required();
        $id    = $this->intParam($params, 'id');
        $foto  = $this->fotoOder404($id);

        if (empty($foto['wikimedia_commons'])) {
            Response::error('Kein Commons-Link vorhanden.', 422);
        }

        try {
            Response::success($this->fotoService->vergleich($foto['foto_pfad'] ?? null, $foto['wikimedia_commons']));
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    // DELETE /verlegeort-fotos/{id}/datei
    // Nur die lokale Datei entfernen – das Foto bleibt als Commons-Verweis bestehen
    public function dateiLoeschen(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);

        if (empty($alt['wikimedia_commons'])) {
            Response::error('Ohne Commons-Link würde das Foto leer – bitte das ganze Foto löschen.', 422);
        }

        if (!empty($alt['foto_pfad'])) {
            $this->dateiService->delete($alt['foto_pfad']);
        }
        $this->repo->update($id, ['foto_pfad' => null, 'hash' => null], $user['benutzername']);

        $neu = $this->repo->findById($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $id, $alt, $neu);
        Logger::get()->warning('Lokale Datei von Verlegeort-Foto entfernt', ['id' => $id, 'pfad' => $alt['foto_pfad'], 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // DELETE /verlegeort-fotos/{id}
    public function delete(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $alt  = $this->fotoOder404($id);

        $zuschnitte = $this->repo->zuschnittPfade($id);
        $this->repo->delete($id);   // Zuschnitte per ON DELETE CASCADE

        if (!empty($alt['foto_pfad'])) {
            $this->dateiService->delete($alt['foto_pfad']);
        }
        foreach ($zuschnitte as $pfad) {
            $this->dateiService->delete($pfad);
        }
        $this->repo->hauptbildNachruecken((int) $alt['verlegeort_id'], $user['benutzername']);

        AuditRepository::log($user['benutzername'], 'DELETE', 'verlegeort_fotos', $id, $alt, null);
        Logger::get()->warning('Verlegeort-Foto gelöscht', [
            'id' => $id, 'verlegeort_id' => $alt['verlegeort_id'],
            'zuschnitte' => count($zuschnitte), 'von' => $user['benutzername'],
        ]);

        Response::noContent();
    }

    // --- Hilfsmethoden ---

    /** Speichert ein hochgeladenes Bild; lehnt Nicht-Bilder (z. B. PDF) ab */
    private function bildSpeichern(array $datei, int $ortId): array
    {
        try {
            $info = $this->dateiService->save($datei);
        } catch (\InvalidArgumentException $e) {
            Logger::get()->warning('Verlegeort-Foto abgelehnt', ['verlegeort_id' => $ortId, 'grund' => $e->getMessage()]);
            Response::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            Logger::get()->error('Verlegeort-Foto konnte nicht gespeichert werden', ['verlegeort_id' => $ortId, 'fehler' => $e->getMessage()]);
            Response::error($e->getMessage(), 500);
        }

        if ($info['typ'] !== 'foto') {
            $this->dateiService->delete($info['dateipfad']);
            Logger::get()->warning('Verlegeort-Foto abgelehnt: kein Bild', ['verlegeort_id' => $ortId, 'typ' => $info['typ']]);
            Response::error('Bitte eine Bilddatei hochladen (JPEG, PNG, WebP, TIFF).', 422);
        }

        return $info;
    }

    /** Typ, Beschreibung und foto_eigenes aus einer Eingabe übernehmen (nur vorhandene Felder) */
    private function metadatenAusEingabe(array $eingabe): array
    {
        $daten = [];
        if (array_key_exists('typ', $eingabe)) {
            $typ = (string) $eingabe['typ'];
            if (!in_array($typ, VerlegeortFotoRepository::TYPEN, true)) {
                Response::error('Ungültiger Foto-Typ: ' . $typ, 422);
            }
            $daten['typ'] = $typ;
        }
        if (array_key_exists('beschreibung', $eingabe)) {
            $text = trim((string) $eingabe['beschreibung']);
            $daten['beschreibung'] = $text !== '' ? $text : null;
        }
        if (array_key_exists('foto_eigenes', $eingabe)) {
            $daten['foto_eigenes'] = filter_var($eingabe['foto_eigenes'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        return $daten;
    }

    private function ortOder404(int $id): array
    {
        $ort = $this->ortRepo->findById($id);
        if ($ort === null) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }
        return $ort;
    }

    /**
     * Wird die Datei eines Fotos ersetzt, beziehen sich die Ecken vorhandener Zuschnitte auf das alte Bild.
     * Gleiche Größe: nichts zu tun. Gleiches Seitenverhältnis (±1 %, z. B. kleiner gerechnete Commons-Version):
     * Ecken mitskalieren. Sonst (beschnitten, anderes Bild) bleiben sie, und es gibt einen Hinweis.
     * Muss vor dem Löschen der alten Datei laufen.
     */
    private function zuschnitteAnpassen(int $fotoId, ?string $altPfad, string $neuPfad): ?string
    {
        $anzahl = count($this->repo->zuschnittPfade($fotoId));
        if ($anzahl === 0) {
            return null;
        }
        $alt = $this->fotoService->anzeigeGroesse($altPfad);
        $neu = $this->fotoService->anzeigeGroesse($neuPfad);
        $warnung = "Die Rahmen von $anzahl Zuschnitt" . ($anzahl === 1 ? '' : 'en')
            . ' passen nicht mehr sicher zum neuen Bild – bitte im Steineditor prüfen und neu setzen.';
        if ($alt === null || $neu === null) {
            Logger::get()->warning('Foto ersetzt: Zuschnitt-Rahmen nicht prüfbar', ['foto_id' => $fotoId, 'zuschnitte' => $anzahl, 'alt' => $alt, 'neu' => $neu]);
            return $warnung;
        }
        if ($alt === $neu) {
            return null;
        }
        $fx = $neu[0] / $alt[0];
        $fy = $neu[1] / $alt[1];
        if (abs($fx / $fy - 1) <= 0.01) {
            $this->repo->zuschnittEckenUmrechnen($fotoId, fn(float $x, float $y) => [$x * $fx, $y * $fy]);
            Logger::get()->info('Foto ersetzt: Zuschnitt-Rahmen mitskaliert', ['foto_id' => $fotoId, 'zuschnitte' => $anzahl, 'alt' => $alt, 'neu' => $neu]);
            return null;
        }
        Logger::get()->warning('Foto ersetzt: Zuschnitt-Rahmen passen nicht zum neuen Bild', ['foto_id' => $fotoId, 'zuschnitte' => $anzahl, 'alt' => $alt, 'neu' => $neu]);
        return $warnung;
    }

    private function fotoOder404(int $id): array
    {
        $foto = $this->repo->findById($id);
        if ($foto === null) {
            Response::error('Foto nicht gefunden.', 404);
        }
        return $foto;
    }
}
