<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\StolpersteinRepository;
use Stolpersteine\Repository\VerlegeortFotoRepository;
use Stolpersteine\Repository\VerlegeortRepository;
use Stolpersteine\Service\CommonsBeschreibungService;
use Stolpersteine\Service\CommonsService;
use Stolpersteine\Service\CommonsSperreException;
use Stolpersteine\Service\CommonsUploadService;
use Stolpersteine\Service\CommonsVerweisService;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\FotoService;
use Stolpersteine\Service\SuchindexService;

/**
 * Commons-Abgleich für ein Bild (Stolperstein-Foto oder Verlegeort-Foto), nur lesend bei Commons:
 *  1. verknüpft:  die eingetragene Commons-Datei, mit SHA-1-Vergleich zur lokalen Datei
 *  2. exakt:      dieselbe Datei (SHA-1) liegt schon auf Commons
 *  3. kandidaten: Suche nach Person bzw. Adresse in der Stolperstein-Kategorie der Stadt
 * „Vorhandenes übernehmen“ setzt wikimedia_commons (+ Lizenz, wenn das Foto nicht eigenes ist).
 */
class CommonsHandler extends BaseHandler
{
    private const ZIELE          = ['stein', 'verlegeort-foto'];
    private const MAX_KANDIDATEN = 30;

    private CommonsService $commons;
    private FotoService $fotoService;

    public function __construct()
    {
        $this->commons     = new CommonsService();
        $this->fotoService = new FotoService();
    }

    // GET /commons-abgleich/{ziel}/{id}?q=…&datei=…
    // datei: erwarteter Dateiname (nach einem Upload im Browser) – wird direkt geprüft, falls die
    // SHA-1-Suche die eben hochgeladene Datei noch nicht kennt
    public function abgleich(array $params): void
    {
        Auth::required();
        $ziel = $this->zielLaden($params);
        $q    = trim((string) $this->queryParam('q', ''));
        $erwartet = $this->fotoService->parseCommonsDateiname((string) $this->queryParam('datei', ''));

        $sha1    = $this->fotoService->sha1Lokal($ziel['foto_pfad']);
        $eigene  = $ziel['wikimedia_commons'] ? CommonsService::vergleichsname($ziel['wikimedia_commons']) : null;
        $begriffe = $q !== '' ? [$q] : $this->suchbegriffe($ziel);

        try {
            // 1. Verknüpfte Datei
            $verknuepft = null;
            $verknuepftFehlt = false;
            if ($ziel['wikimedia_commons']) {
                $info = $this->commons->dateien([$ziel['wikimedia_commons']]);
                $verknuepft = $info[0] ?? null;
                $verknuepftFehlt = $verknuepft === null;
            }

            // 2. Exakt (SHA-1)
            $exakt = $sha1 !== null ? $this->commons->sha1Suche($sha1) : null;
            if ($exakt === [] && $erwartet !== '') {
                // Direkt unter dem erwarteten Namen nachsehen; zählt nur bei gleicher Prüfsumme
                $direkt = $this->commons->dateien([$erwartet])[0] ?? null;
                if ($direkt !== null && $direkt['sha1'] === $sha1) {
                    $exakt = [$direkt];
                    Logger::get()->info('Commons-Abgleich: Datei unter erwartetem Namen gefunden', ['ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $direkt['datei']]);
                } else {
                    Logger::get()->debug('Commons-Abgleich: erwartete Datei nicht (identisch) vorhanden', ['datei' => $erwartet, 'gefunden' => $direkt !== null]);
                }
            }
            if ($exakt !== null && $verknuepft) {
                // Die verknüpfte Datei steht schon oben (mit "identisch") – nicht doppelt zeigen
                $vName = CommonsService::vergleichsname($verknuepft['datei']);
                $exakt = array_values(array_filter($exakt,
                    fn($k) => CommonsService::vergleichsname($k['datei']) !== $vName));
            }

            // 3. Inhaltlich
            $gesehen = [];
            foreach (array_merge($verknuepft ? [$verknuepft] : [], $exakt ?? []) as $k) {
                $gesehen[CommonsService::vergleichsname($k['datei'])] = true;
            }
            $kandidaten = [];
            foreach ($begriffe as $begriff) {
                foreach ($this->commons->suche($begriff) as $k) {
                    $name = CommonsService::vergleichsname($k['datei']);
                    if (!isset($gesehen[$name])) {
                        $gesehen[$name] = true;
                        $kandidaten[] = $k;
                    }
                }
            }
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }

        $kandidaten = array_slice($this->sortieren($kandidaten, $ziel), 0, self::MAX_KANDIDATEN);

        // Verwendung in der App + Identität markieren
        $alle = array_merge($verknuepft ? [$verknuepft] : [], $exakt ?? [], $kandidaten);
        $verwendet = $this->commons->verwendungen(array_column($alle, 'datei'));
        $markieren = function (array $k) use ($sha1, $eigene, $verwendet, $ziel): array {
            $name = CommonsService::vergleichsname($k['datei']);
            $k['identisch'] = $sha1 !== null && $k['sha1'] !== null ? $k['sha1'] === $sha1 : null;
            $k['aktuell']   = $name === $eigene;
            $k['verwendet'] = array_values(array_filter($verwendet[$name] ?? [],
                // Das Ziel selbst ist keine "andere" Verwendung (Typ hier 'verlegeort-foto', dort 'verlegeort_foto')
                fn($v) => !(str_replace('_', '-', $v['typ']) === $ziel['typ'] && (int) $v['id'] === (int) $ziel['id'])));
            return $k;
        };

        Logger::get()->info('Commons-Abgleich', [
            'ziel' => $ziel['typ'] . '/' . $ziel['id'], 'suche' => $begriffe,
            'exakt' => $exakt === null ? null : count($exakt), 'kandidaten' => count($kandidaten),
        ]);

        Response::success([
            'ziel' => [
                'typ'               => $ziel['typ'],
                'id'                => $ziel['id'],
                'titel'             => $ziel['titel'],
                'foto_pfad'         => $ziel['foto_pfad'],
                'wikimedia_commons' => $ziel['wikimedia_commons'],
                'foto_eigenes'      => (bool) $ziel['foto_eigenes'],
                'sha1'              => $sha1,
            ],
            'verknuepft'        => $verknuepft ? $markieren($verknuepft) : null,
            'verknuepft_fehlt'  => $verknuepftFehlt,
            'exakt'             => $exakt === null ? null : array_map($markieren, $exakt),
            'kandidaten'        => array_map($markieren, $kandidaten),
            'suchbegriffe'      => $begriffe,
            'kategorie'         => $this->commons->kategorie(),
        ]);
    }

    // POST /commons-abgleich/{ziel}/{id}   { datei }
    public function uebernehmen(array $params): void
    {
        $user  = Auth::required();
        $ziel  = $this->zielLaden($params);
        $datei = $this->fotoService->parseCommonsDateiname((string) ($this->jsonBody()['datei'] ?? ''));
        if ($datei === '') {
            Response::error('Kein Dateiname angegeben.', 422);
        }

        try {
            $info = $this->fotoService->fetchCommonsInfo($datei);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }

        $daten  = ['wikimedia_commons' => str_replace(' ', '_', $datei)];
        $lizenz = $this->fotoService->lizenzFelder($info);
        if ($lizenz['foto_eigenes']) {
            // Vom eigenen Commons-Konto hochgeladen → eigenes Foto
            $daten += $lizenz;
        } elseif (!$ziel['foto_eigenes']) {
            // Lizenz des Commons-Bildes; bei eigenen Fotos bleibt es beim eigenen Hinweis
            unset($lizenz['foto_eigenes']);
            $daten += $lizenz;
        }

        if ($ziel['typ'] === 'stein') {
            $repo = new StolpersteinRepository();
            $repo->updateFoto($ziel['id'], $daten, $user['benutzername']);
            $neu = $repo->findById($ziel['id']);
            AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $ziel['id'], $ziel['roh'], $neu);
            (new SuchindexService())->update($ziel['id']);
        } else {
            $repo = new VerlegeortFotoRepository();
            $repo->update($ziel['id'], $daten, $user['benutzername']);
            $neu = $repo->findById($ziel['id']);
            AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $ziel['id'], $ziel['roh'], $neu);
        }

        Logger::get()->info('Commons-Datei übernommen', [
            'ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $daten['wikimedia_commons'],
            'vorher' => $ziel['wikimedia_commons'], 'von' => $user['benutzername'],
        ]);
        Response::success(array_intersect_key($neu, array_flip([
            'id', 'wikimedia_commons', 'foto_pfad', 'foto_eigenes', 'foto_lizenz_autor', 'foto_lizenz_name', 'foto_lizenz_url',
        ])));
    }

    // GET /commons-upload/{ziel}/{id}  – Vorschlag für Dateiname, Beschreibung, Kategorien (nur Admins)
    public function uploadVorschau(array $params): void
    {
        Auth::requireAdmin();
        $ziel = $this->zielLaden($params);
        $upload = new CommonsUploadService();
        try {
            $sperre = $this->uploadSperre($ziel);
            $beschr = new CommonsBeschreibungService($upload, $this->commons->stadt());
            $vorschlag = $ziel['typ'] === 'stein' ? $beschr->stein($ziel['id']) : $beschr->verlegeortFoto($ziel['id']);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }
        Logger::get()->debug('Commons-Upload-Vorschau', ['ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $vorschlag['dateiname'], 'sperre' => $sperre]);
        $ipSperre = CommonsUploadService::bekannteSperre();
        Response::success($vorschlag + [
            'sperre'      => $sperre,
            'eingerichtet'=> CommonsUploadService::eingerichtet(),
            'konto'       => CommonsUploadService::benutzer(),
            'api'         => $upload->apiUrl(),
            'wiki'        => preg_replace('#/w/api\.php$#', '', $upload->apiUrl()),
            'endung'      => CommonsBeschreibungService::endung($ziel['foto_pfad']),
            // Server bei Commons gesperrt → Upload im Browser anbieten
            'gesperrt'    => $ipSperre ? $ipSperre + ['meldung' => CommonsUploadService::sperreMeldung($ipSperre)] : null,
        ]);
    }

    // POST /commons-upload/{ziel}/{id}  { dateiname, text, kommentar, warnungen_ignorieren: [] }
    public function hochladen(array $params): void
    {
        $user = Auth::requireAdmin();
        $ziel = $this->zielLaden($params);
        $body = $this->jsonBody();

        $upload = new CommonsUploadService();
        try {
            $sperre = $this->uploadSperre($ziel);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }
        if ($sperre !== null) {
            Response::error($sperre, 409);
        }
        if (!CommonsUploadService::eingerichtet()) {
            Response::error('Commons-Upload ist nicht eingerichtet (config.php → commons).', 503);
        }

        $dateiname = CommonsBeschreibungService::dateinameBereinigen((string) ($body['dateiname'] ?? ''), CommonsBeschreibungService::endung($ziel['foto_pfad']));
        $text      = trim((string) ($body['text'] ?? ''));
        $kommentar = trim((string) ($body['kommentar'] ?? '')) ?: 'Stolperstein-Foto';
        if ($dateiname === '' || mb_strlen($dateiname) > 240) {
            Response::error('Bitte einen gültigen Dateinamen angeben.', 422);
        }
        if (!str_contains($text, '{{Information') || !preg_match('/\{\{(self|cc-|PD-|GFDL)/i', $text)) {
            Response::error('Die Beschreibung braucht eine {{Information}}-Vorlage und eine Lizenz.', 422);
        }

        // Warnungen nur ignorieren, wenn sie unkritisch sind und der Nutzer sie ausdrücklich bestätigt hat
        $ignorieren = array_values(array_intersect((array) ($body['warnungen_ignorieren'] ?? []), self::IGNORIERBAR));
        $pfad = $this->uploadPfad($ziel['foto_pfad']);

        try {
            // ignorewarnings gilt bei Commons für ALLE Warnungen – also selbst sicherstellen,
            // dass dabei keine vorhandene Datei überschrieben wird
            if ($ignorieren !== [] && ($upload->seitenExistieren(['File:' . $dateiname])['File:' . $dateiname] ?? false)) {
                Response::error('Commons hat den Upload nicht ausgeführt.', 409, ['warnungen' => $this->warnungenErklaeren(['exists' => $dateiname]), 'offen' => ['exists']]);
            }
            $erg = $upload->hochladen($pfad, $dateiname, $text, $kommentar . ' (Stolpersteine-App)', $ignorieren !== []);
        } catch (CommonsSperreException $e) {
            Logger::get()->warning('Commons-Upload: Server gesperrt, Browser-Upload nötig', ['ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $dateiname]);
            Response::error($e->getMessage(), 403, ['gesperrt' => $e->sperre + ['meldung' => $e->getMessage()]]);
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }

        if ($erg['ergebnis'] !== 'Success') {
            $warnungen = $this->warnungenErklaeren($erg['warnungen']);
            $nichtIgnoriert = array_diff(array_column($warnungen, 'code'), $ignorieren);
            Logger::get()->warning('Commons-Upload mit Warnungen abgebrochen', ['ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $dateiname, 'warnungen' => $erg['warnungen']]);
            Response::error('Commons hat den Upload nicht ausgeführt.', 409, ['warnungen' => $warnungen, 'offen' => array_values($nichtIgnoriert)]);
        }

        $neuName = str_replace(' ', '_', $erg['dateiname'] ?? $dateiname);
        $daten   = ['wikimedia_commons' => $neuName];
        if ($ziel['typ'] === 'stein') {
            $repo = new StolpersteinRepository();
            $repo->updateFoto($ziel['id'], $daten, $user['benutzername']);
            AuditRepository::log($user['benutzername'], 'UPDATE', 'stolpersteine', $ziel['id'], $ziel['roh'], $repo->findById($ziel['id']));
            (new SuchindexService())->update($ziel['id']);
        } else {
            $repo = new VerlegeortFotoRepository();
            $repo->update($ziel['id'], $daten, $user['benutzername']);
            AuditRepository::log($user['benutzername'], 'UPDATE', 'verlegeort_fotos', $ziel['id'], $ziel['roh'], $repo->findById($ziel['id']));
        }

        Logger::get()->info('Commons-Upload', [
            'ziel' => $ziel['typ'] . '/' . $ziel['id'], 'datei' => $neuName, 'api' => $upload->apiUrl(),
            'warnungen_ignoriert' => $ignorieren, 'von' => $user['benutzername'],
        ]);
        // Gegenseitige Verweise Gesamtbild ↔ Einzelbilder; ein Fehler hier macht den Upload nicht ungeschehen
        $verweise = null;
        $verweisFehler = null;
        try {
            $vs = new CommonsVerweisService($upload);
            $fotoId = $ziel['typ'] === 'stein' ? $vs->fotoZuStein($ziel['id']) : $ziel['id'];
            if ($fotoId !== null) {
                $verweise = $vs->synchronisieren($fotoId);
            }
        } catch (FotoException $e) {
            $verweisFehler = $e->getMessage();
            Logger::get()->warning('Commons-Verweise nach Upload nicht gesetzt', ['ziel' => $ziel['typ'] . '/' . $ziel['id'], 'fehler' => $verweisFehler]);
        }

        $basis = preg_replace('#/w/api\.php$#', '', $upload->apiUrl());
        Response::success([
            'wikimedia_commons' => $neuName,
            'seite'             => $basis . '/wiki/File:' . rawurlencode($neuName),
            'verweise'          => $verweise,
            'verweise_fehler'   => $verweisFehler,
        ]);
    }

    // POST /commons-verweise/{id}  { ziel?: 'stein' }
    // Verweise Gesamtbild (Verlegeort-Foto) ↔ Einzelbilder auf Commons abgleichen. Mit ziel 'stein' ist {id}
    // ein Stein; dann wird das Gesamtbild genommen, aus dem sein Foto zugeschnitten ist.
    // Ist der Server bei Commons gesperrt, wird nichts gespeichert: 'manuell' listet, was von Hand einzutragen ist.
    public function verweise(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');
        $body = $this->jsonBody();
        $gesperrt = CommonsUploadService::bekannteSperre() !== null;
        if (!$gesperrt && !CommonsUploadService::eingerichtet()) {
            Response::error('Commons-Upload ist nicht eingerichtet (Abschnitt commons in der Konfiguration).', 503);
        }
        try {
            $vs = new CommonsVerweisService(new CommonsUploadService());
            if (($body['ziel'] ?? '') === 'stein') {
                $fotoId = $vs->fotoZuStein($id);
                if ($fotoId === null) {
                    Response::success(['geaendert' => [], 'unveraendert' => [], 'manuell' => [], 'gesperrt' => null,
                        'hinweise' => ['Kein eigenes Gesamtbild auf Commons, aus dem dieses Foto zugeschnitten ist – keine Verweise nötig.']]);
                }
            } else {
                $fotoId = $id;
                if ((new VerlegeortFotoRepository())->findById($fotoId) === null) {
                    Response::error('Foto nicht gefunden.', 404);
                }
            }
            // nur_planen: Vorschau – nichts speichern, nur zeigen, was auf welcher Seite einzutragen wäre
            $erg = $vs->synchronisieren($fotoId, $gesperrt || !empty($body['nur_planen']));
        } catch (FotoException $e) {
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }
        Logger::get()->info('Commons-Verweise abgeglichen (manuell ausgelöst)', [
            'foto_id' => $fotoId, 'ziel' => $body['ziel'] ?? 'verlegeort-foto', 'von' => $user['benutzername'],
            'geaendert' => $erg['geaendert'], 'manuell' => count($erg['manuell']), 'nur_planen' => !empty($body['nur_planen']),
        ]);
        Response::success($erg);
    }

    // --- Hilfsmethoden ---

    /** Unkritische Warnungen, die nach Rückfrage übergangen werden dürfen (exists/duplicate nie) */
    private const IGNORIERBAR = ['was-deleted', 'duplicate-archive', 'badfilename', 'filetype-unwanted-type'];

    /** Grund, warum (noch) nicht hochgeladen werden darf – oder null */
    private function uploadSperre(array $ziel): ?string
    {
        if (!$ziel['foto_pfad'] || !is_file($this->uploadPfad($ziel['foto_pfad']))) {
            return 'Es gibt kein lokales Foto zum Hochladen.';
        }
        if ($ziel['wikimedia_commons']) {
            return 'Das Foto ist schon mit einer Commons-Datei verknüpft (' . $ziel['wikimedia_commons'] . ').';
        }
        if (!$ziel['foto_eigenes']) {
            return 'Nur eigene Fotos können als eigenes Werk hochgeladen werden. Bitte „Eigenes Foto“ setzen, wenn du es selbst aufgenommen hast.';
        }
        $sha1 = $this->fotoService->sha1Lokal($ziel['foto_pfad']);
        $gleich = $sha1 ? $this->commons->sha1Suche($sha1) : [];
        if ($gleich !== []) {
            return 'Genau dieses Foto liegt schon auf Commons („' . $gleich[0]['titel'] . '“) – bitte im Abgleich übernehmen statt erneut hochladen.';
        }
        return null;
    }

    private function uploadPfad(string $fotoPfad): string
    {
        return rtrim((string) (\Stolpersteine\Config\Config::get('app')['upload_dir'] ?? ''), '/') . '/' . $fotoPfad;
    }

    /** Commons-Warnungen in verständliche Texte übersetzen */
    private function warnungenErklaeren(array $warnungen): array
    {
        $texte = [
            'exists'                 => 'Eine Datei mit diesem Namen gibt es schon – bitte anderen Dateinamen wählen.',
            'exists-normalized'      => 'Eine Datei mit fast gleichem Namen (andere Endung/Schreibweise) gibt es schon.',
            'page-exists'            => 'Unter diesem Namen gibt es schon eine Seite.',
            'duplicate'              => 'Genau dieses Foto ist schon auf Commons.',
            'duplicate-archive'      => 'Genau dieses Foto war schon einmal auf Commons und wurde gelöscht.',
            'was-deleted'            => 'Eine Datei mit diesem Namen wurde früher gelöscht.',
            'badfilename'            => 'Der Dateiname wurde von Commons angepasst.',
            'filetype-unwanted-type' => 'Dieser Dateityp ist auf Commons unerwünscht.',
        ];
        $liste = [];
        foreach ($warnungen as $code => $wert) {
            $detail = is_array($wert) ? implode(', ', array_map('strval', $wert)) : (is_string($wert) ? $wert : '');
            $liste[] = [
                'code'        => (string) $code,
                'text'        => $texte[$code] ?? ('Commons-Warnung: ' . $code),
                'detail'      => $detail,
                'ignorierbar' => in_array($code, self::IGNORIERBAR, true),
            ];
        }
        return $liste;
    }

    /** Ziel laden und vereinheitlichen */
    private function zielLaden(array $params): array
    {
        $typ = (string) ($params['ziel'] ?? '');
        $id  = $this->intParam($params, 'id');
        if (!in_array($typ, self::ZIELE, true)) {
            Response::error('Unbekanntes Ziel: ' . $typ, 404);
        }

        if ($typ === 'stein') {
            $s = (new StolpersteinRepository())->findById($id);
            if ($s === null) {
                Response::error('Stolperstein nicht gefunden.', 404);
            }
            $name = trim(($s['vorname'] ?? '') . ' ' . ($s['nachname'] ?? ''));
            return [
                'typ' => 'stein', 'id' => $id, 'roh' => $s,
                'titel'             => $name . ' – ' . trim(($s['strasse_aktuell'] ?? '') . ' ' . ($s['hausnummer_aktuell'] ?? '')),
                'foto_pfad'         => $s['foto_pfad'] ?: null,
                'wikimedia_commons' => $s['wikimedia_commons'] ?: null,
                'foto_eigenes'      => !empty($s['foto_eigenes']),
                'vorname'           => $s['vorname'] ?? '',
                'nachname'          => $s['nachname'] ?? '',
                'strasse'           => $s['strasse_aktuell'] ?? '',
                'hausnummer'        => $s['hausnummer_aktuell'] ?? '',
            ];
        }

        $f = (new VerlegeortFotoRepository())->findById($id);
        if ($f === null) {
            Response::error('Foto nicht gefunden.', 404);
        }
        $ort = (new VerlegeortRepository())->findById((int) $f['verlegeort_id']) ?? [];
        return [
            'typ' => 'verlegeort-foto', 'id' => $id, 'roh' => $f,
            'titel'             => trim(($ort['strasse_aktuell'] ?? '') . ' ' . ($ort['hausnummer_aktuell'] ?? '')) . ' (Foto)',
            'foto_pfad'         => $f['foto_pfad'] ?: null,
            'wikimedia_commons' => $f['wikimedia_commons'] ?: null,
            'foto_eigenes'      => !empty($f['foto_eigenes']),
            'vorname'           => '',
            'nachname'          => '',
            'strasse'           => $ort['strasse_aktuell'] ?? '',
            'hausnummer'        => $ort['hausnummer_aktuell'] ?? '',
        ];
    }

    /** Suchbegriffe: zuerst in der Stadt-Kategorie (samt Unterkategorien), dann frei */
    private function suchbegriffe(array $ziel): array
    {
        $kat   = $this->commons->kategorie();
        $stadt = $this->commons->stadt();
        $b = [];
        if ($ziel['nachname'] !== '') {
            $b[] = $ziel['nachname'] . ' deepcat:"' . $kat . '"';
            $b[] = trim($ziel['vorname'] . ' ' . $ziel['nachname']) . ' Stolperstein ' . $stadt;
        }
        if ($ziel['strasse'] !== '') {
            $b[] = '"' . $ziel['strasse'] . '" deepcat:"' . $kat . '"';
            if ($ziel['typ'] !== 'stein') {
                $b[] = trim($ziel['strasse'] . ' ' . $ziel['hausnummer']) . ' Stolpersteine ' . $stadt;
            }
        }
        return $b;
    }

    /** Passende Namen/Adressen nach vorn; sonst Reihenfolge der Suche */
    private function sortieren(array $kandidaten, array $ziel): array
    {
        $norm = fn(string $s) => preg_replace('/[^a-z0-9]/', '', strtr(mb_strtolower($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '_' => '', ' ' => '']));
        $woerter = [
            [$norm($ziel['nachname']), 3],
            [$norm(explode(' ', trim($ziel['vorname']))[0] ?? ''), 2],
            [$norm(str_replace(['straße', 'Straße', 'str.'], 'str', $ziel['strasse'])), 1],
        ];
        foreach ($kandidaten as $i => &$k) {
            $titel = $norm(str_replace(['straße', 'Straße', 'str.'], 'str', $k['titel']));
            $punkte = 0;
            foreach ($woerter as [$wort, $gewicht]) {
                if ($wort !== '' && str_contains($titel, $wort)) {
                    $punkte += $gewicht;
                }
            }
            $k['_punkte'] = $punkte;
            $k['_index']  = $i;
        }
        unset($k);
        usort($kandidaten, fn($a, $b) => [$b['_punkte'], $a['_index']] <=> [$a['_punkte'], $b['_index']]);
        return array_map(fn($k) => array_diff_key($k, ['_punkte' => 1, '_index' => 1]), $kandidaten);
    }
}
