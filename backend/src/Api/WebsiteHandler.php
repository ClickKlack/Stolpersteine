<?php

declare(strict_types=1);

namespace Stolpersteine\Api;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QRMarkupSVG;
use Stolpersteine\Auth\Auth;
use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Repository\AuditRepository;
use Stolpersteine\Repository\OeffentlichRepository;
use Stolpersteine\Service\FotoException;
use Stolpersteine\Service\LizenzService;

/**
 * Verwaltung der öffentlichen Website: Prüflisten, Lizenzen, Quellen, Hinweise, Bilder, QR-Codes.
 */
class WebsiteHandler extends BaseHandler
{
    private \PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** Öffentliche Adresse der Website: app.website_url, sonst Schema + Host von app.base_url */
    public static function websiteUrl(): string
    {
        $app = Config::get('app', []);
        if (!empty($app['website_url'])) {
            return rtrim((string) $app['website_url'], '/');
        }
        $teile = parse_url((string) ($app['base_url'] ?? ''));
        if (!empty($teile['host'])) {
            return ($teile['scheme'] ?? 'https') . '://' . $teile['host'] . (isset($teile['port']) ? ':' . $teile['port'] : '');
        }
        return '';
    }

    // GET /website/pruefliste
    public function pruefliste(array $params): void
    {
        Auth::required();
        $frei = "s.status = 'freigegeben'";

        $listen = [
            'bilder_ohne_lizenz' => $this->pdo->query(
                "SELECT 'stein' AS typ, s.id, s.wikimedia_commons AS datei,
                        IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname)) AS name, s.status
                 FROM stolpersteine s LEFT JOIN personen p ON p.id = s.person_id
                 WHERE s.wikimedia_commons IS NOT NULL AND s.wikimedia_commons <> '' AND s.foto_eigenes = 0
                   AND (s.foto_lizenz_name IS NULL OR s.foto_lizenz_name = '')
                 UNION ALL
                 SELECT 'ortfoto', f.id, f.wikimedia_commons, CONCAT_WS(' ', str.name, v.hausnummer_aktuell), NULL
                 FROM verlegeort_fotos f
                 JOIN verlegeorte v ON v.id = f.verlegeort_id
                 LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
                 LEFT JOIN strassen str ON str.id = al.strasse_id
                 WHERE f.foto_eigenes = 0 AND (f.foto_lizenz_name IS NULL OR f.foto_lizenz_name = '')
                 ORDER BY typ, id"
            )->fetchAll(),
            'links_defekt' => $this->pdo->query(
                "SELECT d.id, d.titel, d.quelle_url, d.url_status, d.url_geprueft_am
                 FROM dokumente d
                 WHERE d.quelle_url IS NOT NULL AND (d.url_status IS NULL OR d.url_status <> 200)
                 ORDER BY d.titel"
            )->fetchAll(),
            'dokumente_ohne_text' => $this->pdo->query(
                "SELECT d.id, d.titel, dt.methode, dt.meldung
                 FROM dokumente d LEFT JOIN dokument_texte dt ON dt.dokument_id = d.id
                 WHERE d.spiegel_pfad IS NOT NULL AND (dt.dokument_id IS NULL OR dt.methode IN ('leer', 'fehler'))
                 ORDER BY d.titel"
            )->fetchAll(),
            'steine_ohne_raster' => $this->pdo->query(
                "SELECT s.id, IF(s.typ = 'schwelle', CONCAT('Stolperschwelle ', s.bezeichnung), CONCAT_WS(' ', p.vorname, p.nachname)) AS name,
                        CONCAT_WS(' ', str.name, v.hausnummer_aktuell) AS ort, v.id AS verlegeort_id
                 FROM stolpersteine s
                 LEFT JOIN personen p ON p.id = s.person_id
                 JOIN verlegeorte v ON v.id = s.verlegeort_id
                 LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
                 LEFT JOIN strassen str ON str.id = al.strasse_id
                 WHERE $frei AND s.zustand <> 'kein_stein' AND (s.pos_x IS NULL OR s.pos_y IS NULL)
                   AND (SELECT COUNT(*) FROM stolpersteine s2 WHERE s2.verlegeort_id = v.id AND s2.status = 'freigegeben') > 1
                 ORDER BY ort, name"
            )->fetchAll(),
            'biografie_ohne_quelle' => $this->pdo->query(
                "SELECT DISTINCT p.id, CONCAT_WS(' ', p.vorname, p.nachname) AS name
                 FROM personen p JOIN stolpersteine s ON s.person_id = p.id AND $frei
                 WHERE p.biografie_kurz IS NOT NULL AND p.biografie_kurz <> ''
                   AND (p.biografie_quelle IS NULL OR p.biografie_quelle = '')
                 ORDER BY p.nachname, p.vorname"
            )->fetchAll(),
            'hinweise_neu' => (int) $this->pdo->query("SELECT COUNT(*) FROM hinweise WHERE status = 'neu'")->fetchColumn(),
        ];

        Logger::get()->debug('Website-Prüfliste erstellt', array_map(fn($l) => is_array($l) ? count($l) : $l, $listen));
        Response::success($listen);
    }

    // GET /website/lizenzen — Commons-Fotos ohne Lizenzangabe
    public function lizenzenOffen(array $params): void
    {
        Auth::required();
        Response::success((new LizenzService())->offene());
    }

    // POST /website/lizenzen  {eintraege: [{typ, id}]} — höchstens 50 je Aufruf
    public function lizenzenNachladen(array $params): void
    {
        $user      = Auth::required();
        $eintraege = $this->jsonBody()['eintraege'] ?? [];
        if (!is_array($eintraege) || $eintraege === []) {
            Response::error('Keine Einträge übergeben.', 422);
        }
        if (count($eintraege) > LizenzService::MAX_JE_ABFRAGE) {
            Response::error('Höchstens ' . LizenzService::MAX_JE_ABFRAGE . ' Einträge je Aufruf.', 422);
        }

        try {
            $ergebnis = (new LizenzService())->nachladen($eintraege, $user['benutzername']);
        } catch (FotoException $e) {
            Logger::get()->warning('Lizenzen nachladen abgebrochen', ['fehler' => $e->getMessage(), 'code' => $e->getCode()]);
            Response::error($e->getMessage(), $e->getCode() ?: 502);
        }

        foreach ($ergebnis as $e) {
            if (in_array($e['ergebnis'], ['aktualisiert', 'eigen'], true)) {
                AuditRepository::log($user['benutzername'], 'LIZENZ', $e['typ'] === 'stein' ? 'stolpersteine' : 'verlegeort_fotos', $e['id'], null, $e);
            }
        }
        Response::success($ergebnis);
    }

    // GET /website/quellen
    public function quellen(array $params): void
    {
        Auth::required();
        $quellen = $this->pdo->query(
            "SELECT q.*, (SELECT COUNT(*) FROM dokumente d WHERE d.quelle = q.domain) AS dokumente,
                    (SELECT COUNT(*) FROM personen_nachweise n WHERE n.quelle_id = q.id) AS nachweise
             FROM quellen q ORDER BY q.domain"
        )->fetchAll();
        // Domains aus Dokumenten, für die noch kein Anzeigename gepflegt ist
        $ohne = $this->pdo->query(
            "SELECT d.quelle AS domain, COUNT(*) AS dokumente FROM dokumente d
             WHERE d.quelle IS NOT NULL AND d.quelle <> '' AND NOT EXISTS (SELECT 1 FROM quellen q WHERE q.domain = d.quelle)
             GROUP BY d.quelle ORDER BY d.quelle"
        )->fetchAll();
        Response::success(['quellen' => $quellen, 'ohne_anzeigename' => $ohne]);
    }

    // POST /website/quellen
    public function quelleAnlegen(array $params): void
    {
        $user  = Auth::required();
        $daten = $this->quelleDaten();
        try {
            $this->pdo->prepare('INSERT INTO quellen (domain, anzeigename, url, url_muster, nutzungshinweis) VALUES (?, ?, ?, ?, ?)')
                ->execute([$daten['domain'], $daten['anzeigename'], $daten['url'], $daten['url_muster'], $daten['nutzungshinweis']]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                Response::error('Für diese Domain gibt es schon einen Eintrag.', 409);
            }
            throw $e;
        }
        $id = (int) $this->pdo->lastInsertId();
        AuditRepository::log($user['benutzername'], 'INSERT', 'quellen', $id, null, $daten);
        Logger::get()->info('Quelle angelegt', ['id' => $id, 'domain' => $daten['domain']]);
        Response::created(['id' => $id] + $daten);
    }

    // PUT /website/quellen/{id}
    public function quelleAendern(array $params): void
    {
        $user  = Auth::required();
        $id    = $this->intParam($params, 'id');
        $daten = $this->quelleDaten();
        $alt   = $this->pdo->prepare('SELECT * FROM quellen WHERE id = ?');
        $alt->execute([$id]);
        $alt = $alt->fetch();
        if (!$alt) {
            Response::error('Quelle nicht gefunden.', 404);
        }
        $this->pdo->prepare('UPDATE quellen SET domain = ?, anzeigename = ?, url = ?, url_muster = ?, nutzungshinweis = ? WHERE id = ?')
            ->execute([$daten['domain'], $daten['anzeigename'], $daten['url'], $daten['url_muster'], $daten['nutzungshinweis'], $id]);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'quellen', $id, $alt, $daten);
        Logger::get()->info('Quelle geändert', ['id' => $id, 'domain' => $daten['domain']]);
        Response::success(['id' => $id] + $daten);
    }

    // DELETE /website/quellen/{id}
    public function quelleLoeschen(array $params): void
    {
        $user = Auth::required();
        $id   = $this->intParam($params, 'id');
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM personen_nachweise WHERE quelle_id = ?');
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() > 0) {
            Logger::get()->warning('Quelle mit Nachweisen nicht gelöscht', ['id' => $id]);
            Response::error('Die Quelle wird von Nachweisen bei Personen verwendet und kann nicht gelöscht werden.', 409);
        }
        $stmt = $this->pdo->prepare('DELETE FROM quellen WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            Response::error('Quelle nicht gefunden.', 404);
        }
        AuditRepository::log($user['benutzername'], 'DELETE', 'quellen', $id);
        Logger::get()->info('Quelle gelöscht', ['id' => $id]);
        Response::noContent();
    }

    // GET /website/hinweise?status=neu
    public function hinweise(array $params): void
    {
        Auth::required();
        \Stolpersteine\Website\Formularschutz::hinweiseAufraeumen($this->pdo);
        $status = $this->queryParam('status');
        $sql = "SELECT h.*, CONCAT_WS(' ', p.vorname, p.nachname) AS person, CONCAT_WS(' ', str.name, v.hausnummer_aktuell) AS ort
                FROM hinweise h
                LEFT JOIN stolpersteine s ON s.id = h.stolperstein_id
                LEFT JOIN personen p ON p.id = s.person_id
                LEFT JOIN verlegeorte v ON v.id = COALESCE(h.verlegeort_id, s.verlegeort_id)
                LEFT JOIN adress_lokationen al ON al.id = v.adress_lokation_id
                LEFT JOIN strassen str ON str.id = al.strasse_id";
        $werte = [];
        if (in_array($status, ['neu', 'erledigt'], true)) {
            $sql    .= ' WHERE h.status = ?';
            $werte[] = $status;
        }
        $sql .= ' ORDER BY h.status = "neu" DESC, h.erstellt_am DESC LIMIT 500';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($werte);
        $zeilen = $stmt->fetchAll();
        foreach ($zeilen as &$z) {
            unset($z['ip_hash']);
        }
        Response::success($zeilen);
    }

    // PUT /website/hinweise/{id}  {status: 'neu'|'erledigt'}
    public function hinweisStatus(array $params): void
    {
        $user   = Auth::required();
        $id     = $this->intParam($params, 'id');
        $status = (string) ($this->jsonBody()['status'] ?? '');
        if (!in_array($status, ['neu', 'erledigt'], true)) {
            Response::error('Ungültiger Status.', 422);
        }
        $stmt = $this->pdo->prepare(
            "UPDATE hinweise SET status = ?, erledigt_am = IF(? = 'erledigt', NOW(), NULL), erledigt_von = IF(? = 'erledigt', ?, NULL) WHERE id = ?"
        );
        $stmt->execute([$status, $status, $status, $user['benutzername'], $id]);
        if ($stmt->rowCount() === 0) {
            $pruef = $this->pdo->prepare('SELECT 1 FROM hinweise WHERE id = ?');
            $pruef->execute([$id]);
            if (!$pruef->fetchColumn()) {
                Response::error('Hinweis nicht gefunden.', 404);
            }
        }
        AuditRepository::log($user['benutzername'], 'UPDATE', 'hinweise', $id, null, ['status' => $status]);
        Logger::get()->info('Hinweis-Status geändert', ['id' => $id, 'status' => $status]);
        Response::success(['id' => $id, 'status' => $status]);
    }

    // GET /website/bilder — Startbild, Bild je Stadtteil und alle zeigbaren Fotos zur Auswahl
    public function bilder(array $params): void
    {
        Auth::required();
        $repo  = new OeffentlichRepository();
        $start = $this->pdo->query("SELECT wert FROM konfiguration WHERE schluessel = 'startseite_ortfoto_id'")->fetchColumn();
        $daten = [
            'startbild_id' => $start !== false && $start !== null && $start !== '' ? (int) $start : null,
            'stadtteile'   => array_map(fn($r) => [
                'id'                  => (int) $r['id'],
                'name'                => $r['name'],
                'website_foto_id'     => $r['website_foto_id'] !== null ? (int) $r['website_foto_id'] : null,
                'automatisch_foto_id' => $r['automatisch_foto_id'] !== null ? (int) $r['automatisch_foto_id'] : null,
            ], $repo->stadtteilBilder()),
            'fotos'        => array_map(fn($f) => $f + ['id' => (int) $f['id']], $repo->zeigbareOrtfotos()),
        ];
        Logger::get()->debug('Website-Bilder geladen', ['fotos' => count($daten['fotos']), 'stadtteile' => count($daten['stadtteile'])]);
        Response::success($daten);
    }

    // PUT /website/startbild  {foto_id: 14 | null}
    public function startbildSetzen(array $params): void
    {
        $user   = Auth::requireAdmin();
        $fotoId = $this->fotoIdAusBody();
        $alt    = $this->pdo->query("SELECT wert FROM konfiguration WHERE schluessel = 'startseite_ortfoto_id'")->fetchColumn();

        $this->pdo->prepare("UPDATE konfiguration SET wert = ? WHERE schluessel = 'startseite_ortfoto_id'")
            ->execute([$fotoId !== null ? (string) $fotoId : null]);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'konfiguration', 0,
            ['startseite_ortfoto_id' => $alt], ['startseite_ortfoto_id' => $fotoId]);
        Logger::get()->info('Startbild der Website geändert', ['foto_id' => $fotoId, 'benutzer' => $user['benutzername']]);
        Response::success(['startbild_id' => $fotoId]);
    }

    // PUT /website/stadtteile/{id}/foto  {foto_id: 14 | null}  — null = automatisch
    public function stadtteilFotoSetzen(array $params): void
    {
        $user = Auth::requireAdmin();
        $id   = $this->intParam($params, 'id');
        $stmt = $this->pdo->prepare('SELECT website_foto_id FROM stadtteile WHERE id = ?');
        $stmt->execute([$id]);
        $alt = $stmt->fetch();
        if ($alt === false) {
            Response::error('Stadtteil nicht gefunden.', 404);
        }
        $fotoId = $this->fotoIdAusBody($id);

        $this->pdo->prepare('UPDATE stadtteile SET website_foto_id = ? WHERE id = ?')->execute([$fotoId, $id]);
        AuditRepository::log($user['benutzername'], 'UPDATE', 'stadtteile', $id, $alt, ['website_foto_id' => $fotoId]);
        Logger::get()->info('Stadtteil-Bild der Website geändert', ['stadtteil_id' => $id, 'foto_id' => $fotoId, 'benutzer' => $user['benutzername']]);
        Response::success(['id' => $id, 'website_foto_id' => $fotoId]);
    }

    /**
     * foto_id aus dem Body: null erlaubt, sonst muss die Website das Foto zeigen dürfen
     * (eigenes Foto oder Lizenz, Ort mit freigegebenem Stein) und es im Stadtteil liegen.
     */
    private function fotoIdAusBody(?int $stadtteilId = null): ?int
    {
        $body = $this->jsonBody();
        if (!array_key_exists('foto_id', $body)) {
            Response::error('foto_id fehlt (Zahl oder null).', 422);
        }
        if ($body['foto_id'] === null || $body['foto_id'] === '') {
            return null;
        }
        $fotoId = (int) $body['foto_id'];
        $passend = array_filter((new OeffentlichRepository())->zeigbareOrtfotos(), fn($f) => (int) $f['id'] === $fotoId
            && ($stadtteilId === null || (int) $f['stadtteil_id'] === $stadtteilId));
        if ($passend === []) {
            Logger::get()->warning('Website-Bild abgelehnt', ['foto_id' => $fotoId, 'stadtteil_id' => $stadtteilId]);
            Response::error($stadtteilId === null
                ? 'Dieses Foto kann die Website nicht zeigen (keine Lizenzangabe oder kein freigegebener Stein am Ort).'
                : 'Dieses Foto gehört nicht zu einem Verlegeort im Stadtteil oder kann nicht gezeigt werden.', 422);
        }
        return $fotoId;
    }

    // GET /website/qrcode/{id} — QR-Code (SVG) für die Verlegeort-Seite
    public function qrcode(array $params): void
    {
        Auth::required();
        $id   = $this->intParam($params, 'id');
        $stmt = $this->pdo->prepare('SELECT id FROM verlegeorte WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) {
            Response::error('Verlegeort nicht gefunden.', 404);
        }
        $basis = self::websiteUrl();
        if ($basis === '') {
            Logger::get()->error('QR-Code: keine Website-Adresse konfiguriert');
            Response::error('Keine Website-Adresse konfiguriert (app.website_url).', 500);
        }
        $url = $basis . '/ort/' . $id;
        $svg = self::qrSvg($url);
        Logger::get()->info('QR-Code erzeugt', ['verlegeort_id' => $id, 'url' => $url]);

        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="qr-verlegeort-' . $id . '.svg"');
        echo $svg;
        exit;
    }

    /** QR-Code als SVG-Markup (auch für die Druckansicht der Website) */
    public static function qrSvg(string $daten): string
    {
        $optionen = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64'    => false,
            'eccLevel'        => EccLevel::M,
            'addQuietzone'    => true,
            'svgAddXmlHeader' => true,
            'drawLightModules'=> false,
        ]);
        return (new QRCode($optionen))->render($daten);
    }

    private function quelleDaten(): array
    {
        $body   = $this->jsonBody();
        $domain = mb_strtolower(trim((string) ($body['domain'] ?? '')));
        $domain = preg_replace('#^(https?://)?(www\.)?#', '', $domain);
        $domain = rtrim((string) $domain, '/');
        $name   = trim((string) ($body['anzeigename'] ?? ''));
        if ($domain === '' || $name === '') {
            Response::error('Domain und Anzeigename sind Pflichtfelder.', 422);
        }
        $url = trim((string) ($body['url'] ?? ''));
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            Response::error('Die URL muss mit http:// oder https:// beginnen.', 422);
        }
        $hinweis = trim((string) ($body['nutzungshinweis'] ?? ''));
        $muster  = trim((string) ($body['url_muster'] ?? ''));
        if ($muster !== '' && (!preg_match('#^https?://#i', $muster) || !str_contains($muster, '{id}'))) {
            Response::error('Das Linkmuster muss mit http:// oder https:// beginnen und {id} enthalten.', 422);
        }
        return [
            'domain'          => mb_substr($domain, 0, 191),
            'anzeigename'     => mb_substr($name, 0, 255),
            'url'             => $url !== '' ? mb_substr($url, 0, 255) : null,
            'url_muster'      => $muster !== '' ? mb_substr($muster, 0, 255) : null,
            'nutzungshinweis' => $hinweis !== '' ? $hinweis : null,
        ];
    }
}
