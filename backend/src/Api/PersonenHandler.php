<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\NachweisRepository;
use Stolpersteine\Repository\PersonRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Service\SuchindexService;

class PersonenHandler extends BaseHandler
{
    private PersonRepository $repo;
    private StolpersteinRepository $steinRepo;
    private SuchindexService $suchindex;

    public function __construct()
    {
        $this->repo      = new PersonRepository();
        $this->steinRepo = new StolpersteinRepository();
        $this->suchindex = new SuchindexService();
    }

    // GET /personen?name=&geburtsjahr=&status=
    public function index(array $params): void
    {
        Auth::required();

        $filter = array_filter([
            'name'        => $this->queryParam('name'),
            'geburtsjahr' => $this->queryParam('geburtsjahr'),
            'status'      => $this->queryParam('status'),
        ]);

        $personen = $this->repo->findAll($filter);
        Logger::get()->debug('Personen-Liste abgerufen', ['filter' => $filter, 'anzahl' => count($personen)]);
        Response::success($personen);
    }

    // GET /personen/{id}
    public function show(array $params): void
    {
        Auth::required();

        $id     = $this->intParam($params, 'id');
        $person = $this->repo->findById($id);

        if ($person === null) {
            Response::error('Person nicht gefunden.', 404);
        }

        $person['nachweise'] = (new NachweisRepository())->fuerPerson($id);
        Response::success($person);
    }

    // POST /personen
    public function create(array $params): void
    {
        $user = Auth::required();
        $body = $this->jsonBody();

        $this->validateRequiredFields($body);

        $id     = $this->repo->create($body, $user['benutzername']);
        $person = $this->repo->findById($id);

        AuditRepository::log($user['benutzername'], 'INSERT', 'personen', $id, null, $person);
        Logger::get()->info('Person erstellt', ['id' => $id, 'nachname' => $person['nachname'] ?? null, 'von' => $user['benutzername']]);

        Response::created($person);
    }

    // PUT /personen/{id}
    public function update(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $body = $this->jsonBody();

        $alt = $this->repo->findById($id);
        if ($alt === null) {
            Response::error('Person nicht gefunden.', 404);
        }

        $this->validateRequiredFields($body);

        $this->repo->update($id, $body, $user['benutzername']);
        $neu = $this->repo->findById($id);

        // Wenn Person auf "validierung" gesetzt wird → alle zugehörigen Stolpersteine ebenfalls
        if (($neu['status'] ?? '') === 'validierung') {
            $this->steinRepo->setStatusForPerson($id, 'validierung');
        }

        AuditRepository::log($user['benutzername'], 'UPDATE', 'personen', $id, $alt, $neu);
        $this->suchindex->updateForPerson($id);
        Logger::get()->info('Person aktualisiert', ['id' => $id, 'nachname' => $neu['nachname'] ?? null, 'von' => $user['benutzername']]);

        Response::success($neu);
    }

    // DELETE /personen/{id}
    public function delete(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');

        $alt = $this->repo->findById($id);
        if ($alt === null) {
            Response::error('Person nicht gefunden.', 404);
        }

        try {
            $this->repo->delete($id);
        } catch (\RuntimeException $e) {
            Logger::get()->warning('Person konnte nicht gelöscht werden', ['id' => $id, 'grund' => $e->getMessage(), 'von' => $user['benutzername']]);
            Response::error($e->getMessage(), 409);
        }

        AuditRepository::log($user['benutzername'], 'DELETE', 'personen', $id, $alt, null);
        Logger::get()->warning('Person gelöscht', ['id' => $id, 'nachname' => $alt['nachname'] ?? null, 'von' => $user['benutzername']]);

        Response::noContent();
    }

    // =========================================================================
    // Nachweise in externen Archiven und Datenbanken
    // =========================================================================

    // POST /personen/{id}/nachweise
    public function nachweisAnlegen(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        if ($this->repo->findById($id) === null) {
            Response::error('Person nicht gefunden.', 404);
        }
        $repo  = new NachweisRepository();
        $daten = $this->nachweisDaten($repo);
        try {
            $nid = $repo->create($id, $daten, $user['benutzername']);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                Logger::get()->warning('Nachweis doppelt', ['person' => $id, 'quelle' => $daten['quelle_id'], 'kennung' => $daten['kennung']]);
                Response::error('Diesen Nachweis gibt es bei der Person schon.', 409);
            }
            throw $e;
        }
        $neu = $repo->findById($nid);
        AuditRepository::log($user['benutzername'], 'INSERT', 'personen_nachweise', $nid, null, $neu);
        Logger::get()->info('Nachweis angelegt', ['id' => $nid, 'person' => $id, 'quelle' => $neu['quelle_domain'], 'von' => $user['benutzername']]);
        Response::created($neu);
    }

    // PUT /personen/{id}/nachweise/{nid}
    public function nachweisAendern(array $params): void
    {
        $user = Auth::required();
        $repo = new NachweisRepository();
        $alt  = $this->nachweisDerPerson($repo, $params);
        $daten = $this->nachweisDaten($repo);
        try {
            $repo->update((int) $alt['id'], $daten, $user['benutzername']);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                Response::error('Diesen Nachweis gibt es bei der Person schon.', 409);
            }
            throw $e;
        }
        $neu = $repo->findById((int) $alt['id']);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'personen_nachweise', (int) $alt['id'], $alt, $neu);
        Logger::get()->info('Nachweis geändert', ['id' => $alt['id'], 'person' => $alt['person_id'], 'von' => $user['benutzername']]);
        Response::success($neu);
    }

    // DELETE /personen/{id}/nachweise/{nid}
    public function nachweisLoeschen(array $params): void
    {
        $user = Auth::required();
        $repo = new NachweisRepository();
        $alt  = $this->nachweisDerPerson($repo, $params);
        $repo->delete((int) $alt['id']);
        AuditRepository::log($user['benutzername'], 'DELETE', 'personen_nachweise', (int) $alt['id'], $alt, null);
        Logger::get()->warning('Nachweis gelöscht', ['id' => $alt['id'], 'person' => $alt['person_id'], 'von' => $user['benutzername']]);
        Response::noContent();
    }

    private function nachweisDerPerson(NachweisRepository $repo, array $params): array
    {
        $id  = $this->intParam($params, 'id');
        $nid = $this->intParam($params, 'nid');
        $n   = $repo->findById($nid);
        if ($n === null || (int) $n['person_id'] !== $id) {
            Response::error('Nachweis nicht gefunden.', 404);
        }
        return $n;
    }

    /** Eingaben prüfen: Quelle Pflicht; Kennung (bei Quelle mit Muster) oder eigene http(s)-URL */
    private function nachweisDaten(NachweisRepository $repo): array
    {
        $b      = $this->jsonBody();
        $quelle = isset($b['quelle_id']) && ctype_digit((string) $b['quelle_id']) ? $repo->quelle((int) $b['quelle_id']) : null;
        if ($quelle === null) {
            Response::error('Bitte eine Quelle wählen.', 422);
        }
        $text = fn(string $k, int $max) => ($v = trim((string) ($b[$k] ?? ''))) === '' ? null : mb_substr($v, 0, $max);
        $d = [
            'quelle_id'   => (int) $quelle['id'],
            'kennung'     => $text('kennung', 100),
            'url'         => $text('url', 500),
            'angabe'      => $text('angabe', 255),
            'oeffentlich' => !empty($b['oeffentlich']) ? 1 : 0,
            'notiz'       => $text('notiz', 65535),
        ];
        if ($d['url'] !== null && !preg_match('#^https?://\S+$#i', $d['url'])) {
            Response::error('Der Link muss mit http:// oder https:// beginnen.', 422);
        }
        if (NachweisRepository::link($quelle['url_muster'], $d['kennung'], $d['url']) === null) {
            Response::error($quelle['url_muster'] ? 'Bitte die Kennung beim Anbieter angeben.' : 'Diese Quelle hat kein Linkmuster – bitte den Link angeben.', 422);
        }
        return $d;
    }

    private function validateRequiredFields(array $body): void
    {
        if (empty($body['nachname'])) {
            Response::error('Nachname ist erforderlich.', 422);
        }
    }
}
