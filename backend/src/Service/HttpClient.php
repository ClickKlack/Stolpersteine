<?php

declare(strict_types=1);

namespace Stolpersteine\Service;

/**
 * Minimaler HTTP-Client für externe APIs (Wikimedia Commons u. a.).
 */
class HttpClient
{
    public const USER_AGENT = 'Stolpersteine-App/1.0';

    /**
     * User-Agent laut Wikimedia-Richtlinie mit Kontakt: commons.user_agent aus der Konfiguration,
     * sonst der neutrale Standard (Anfragen ohne Kontakt drosselt Wikimedia eher).
     */
    public static function userAgent(): string
    {
        try {
            $ua = (string) (\Stolpersteine\Config\Config::get('commons', [])['user_agent'] ?? '');
        } catch (\RuntimeException) {
            $ua = '';
        }
        return $ua !== '' ? $ua : self::USER_AGENT;
    }

    /**
     * Führt einen HTTP-GET-Request aus (cURL, Fallback auf file_get_contents).
     * Gibt den Body als String zurück oder false bei Fehler.
     */
    public static function get(string $url, int $timeout = 10): string|false
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_USERAGENT      => self::userAgent(),
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            $body = curl_exec($ch);
            $err  = curl_errno($ch);
            return $err === 0 ? $body : false;
        }

        $context = stream_context_create(['http' => [
            'timeout'       => $timeout,
            'user_agent'    => self::userAgent(),
            'ignore_errors' => true,
        ]]);
        return @file_get_contents($url, false, $context);
    }
}
