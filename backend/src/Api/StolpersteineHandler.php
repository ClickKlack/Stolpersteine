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
        Logger::get()->info('Stolperstein erstellt', ['id' => $id, 'person_id' => $body['person_id'], 'verlegeort_id' => $body['verlegeort_id'], 'von' => $user['benutzername']]);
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

        // Status darf nur aus "validierung" heraus wenn Person UND Verlegeort "ok" sind.
        // Geprüft werden die im Request gewählten Datensätze, nicht die bisher zugeordneten –
        // sonst scheitert die Freigabe, wenn Person oder Verlegeort im selben Schritt gewechselt werden.
        $neuerStatus = $body['status'] ?? $alt['status'];
        if ($neuerStatus !== 'validierung') {
            $person     = (new PersonRepository())->findById((int) $body['person_id']);
            $verlegeort = (new VerlegeortRepository())->findById((int) $body['verlegeort_id']);
            $personStatus     = $person['status']     ?? '';
            $verlegeortStatus = $verlegeort['status'] ?? '';

            if ($personStatus !== 'ok' || $verlegeortStatus !== 'ok') {
                Logger::get()->warning('Statusänderung Stolperstein abgelehnt: Person/Verlegeort nicht ok', [
                    'id'                => $id,
                    'status_neu'        => $neuerStatus,
                    'person_id'         => $body['person_id'],
                    'person_status'     => $personStatus,
                    'verlegeort_id'     => $body['verlegeort_id'],
                    'verlegeort_status' => $verlegeortStatus,
                    'von'               => $user['benutzername'],
                ]);
                Response::error(
                    'Der Status des Stolpersteins kann erst geändert werden, wenn Person und Verlegeort den Status "Ok" haben.',
                    422
                );
            }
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

    private function validateRequiredFields(array $body): void
    {
        if (empty($body['person_id'])) {
            Response::error('person_id ist erforderlich.', 422);
        }
        if (empty($body['verlegeort_id'])) {
            Response::error('verlegeort_id ist erforderlich.', 422);
        }
    }
}
