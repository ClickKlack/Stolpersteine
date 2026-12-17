<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\TemplateRepository;

class TemplateHandler extends BaseHandler
{
    private TemplateRepository $repo;

    public function __construct()
    {
        $this->repo = new TemplateRepository();
    }

    /**
     * GET /templates?zielsystem=wikipedia
     */
    public function index(array $params): void
    {
        Auth::requireAdmin();
        $zielsystem = $this->queryParam('zielsystem', '');
        if ($zielsystem === '') {
            Response::error('zielsystem ist erforderlich.', 422);
        }
        Response::success($this->repo->findAlleAktiv($zielsystem));
    }

    /**
     * GET /templates/{id}
     */
    public function show(array $params): void
    {
        Auth::requireAdmin();
        $row = $this->repo->findById((int) $params['id']);
        if (!$row) {
            Response::error('Template nicht gefunden.', 404);
        }
        Response::success($row);
    }

    /**
     * PUT /templates/{id}
     */
    public function update(array $params): void
    {
        Auth::requireAdmin();
        $body = $this->jsonBody();
        if (!isset($body['inhalt'])) {
            Response::error('inhalt ist erforderlich.', 422);
        }
        $row = $this->repo->findById((int) $params['id']);
        if (!$row) {
            Response::error('Template nicht gefunden.', 404);
        }
        $user   = Auth::user();
        $von    = $user['benutzername'] ?? 'system';
        $neueId = $this->repo->update((int) $params['id'], $body['inhalt'], $von);
        $neu    = $this->repo->findById($neueId);

        if ($neueId !== (int) $params['id']) {
            // Schlanker Verweis: Inhalt und Vorgänger stehen versioniert in `templates`
            AuditRepository::log($von, 'INSERT', 'templates', $neueId, null, [
                'name'          => $row['name'],
                'zielsystem'    => $row['zielsystem'],
                'version'       => (int) $neu['version'],
                'vorgaenger_id' => (int) $params['id'],
            ]);
            Logger::get()->info('Template geändert', [
                'name' => $row['name'], 'zielsystem' => $row['zielsystem'], 'version' => $neu['version'],
                'neue_id' => $neueId, 'von' => $von,
            ]);
        }
        Response::success($neu);
    }
}
