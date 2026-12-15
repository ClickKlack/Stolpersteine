<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Service\WikipediaLinkService;

/**
 * Prüfung von Wikitext-Feldern und Lemmata gegen die Wikipedia.
 */
class WikipediaHandler extends BaseHandler
{
    /**
     * POST /wikipedia/pruefen
     * Body: {"text": "…"} für Freitextfelder oder {"lemma": "…"} für Lemma-Felder
     */
    public function pruefen(array $params): void
    {
        Auth::required();
        $body = $this->jsonBody();

        try {
            $service = new WikipediaLinkService();
            if (array_key_exists('lemma', $body)) {
                $ergebnis = $service->pruefeLemma(mb_substr((string) $body['lemma'], 0, 255));
            } elseif (array_key_exists('text', $body)) {
                $ergebnis = $service->pruefeText(mb_substr((string) $body['text'], 0, 5000));
            } else {
                Logger::get()->warning('Wikipedia-Prüfung ohne text/lemma abgelehnt');
                Response::error('text oder lemma ist erforderlich.', 422);
            }
        } catch (\Throwable $e) {
            Logger::get()->error('Wikipedia-Prüfung fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Prüfung fehlgeschlagen.', 500);
        }

        Response::success($ergebnis);
    }

    /**
     * GET /wikipedia/pruefen-bestand
     * Prüft alle Beschreibungen, Hinweise und Lemmata im Bestand (nur Befunde).
     */
    public function pruefenBestand(array $params): void
    {
        Auth::requireAdmin();
        set_time_limit(300);

        try {
            $ergebnis = (new WikipediaLinkService())->pruefeBestand();
        } catch (\Throwable $e) {
            Logger::get()->error('Wikipedia-Bestandsprüfung fehlgeschlagen', ['fehler' => $e->getMessage()]);
            Response::error('Prüfung fehlgeschlagen.', 500);
        }

        Response::success($ergebnis);
    }
}
