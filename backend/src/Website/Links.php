<?php

declare(strict_types=1);

namespace Stolpersteine\Website;

/**
 * Kanonische URLs der Website. Maßgeblich ist immer die ID, der Slug ist Beiwerk.
 */
final class Links
{
    public static function stein(array $s): string
    {
        $slug = Format::slug(Format::name($s));
        return '/stein/' . (int) ($s['id']) . ($slug !== '' ? '-' . $slug : '');
    }

    /** Personenseite (nur für Personen mit mehreren Einträgen oder nur auf Schwellen genannt) */
    public static function person(array $p, string $idFeld = 'person_id'): string
    {
        $slug = Format::slug(Format::name(['typ' => 'stein'] + $p));
        return '/person/' . (int) ($p[$idFeld]) . ($slug !== '' ? '-' . $slug : '');
    }

    public static function ort(array $o, string $idFeld = 'id'): string
    {
        $slug = Format::slug(trim(($o['strasse'] ?? '') . ' ' . ($o['hausnummer'] ?? '')));
        return '/ort/' . (int) ($o[$idFeld]) . ($slug !== '' ? '-' . $slug : '');
    }

    public static function stadtteil(string $name): string
    {
        return '/stadtteil/' . Format::slug($name);
    }

    public static function bild(string $typ, int $id, int $groesse = 800): string
    {
        return '/bild/' . $typ . '/' . $id . '/' . $groesse;
    }

    /** Absolute Basis-URL der Website (Konfiguration, sonst aus der Anfrage) */
    public static function basis(): string
    {
        static $basis = null;
        if ($basis !== null) {
            return $basis;
        }
        $app = \Stolpersteine\Config\Config::get('app', []);
        if (!empty($app['website_url'])) {
            return $basis = rtrim((string) $app['website_url'], '/');
        }
        $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $host   = preg_replace('/[^a-z0-9.\-:\[\]]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return $basis = ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function absolut(string $pfad): string
    {
        return self::basis() . $pfad;
    }

    /** OpenStreetMap-Link zu einer Koordinate */
    public static function osm(?float $lat, ?float $lon, int $zoom = 19): ?string
    {
        if ($lat === null || $lon === null) {
            return null;
        }
        return sprintf('https://www.openstreetmap.org/?mlat=%.6F&mlon=%.6F#map=%d/%.6F/%.6F', $lat, $lon, $zoom, $lat, $lon);
    }

    /** Routenplanung (OSM, Fußweg) */
    public static function route(?float $lat, ?float $lon): ?string
    {
        if ($lat === null || $lon === null) {
            return null;
        }
        return sprintf('https://www.openstreetmap.org/directions?engine=fossgis_osrm_foot&route=%%3B%.6F%%2C%.6F', $lat, $lon);
    }

    public static function wikipedia(?string $titel): ?string
    {
        $titel = trim((string) $titel);
        return $titel !== '' ? 'https://de.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $titel)) : null;
    }

    public static function wikidata(?string $id): ?string
    {
        $id = trim((string) $id);
        return preg_match('/^Q\d+$/', $id) ? 'https://www.wikidata.org/wiki/' . $id : null;
    }
}
