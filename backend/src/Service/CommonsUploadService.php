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
            Logger::get()->error('Commons-Upload fehlgeschlagen', ['datei' => $dateiname, 'fehler' => $d['error']]);
            if (($d['error']['code'] ?? '') === 'permissiondenied') {
                throw new FotoException($this->rechteHinweis(), 403);
            }
            throw new FotoException('Commons-Upload fehlgeschlagen: ' . ($d['error']['info'] ?? $d['error']['code'] ?? 'unbekannt'), 502);
        }
        $u = $d['upload'] ?? [];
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
            Logger::get()->error('Commons-Bearbeitung fehlgeschlagen', ['seite' => $titel, 'antwort' => $d['error'] ?? $d['edit'] ?? $d]);
            if (($d['error']['code'] ?? '') === 'permissiondenied') {
                throw new FotoException($this->rechteHinweis(), 403);
            }
            throw new FotoException('Commons-Seite „' . $titel . '“ konnte nicht gespeichert werden: ' . ($d['error']['info'] ?? 'unbekannt'), 502);
        }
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
