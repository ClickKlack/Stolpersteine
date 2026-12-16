<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\PersonRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Service\SuchindexService;

class StolpersteineHandler extends BaseHandler
{
    private StolpersteinRepository $repo;
    private SuchindexService $suchindex;

    public function __construct()
    {
        $this->repo      = new StolpersteinRepository();
        $this->suchindex = new SuchindexService();
    }

    // GET /stolpersteine?status=&zustand=&stadtteil=&strasse=&ort=&person_id=&ohne_wikidata=1&foto_status=
    public function index(array $params): void
    {
        Auth::required();

        $filter = array_filter([
            'name'           => $this->queryParam('name'),
            'status'         => $this->queryParam('status'),
            'zustand'        => $this->queryParam('zustand'),
            'stadtteil'      => $this->queryParam('stadtteil'),
            'strasse'        => $this->queryParam('strasse'),
            'ort'            => $this->queryParam('ort'),
            'person_id'      => $this->queryParam('person_id'),
            'verlegeort_id'  => $this->queryParam('verlegeort_id'),
            'ohne_wikidata'  => $this->queryParam('ohne_wikidata'),
            'foto_status'    => $this->queryParam('foto_status'),
            'typ'            => $this->queryParam('typ'),
        ]);

        $liste = $this->repo->findAll($filter);
        Logger::get()->debug('Stolpersteine-Liste geladen', ['filter' => $filter, 'anzahl' => count($liste)]);
        Response::success($liste);
    }

    // GET /stolpersteine/{id}
    public function show(array $params): void
    {
        Auth::required();

        $id    = $this->intParam($params, 'id');
        $stein = $this->repo->findById($id);

        if ($stein === null) {
            Response::error('Stolperstein nicht gefunden.', 404);
        }

        Response::success($stein);
    }

    // POST /stolpersteine
    public function create(array $params): void
    {
        $user = Auth::required();
        $body = $this->jsonBody();

        $this->validateRequiredFields($body);

        $id    = $this->repo->create($body, $user['benutzername']);
        $stein = $this->repo->findById($id);

        AuditRepository::log($user['benutzername'], 'INSERT', 'stolpersteine', $id, null, $stein);
        Logger::get()->info('Stolperstein erstellt', [
            'id' => $id, 'typ' => $stein['typ'] ?? null, 'person_id' => $stein['person_id'] ?? null,
            'bezeichnung' => $stein['bezeichnung'] ?? null, 'verlegeort_id' => $body['verlegeort_id'], 'von' => $user['benutzername'],
        ]);
        $this->suchindex->update($id);

        Response::created($stein);
    }

    // PUT /stolpersteine/{id}
    public function update(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $body = $this->jsonBody();

        $alt = $this->repo->findById($id);
        if ($alt === null) {
            Response::error('Stolperstein nicht gefunden.', 404);
        }

        $this->validateRequiredFields($body);

        $typ = $body['typ'] ?? 'stein';
        if ($alt['typ'] === 'schwelle' && $typ === 'stein' && $alt['personen'] !== []) {
            Logger::get()->warning('Typwechsel Schwelle → Stein abgelehnt: Personen verknüpft', ['id' => $id, 'von' => $user['benutzername']]);
            Response::error('Die Schwelle nennt noch Personen. Bitte zuerst die Verknüpfungen lösen.', 422);
        }

        // Status jenseits von "neu"/"validierung" (Freigabe usw.) nur, wenn Person UND Verlegeort "ok" sind
        // (Schwelle: nur der Verlegeort – die genannten Personen werden nicht geprüft).
        // Geprüft werden die im Request gewählten Datensätze, nicht die bisher zugeordneten –
        // sonst scheitert die Freigabe, wenn Person oder Verlegeort im selben Schritt gewechselt werden.
        $neuerStatus = $body['status'] ?? $alt['status'];
        if (!in_array($neuerStatus, ['neu', 'validierung'], true)) {
            $person     = $typ === 'schwelle' ? null : (new PersonRepository())->findById((int) $body['person_id']);
            $verlegeort = (new VerlegeortRepository())->findById((int) $body['verlegeort_id']);
            $personStatus     = $typ === 'schwelle' ? 'ok' : ($person['status'] ?? '');
            $verlegeortStatus = $verlegeort['status'] ?? '';

            if ($personStatus !== 'ok' || $verlegeortStatus !== 'ok') {
                Logger::get()->warning('Statusänderung Stolperstein abgelehnt: Person/Verlegeort nicht ok', [
                    'id'                => $id,
                    'status_neu'        => $neuerStatus,
                    'person_id'         => $body['person_id'] ?? null,
                    'person_status'     => $personStatus,
                    'verlegeort_id'     => $body['verlegeort_id'],
                    'verlegeort_status' => $verlegeortStatus,
                    'von'               => $user['benutzername'],
                ]);
                Response::error($typ === 'schwelle'
                    ? 'Der Status der Stolperschwelle kann erst geändert werden, wenn der Verlegeort den Status "Ok" hat.'
                    : 'Der Status des Stolpersteins kann erst geändert werden, wenn Person und Verlegeort den Status "Ok" haben.',
                    422
                );
            }
        }

        // Vollbild inzwischen gelöscht (Seite „Speicher“): Ein noch offenes Formular darf den alten Pfad
        // nicht zurückschreiben. Neue Dateien kommen ohnehin über die Foto-Endpunkte.
        if (empty($alt['foto_pfad']) && !empty($alt['vollbild_entfernt_am'])) {
            $body['foto_pfad'] = null;
        }

        $this->repo->update($id, $body, $user['benutzername']);
        $neu = $this->repo->findById($id);

        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $id, $alt, $neu);
        Logger::get()->info('Stolperstein aktualisiert', [
            'id'            => $id,
            'status'        => $neu['status'] ?? null,
            'verlegeort_id' => $neu['verlegeort_id'] ?? null,
            'person_id'     => $neu['person_id'] ?? null,
            'von'           => $user['benutzername'],
        ]);
        $this->suchindex->update($id);

        Response::success($neu);
    }

    // DELETE /stolpersteine/{id}
    public function delete(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');

        $alt = $this->repo->findById($id);
        if ($alt === null) {
            Response::error('Stolperstein nicht gefunden.', 404);
        }

        $this->repo->delete($id);

        AuditRepository::log($user['benutzername'], 'DELETE', 'stolpersteine', $id, $alt, null);
        Logger::get()->info('Stolperstein gelöscht', ['id' => $id, 'von' => $user['benutzername']]);

        Response::noContent();
    }

    // POST /stolpersteine/{id}/personen  { person_id, bemerkung? } – Person auf der Schwelle nennen (oder Bemerkung ändern)
    public function personVerknuepfen(array $params): void
    {
        $user  = Auth::required();
        $stein = $this->schwelle($params);
        $body  = $this->jsonBody();

        $personId = (int) ($body['person_id'] ?? 0);
        if ($personId <= 0 || (new PersonRepository())->findById($personId) === null) {
            Response::error('Person nicht gefunden.', 422);
        }

        $alt = $stein['personen'];
        $this->repo->personVerknuepfen((int) $stein['id'], $personId, $body['bemerkung'] ?? null, $user['benutzername']);
        $this->personenGeaendert($stein, $alt, $user, 'Person auf Stolperschwelle genannt', ['person_id' => $personId]);
    }

    // DELETE /stolpersteine/{id}/personen/{personId}
    public function personLoesen(array $params): void
    {
        $user     = Auth::required();
        $stein    = $this->schwelle($params);
        $personId = $this->intParam($params, 'personId');

        $alt = $stein['personen'];
        if (!$this->repo->personLoesen((int) $stein['id'], $personId)) {
            Response::error('Die Person ist auf dieser Schwelle nicht genannt.', 404);
        }
        Logger::get()->warning('Person von Stolperschwelle gelöst', ['id' => $stein['id'], 'person_id' => $personId, 'von' => $user['benutzername']]);
        $this->personenGeaendert($stein, $alt, $user, null, []);
    }

    // PUT /stolpersteine/{id}/personen/reihenfolge  { person_ids: [..] }
    public function personenSortieren(array $params): void
    {
        $user  = Auth::required();
        $stein = $this->schwelle($params);
        $ids   = $this->jsonBody()['person_ids'] ?? null;
        if (!is_array($ids)) {
            Response::error('person_ids (Liste) ist erforderlich.', 422);
        }

        $alt = $stein['personen'];
        $this->repo->personenSortieren((int) $stein['id'], $ids, $user['benutzername']);
        $this->personenGeaendert($stein, $alt, $user, 'Personen der Stolperschwelle sortiert', ['person_ids' => $ids]);
    }

    /** Stein laden und sicherstellen, dass es eine Schwelle ist */
    private function schwelle(array $params): array
    {
        $stein = $this->repo->findById($this->intParam($params, 'id'));
        if ($stein === null) {
            Response::error('Stolperstein nicht gefunden.', 404);
        }
        if ($stein['typ'] !== 'schwelle') {
            Logger::get()->warning('Personenliste nur für Stolperschwellen', ['id' => $stein['id']]);
            Response::error('Personen lassen sich nur einer Stolperschwelle zuordnen.', 422);
        }
        return $stein;
    }

    private function personenGeaendert(array $stein, array $alt, array $user, ?string $meldung, array $kontext): void
    {
        $id  = (int) $stein['id'];
        $neu = $this->repo->personenFuer($id);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stolperstein_personen', $id, ['personen' => $alt], ['personen' => $neu]);
        if ($meldung !== null) {
            Logger::get()->info($meldung, ['id' => $id, 'von' => $user['benutzername']] + $kontext);
        }
        $this->suchindex->update($id);
        Response::success($neu);
    }

    private function validateRequiredFields(array $body): void
    {
        $typ = $body['typ'] ?? 'stein';
        if (!in_array($typ, StolpersteinRepository::TYPEN, true)) {
            Response::error('typ muss "stein" oder "schwelle" sein.', 422);
        }
        if ($typ === 'schwelle') {
            if (trim((string) ($body['bezeichnung'] ?? '')) === '') {
                Response::error('Eine Stolperschwelle braucht eine Bezeichnung.', 422);
            }
            if (isset($body['anzahl_personen']) && $body['anzahl_personen'] !== ''
                && (!is_numeric($body['anzahl_personen']) || (int) $body['anzahl_personen'] < 0)) {
                Response::error('anzahl_personen muss eine Zahl ≥ 0 sein.', 422);
            }
            $breite = $body['raster_breite'] ?? null;
            if ($breite !== null && $breite !== ''
                && (!is_numeric($breite) || (int) $breite < 1 || (int) $breite > StolpersteinRepository::SCHWELLE_BREITE_MAX)) {
                Response::error('raster_breite muss zwischen 1 und ' . StolpersteinRepository::SCHWELLE_BREITE_MAX . ' liegen.', 422);
            }
        } elseif (empty($body['person_id'])) {
            Response::error('person_id ist erforderlich.', 422);
        }
        if (empty($body['verlegeort_id'])) {
            Response::error('verlegeort_id ist erforderlich.', 422);
        }
    }
}
