<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use CURLFile;
use Stolpersteine\Config\Config;
use Stolpersteine\Config\Logger;

/**
 * Schreibender Zugriff auf Wikimedia Commons per BotPassword (Spezial:BotPasswords).
 *
 * Konfiguration (config.php, Abschnitt 'commons'):
 *   api_url       z. B. https://commons.wikimedia.org/w/api.php (zum Testen: Beta-Commons)
 *   bot_user      "Benutzername@BotName"
 *   bot_password  das erzeugte Bot-Passwort
 *   …             siehe config.example.php
 *
 * Warnungen von Commons (exists, duplicate, was-deleted …) werden nie still übergangen:
 * ignorewarnings nur, wenn der Aufrufer es nach Rückfrage ausdrücklich verlangt.
 */
class CommonsUploadService
{
    public const STANDARD_API = 'https://commons.wikimedia.org/w/api.php';

    /** Zuletzt erkannte IP-Sperre des Servers (damit die App gleich den Browser-Weg anbietet) */
    private const SPERR_DATEI = __DIR__ . '/../../../storage/commons-sperre.json';

    private array $cfg;
    private string $api;
    private string $cookieDatei;
    private bool $angemeldet = false;

    public function __construct(?array $cfg = null)
    {
        $this->cfg  = $cfg ?? self::konfiguration();
        $this->api  = $this->cfg['api_url'] ?? self::STANDARD_API;
        $this->cookieDatei = tempnam(sys_get_temp_dir(), 'commons_');
    }

    public function __destruct()
    {
        if (is_file($this->cookieDatei)) {
            unlink($this->cookieDatei);
        }
    }

    /** Abschnitt 'commons' aus der Konfiguration (leeres Array, wenn nicht vorhanden) */
    public static function konfiguration(): array
    {
        return (array) Config::get('commons', []);
    }

    /** Sind Zugangsdaten eingetragen? */
    public static function eingerichtet(): bool
    {
        $c = self::konfiguration();
        return !empty($c['bot_user']) && !empty($c['bot_password']);
    }

    /** Benutzername ohne BotName ("Adnon@Stolpersteine" → "Adnon") */
    public static function benutzer(): ?string
    {
        $u = self::konfiguration()['bot_user'] ?? '';
        return $u !== '' ? explode('@', $u)[0] : null;
    }

    public function apiUrl(): string
    {
        return $this->api;
    }

    /** Existieren diese Seiten (Dateien, Kategorien)? Titel → bool; ohne Anmeldung */
    public function seitenExistieren(array $titel): array
    {
        $titel = array_values(array_unique(array_filter($titel)));
        if ($titel === []) {
            return [];
        }
        $ergebnis = [];
        foreach (array_chunk($titel, 50) as $teil) {
            $d = $this->anfrage(['action' => 'query', 'titles' => implode('|', $teil)]);
            // Normalisierte Titel (Unterstrich → Leerzeichen …) auf die Eingabe zurückführen
            $normal = [];
            foreach ($d['query']['normalized'] ?? [] as $n) {
                $normal[$n['to']] = $n['from'];
            }
            foreach ($d['query']['pages'] ?? [] as $p) {
                $ergebnis[$normal[$p['title']] ?? $p['title']] = !isset($p['missing']) && !isset($p['invalid']);
            }
        }
        return $ergebnis;
    }

    /** Kategorien (ohne versteckte) bestimmter Dateien: Datei-Titel → [Kategorie-Titel] */
    public function kategorienVon(array $dateiTitel): array
    {
        $dateiTitel = array_values(array_unique(array_filter($dateiTitel)));
        $ergebnis = [];
        foreach (array_chunk($dateiTitel, 50) as $teil) {
            $d = $this->anfrage([
                'action' => 'query', 'titles' => implode('|', $teil),
                'prop' => 'categories', 'clshow' => '!hidden', 'cllimit' => 'max',
            ]);
            foreach ($d['query']['pages'] ?? [] as $p) {
                $ergebnis[$p['title']] = array_column($p['categories'] ?? [], 'title');
            }
        }
        return $ergebnis;
    }

    /** Anmeldung per BotPassword */
    public function anmelden(): void
    {
        if ($this->angemeldet) {
            return;
        }
        if (!self::eingerichtet()) {
            throw new FotoException('Commons-Upload ist nicht eingerichtet (config.php → commons.bot_user / bot_password).', 503);
        }
        $token = $this->anfrage(['action' => 'query', 'meta' => 'tokens', 'type' => 'login'])['query']['tokens']['logintoken'] ?? null;
        if (!$token) {
            throw new FotoException('Commons: Login-Token nicht erhalten.', 502);
        }
        $d = $this->anfrage([
            'action'     => 'login',
            'lgname'     => $this->cfg['bot_user'],
            'lgpassword' => $this->cfg['bot_password'],
            'lgtoken'    => $token,
        ], true);
        if (($d['login']['result'] ?? '') !== 'Success') {
            Logger::get()->warning('Commons-Login fehlgeschlagen', ['api' => $this->api, 'user' => $this->cfg['bot_user'], 'ergebnis' => $d['login'] ?? $d]);
            throw new FotoException('Commons-Anmeldung fehlgeschlagen: ' . ($d['login']['reason'] ?? $d['login']['result'] ?? 'unbekannt'), 502);
        }
        $this->angemeldet = true;
        Logger::get()->info('Commons-Login', ['api' => $this->api, 'user' => $d['login']['lgusername'] ?? null]);
    }

    /**
     * Datei hochladen.
     * @return array{ergebnis: string, dateiname: ?string, warnungen: array}
     *         ergebnis 'Success' oder 'Warning' (dann nichts hochgeladen, warnungen gefüllt)
     */
    public function hochladen(string $pfad, string $dateiname, string $text, string $kommentar, bool $warnungenIgnorieren = false): array
    {
        $this->anmelden();
        $csrf = $this->anfrage(['action' => 'query', 'meta' => 'tokens'])['query']['tokens']['csrftoken'] ?? null;
        if (!$csrf || $csrf === '+\\') {
            throw new FotoException('Commons: kein Bearbeitungs-Token (Anmeldung abgelaufen?).', 502);
        }

        $felder = [
            'action'   => 'upload',
            'filename' => $dateiname,
            'text'     => $text,
            'comment'  => $kommentar,
            'token'    => $csrf,
            'file'     => new CURLFile($pfad, mime_content_type($pfad) ?: 'image/jpeg', $dateiname),
        ];
        if ($warnungenIgnorieren) {
            $felder['ignorewarnings'] = 1;
        }
        $d = $this->anfrage($felder, true, 300);

        if (isset($d['error'])) {
            $this->sperrePruefen($d['error']);
            Logger::get()->error('Commons-Upload fehlgeschlagen', ['datei' => $dateiname, 'fehler' => $d['error']]);
            if (($d['error']['code'] ?? '') === 'permissiondenied') {
                throw new FotoException($this->rechteHinweis(), 403);
            }
            throw new FotoException('Commons-Upload fehlgeschlagen: ' . ($d['error']['info'] ?? $d['error']['code'] ?? 'unbekannt'), 502);
        }
        $u = $d['upload'] ?? [];
        self::sperreVergessen();
        return [
            'ergebnis'  => $u['result'] ?? 'Unbekannt',
            'dateiname' => $u['filename'] ?? null,
            'warnungen' => $u['warnings'] ?? [],
        ];
    }

    /** Aktueller Wikitext einer Seite samt Zeitstempeln für die Konfliktprüfung beim Speichern */
    public function seiteLesen(string $titel): ?array
    {
        $d = $this->anfrage([
            'action' => 'query', 'titles' => $titel, 'prop' => 'revisions',
            'rvprop' => 'content|timestamp', 'rvslots' => 'main', 'curtimestamp' => 1,
        ]);
        $p = $d['query']['pages'][0] ?? null;
        if ($p === null || isset($p['missing'])) {
            return null;
        }
        $rev = $p['revisions'][0] ?? [];
        return [
            'text'           => $rev['slots']['main']['content'] ?? '',
            'basetimestamp'  => $rev['timestamp'] ?? null,
            'starttimestamp' => $d['curtimestamp'] ?? null,
        ];
    }

    /** Vorhandene Seite speichern (nie neu anlegen; Bearbeitungskonflikt wird gemeldet) */
    public function bearbeiten(string $titel, string $text, string $zusammenfassung, array $stand): void
    {
        $this->anmelden();
        $csrf = $this->anfrage(['action' => 'query', 'meta' => 'tokens'])['query']['tokens']['csrftoken'] ?? null;
        $d = $this->anfrage([
            'action'         => 'edit',
            'title'          => $titel,
            'text'           => $text,
            'summary'        => $zusammenfassung,
            'nocreate'       => 1,
            'basetimestamp'  => $stand['basetimestamp'],
            'starttimestamp' => $stand['starttimestamp'],
            'token'          => $csrf,
        ], true);
        if (isset($d['error']) || ($d['edit']['result'] ?? '') !== 'Success') {
            if (isset($d['error'])) {
                $this->sperrePruefen($d['error']);
            }
            Logger::get()->error('Commons-Bearbeitung fehlgeschlagen', ['seite' => $titel, 'antwort' => $d['error'] ?? $d['edit'] ?? $d]);
            if (($d['error']['code'] ?? '') === 'permissiondenied') {
                throw new FotoException($this->rechteHinweis(), 403);
            }
            throw new FotoException('Commons-Seite „' . $titel . '“ konnte nicht gespeichert werden: ' . ($d['error']['info'] ?? 'unbekannt'), 502);
        }
    }

    /**
     * Gemerkte Sperre, solange sie gilt (Ablauf unbekannt: 7 Tage ab Erkennung), sonst null.
     * @return array{ip: ?string, bereich: ?string, bis: ?string, bis_datum: ?string, global: bool, grund: ?string, erkannt: string}|null
     */
    public static function bekannteSperre(): ?array
    {
        if (!is_file(self::SPERR_DATEI)) {
            return null;
        }
        $s = json_decode((string) file_get_contents(self::SPERR_DATEI), true);
        if (!is_array($s)) {
            return null;
        }
        $grenze = $s['bis_datum'] ?? date('Y-m-d', strtotime(($s['erkannt'] ?? 'now') . ' +7 days'));
        return $grenze >= date('Y-m-d') ? $s : null;
    }

    /** Gemerkte Sperre vergessen (z. B. nach erfolgreichem Schreibzugriff) */
    public static function sperreVergessen(): void
    {
        if (is_file(self::SPERR_DATEI)) {
            @unlink(self::SPERR_DATEI);
            Logger::get()->info('Commons: gemerkte IP-Sperre entfernt (Schreibzugriff klappt wieder)');
        }
    }

    /** Verständliche Meldung zu einer Sperre (für Exceptions und die Upload-Vorschau) */
    public static function sperreMeldung(array $s): string
    {
        $wo = $s['ip'] ? ' (IP ' . $s['ip'] . ($s['bereich'] ? ', gesperrter Bereich ' . $s['bereich'] : '') . ')' : '';
        $bis = $s['bis'] ? ' bis ' . $s['bis'] : '';
        return 'Commons nimmt von diesem Server keine Uploads und Bearbeitungen an: Die Adresse des Hosters' . $wo
             . ' ist bei Wikimedia ' . ($s['global'] ? 'in allen Wikis ' : '') . 'gesperrt' . $bis
             . ($s['grund'] ? ' („' . $s['grund'] . '“)' : '') . '. Das betrifft nicht dein Konto. '
             . 'Lade das Foto stattdessen über deinen Browser hoch – die App bereitet alles vor.';
    }

    /** Wirft CommonsSperreException, wenn der API-Fehler eine IP-/Kontosperre ist */
    private function sperrePruefen(array $fehler): void
    {
        $s = self::sperreAuswerten($fehler);
        if ($s === null) {
            return;
        }
        @file_put_contents(self::SPERR_DATEI, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        Logger::get()->warning('Commons: Server-IP gesperrt', $s);
        throw new CommonsSperreException(self::sperreMeldung($s), $s);
    }

    /** API-Fehler → Sperr-Angaben (IP, Bereich, Ablauf, Grund) oder null, wenn es keine Sperre ist */
    public static function sperreAuswerten(array $fehler): ?array
    {
        $code = (string) ($fehler['code'] ?? '');
        $info = (string) ($fehler['info'] ?? '');
        if (!preg_match('/block/i', $code) && !preg_match('/Global[ _]blocks|IP-Adresse.{0,80}gesperrt|IP address.{0,80}blocked/is', $info)) {
            return null;
        }
        // Wikitext der Meldung in lesbaren Text wandeln
        $text = preg_replace(['/\[\[[^\]|]*\|([^\]]*)\]\]/', '/\[\[([^\]]*)\]\]/', "/'''?/"], ['$1', '$1', ''], $info) ?? $info;

        preg_match('/(?:IP-Adresse ist|IP address is)\s+([0-9a-f.:]+[0-9a-f])/i', $text, $ip);
        preg_match('/(?:gesperrte Bereich ist|blocked range is)\s+([0-9a-f.:]+\/\d+)/i', $text, $bereich);
        preg_match('/(?:Ablauf der Sperre|Expiration of block|Expiry of block)\s*:\s*([^*\n]+?)\s*(?:\*|$|Deine|Your)/i', $text, $bis);
        preg_match('/(?:Begründung lautet|reason given is)\s*:?\s*(.+?)(?::\s*See|\s*\*|$)/i', $text, $grund);

        return [
            'ip'        => $ip[1] ?? null,
            'bereich'   => $bereich[1] ?? null,
            'bis'       => isset($bis[1]) ? trim(preg_replace('/^\d{1,2}:\d{2},?\s*/', '', $bis[1])) : null,
            'bis_datum' => isset($bis[1]) ? self::datumLesen($bis[1]) : null,
            'global'    => str_contains($code, 'global') || stripos($text, 'Wikimedia') !== false,
            'grund'     => isset($grund[1]) ? trim($grund[1], " .") : null,
            'code'      => $code,
            'erkannt'   => date('Y-m-d H:i:s'),
        ];
    }

    /** "13:19, 27. Mai 2030" / "13:19, 27 May 2030" → "2030-05-27" */
    private static function datumLesen(string $text): ?string
    {
        $monate = ['jan' => 1, 'feb' => 2, 'mär' => 3, 'mar' => 3, 'apr' => 4, 'mai' => 5, 'may' => 5, 'jun' => 6,
                   'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'dez' => 12, 'dec' => 12];
        if (preg_match('/(\d{1,2})\.?\s+([[:alpha:]äÄ]{3})\w*\.?\s+(\d{4})/u', $text, $m)) {
            $mon = $monate[mb_strtolower($m[2])] ?? null;
            return $mon ? sprintf('%04d-%02d-%02d', $m[3], $mon, $m[1]) : null;
        }
        return null;
    }

    /** Verständliche Meldung, welche Rechte der angemeldeten Sitzung (Bot-Passwort) fehlen */
    private function rechteHinweis(): string
    {
        try {
            $info   = $this->anfrage(['action' => 'query', 'meta' => 'userinfo', 'uiprop' => 'rights'])['query']['userinfo'] ?? [];
            $rechte = $info['rights'] ?? [];
        } catch (FotoException) {
            $rechte = null;
        }
        $fehlt = $rechte === null ? [] : array_values(array_diff(['upload', 'createpage', 'edit'], $rechte));
        Logger::get()->warning('Commons: Rechte fehlen', ['user' => $info['name'] ?? null, 'fehlend' => $fehlt]);
        $text = 'Commons verweigert den Upload. Dem Bot-Passwort fehlen Rechte – unter Spezial:BotPasswords beim Bot '
              . '„Neue Dateien hochladen“, „Vorhandene Seiten bearbeiten“ und „Seiten erstellen, bearbeiten und verschieben“ anhaken '
              . '(englisch: Upload new files, Edit existing pages, Create, edit, and move pages; das Passwort bleibt gleich).';
        return $fehlt !== [] ? $text . ' Fehlend: ' . implode(', ', $fehlt) . '.' : $text;
    }

    private function anfrage(array $felder, bool $post = false, int $timeout = 20): array
    {
        $felder += ['format' => 'json', 'formatversion' => 2];
        $ch = curl_init();
        $optionen = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => $this->cfg['user_agent'] ?? 'Stolpersteine-App/1.0',
            CURLOPT_COOKIEJAR      => $this->cookieDatei,
            CURLOPT_COOKIEFILE     => $this->cookieDatei,
        ];
        if ($post) {
            $optionen[CURLOPT_URL]        = $this->api;
            $optionen[CURLOPT_POST]       = true;
            // Mit Datei: multipart; sonst urlencoded (Passwort nicht in der URL)
            $mitDatei = array_filter($felder, fn($v) => $v instanceof CURLFile) !== [];
            $optionen[CURLOPT_POSTFIELDS] = $mitDatei ? $felder : http_build_query($felder);
        } else {
            // Lesende Abfragen nie aus dem Wikimedia-CDN-Cache (sonst bis zu 1 h veraltet;
            // maxage=0 allein reicht nicht, eine eindeutige requestid erzwingt eine frische Antwort)
            $felder += ['maxage' => 0, 'smaxage' => 0, 'requestid' => bin2hex(random_bytes(6))];
            $optionen[CURLOPT_URL] = $this->api . '?' . http_build_query($felder);
        }
        curl_setopt_array($ch, $optionen);
        $antwort = curl_exec($ch);
        $status  = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($antwort === false || $status >= 500) {
            Logger::get()->error('Commons-API nicht erreichbar', ['api' => $this->api, 'status' => $status, 'fehler' => curl_error($ch)]);
            throw new FotoException('Wikimedia Commons ist nicht erreichbar.', 502);
        }
        $d = json_decode((string) $antwort, true);
        if (!is_array($d)) {
            throw new FotoException('Unerwartete Antwort von Commons.', 502);
        }
        return $d;
    }
}
