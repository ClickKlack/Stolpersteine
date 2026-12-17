<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

use PDO;
use Stolpersteine\Config\Config;
use Stolpersteine\Config\Database;
use Stolpersteine\Config\Logger;
use Stolpersteine\Website\Konfig;

/**
 * Letzte eigene Bearbeitung jeder Stolpersteinliste auf Wikipedia („Stichtag“ für das Änderungsprotokoll:
 * was hat sich seit dem letzten Hochladen geändert?).
 *
 * Benutzername: config.php → wikipedia.benutzer, sonst der Kontoname aus commons.bot_user (vor dem „@“).
 * Quelle: list=usercontribs (Artikelnamensraum, neueste zuerst) bis alle Listen gefunden sind.
 * Ergebnis 15 Minuten zwischengespeichert.
 */
final class WikipediaStichtage
{
    private const API = 'https://de.wikipedia.org/w/api.php';
    private const USER_AGENT = 'Stolpersteine-Verwaltung/1.0 (https://github.com/stolpersteine)';
    private const CACHE_SEKUNDEN = 900;
    private const MAX_ABRUFE = 10;   // je 500 Beiträge

    /** @var callable(array): ?array API-Aufruf, im Test ersetzbar */
    private $api;
    private ?string $benutzer;
    private bool $cache;

    /** $api/$benutzer nur für Tests; mit eigener API wird nicht zwischengespeichert */
    public function __construct(?callable $api = null, ?string $benutzer = null)
    {
        $this->cache    = $api === null;
        $this->api      = $api ?? fn(array $p): ?array => $this->abrufen($p);
        $this->benutzer = $benutzer ?? self::benutzer();
    }

    public static function benutzer(): ?string
    {
        $wp = (array) Config::get('wikipedia', []);
        if (!empty($wp['benutzer'])) {
            return trim((string) $wp['benutzer']);
        }
        $bot = (string) (((array) Config::get('commons', []))['bot_user'] ?? '');
        $name = trim(explode('@', $bot)[0]);
        return $name !== '' ? $name : null;
    }

    /**
     * @return array{benutzer: ?string, stadtteile: list<array{stadtteil_id: int, name: string, lemma: string, zuletzt: ?string}>, fehler: ?string}
     *         zuletzt: UTC „JJJJ-MM-TT hh:mm:ss“, null = nie bearbeitet (in den durchsuchten Beiträgen)
     */
    public function ermitteln(bool $neu = false): array
    {
        $benutzer = $this->benutzer;
        $listen = Database::connection()->query(
            "SELECT id, name, wikipedia_stolpersteine FROM stadtteile
             WHERE wikipedia_stolpersteine IS NOT NULL AND wikipedia_stolpersteine <> '' ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);

        if ($benutzer === null) {
            return ['benutzer' => null, 'stadtteile' => [], 'fehler' => 'Kein Wikipedia-Benutzer konfiguriert (config.php: wikipedia.benutzer oder commons.bot_user).'];
        }

        $cache = Konfig::cacheDir() . '/wikipedia_stichtage.json';
        if ($this->cache && !$neu && is_file($cache) && time() - filemtime($cache) < self::CACHE_SEKUNDEN) {
            $daten = json_decode((string) file_get_contents($cache), true);
            if (is_array($daten) && ($daten['benutzer'] ?? null) === $benutzer) {
                return $daten;
            }
        }

        $gesucht = [];
        foreach ($listen as $l) {
            $gesucht[self::norm($l['wikipedia_stolpersteine'])] = null;
        }
        $fehler = null;
        $weiter = [];
        for ($i = 0; $i < self::MAX_ABRUFE && in_array(null, $gesucht, true); $i++) {
            $antwort = ($this->api)([
                'action' => 'query', 'list' => 'usercontribs', 'ucuser' => $benutzer, 'ucnamespace' => 0,
                'ucprop' => 'title|timestamp', 'uclimit' => 500,
            ] + $weiter);
            if ($antwort === null) {
                $fehler = 'Wikipedia nicht erreichbar.';
                break;
            }
            foreach ($antwort['query']['usercontribs'] ?? [] as $b) {
                $t = self::norm((string) $b['title']);
                if (array_key_exists($t, $gesucht) && $gesucht[$t] === null) {
                    $gesucht[$t] = str_replace(['T', 'Z'], [' ', ''], (string) $b['timestamp']);
                }
            }
            if (empty($antwort['continue'])) {
                break;
            }
            $weiter = $antwort['continue'];
        }

        $daten = [
            'benutzer'   => $benutzer,
            'stadtteile' => array_map(static fn(array $l): array => [
                'stadtteil_id' => (int) $l['id'], 'name' => $l['name'], 'lemma' => $l['wikipedia_stolpersteine'],
                'zuletzt' => $gesucht[self::norm($l['wikipedia_stolpersteine'])] ?? null,
            ], $listen),
            'fehler'     => $fehler,
        ];
        if ($fehler === null && $this->cache) {
            @mkdir(dirname($cache), 0775, true);
            @file_put_contents($cache, json_encode($daten, JSON_UNESCAPED_UNICODE));
        }
        Logger::get()->info('Wikipedia-Stichtage ermittelt', ['listen' => count($listen), 'gefunden' => count(array_filter($gesucht)), 'fehler' => $fehler]);
        return $daten;
    }

    private static function norm(string $titel): string
    {
        return str_replace('_', ' ', trim($titel));
    }

    private function abrufen(array $parameter): ?array
    {
        $ch = curl_init(self::API . '?' . http_build_query($parameter + ['format' => 'json', 'formatversion' => 2]));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_USERAGENT      => self::USER_AGENT,
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false || $http !== 200) {
            Logger::get()->warning('Wikipedia-API nicht erreichbar', ['http' => $http, 'aktion' => 'usercontribs']);
            return null;
        }
        $daten = json_decode((string) $body, true);
        return is_array($daten) ? $daten : null;
    }
}
