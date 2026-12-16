<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

/**
 * Basis für HTTP-Tests der REST-API gegen einen PHP-Entwicklungsserver mit Test-Konfiguration.
 */
abstract class ApiTestCase extends DbTestCase
{
    protected const PASSWORT = 'Test-Passwort-123';

    protected function client(): HttpClient
    {
        return new HttpClient(TestServer::api() . '/api');
    }

    /** Benutzer anlegen und angemeldeten Client zurückgeben */
    protected function angemeldet(string $rolle = 'editor', ?string $name = null): HttpClient
    {
        $name ??= $rolle . '_' . bin2hex(random_bytes(3));
        Fabrik::benutzer($name, self::PASSWORT, $rolle);
        $c = $this->client();
        $r = $c->post('/auth/login', ['benutzername' => $name, 'passwort' => self::PASSWORT]);
        $this->assertSame(200, $r['status'], 'Login fehlgeschlagen: ' . $r['body']);
        return $c;
    }

    protected function admin(): HttpClient
    {
        return $this->angemeldet('admin');
    }

    protected function editor(): HttpClient
    {
        return $this->angemeldet('editor');
    }

    /** Erwartet eine erfolgreiche Antwort und gibt `data` zurück */
    protected function daten(array $antwort, int $status = 200): mixed
    {
        $this->assertSame($status, $antwort['status'], 'Unerwarteter Status, Antwort: ' . substr($antwort['body'], 0, 1000));
        $this->assertIsArray($antwort['json'], 'Keine JSON-Antwort: ' . substr($antwort['body'], 0, 500));
        $this->assertTrue($antwort['json']['success'] ?? false, 'success fehlt: ' . substr($antwort['body'], 0, 500));
        return $antwort['json']['data'] ?? null;
    }
}
