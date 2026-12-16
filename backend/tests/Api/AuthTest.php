<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Fabrik;

final class AuthTest extends ApiTestCase
{
    public function testOhneAnmeldungGibtEs401(): void
    {
        $r = $this->client()->get('/personen');
        $this->assertSame(401, $r['status']);
        $this->assertFalse($r['json']['success']);
    }

    public function testLoginMitFalschemPasswortWirdAbgelehnt(): void
    {
        Fabrik::benutzer('erika', self::PASSWORT);
        $r = $this->client()->post('/auth/login', ['benutzername' => 'erika', 'passwort' => 'falsch']);
        $this->assertSame(401, $r['status']);
    }

    public function testLoginOhneFelderIst422(): void
    {
        $r = $this->client()->post('/auth/login', ['benutzername' => '', 'passwort' => '']);
        $this->assertSame(422, $r['status']);
    }

    public function testLoginUndMe(): void
    {
        $c = $this->angemeldet('editor', 'erika');
        $me = $this->daten($c->get('/auth/me'));
        $this->assertSame('erika', $me['benutzername']);
        $this->assertSame('editor', $me['rolle']);
        $this->assertSame(1, (int) $this->wert("SELECT COUNT(*) FROM audit_log WHERE benutzer = 'erika' AND aktion = 'LOGIN'"));
    }

    public function testInaktiverBenutzerKannSichNichtAnmelden(): void
    {
        Fabrik::benutzer('inaktiv', self::PASSWORT, 'editor', ['aktiv' => 0]);
        $r = $this->client()->post('/auth/login', ['benutzername' => 'inaktiv', 'passwort' => self::PASSWORT]);
        $this->assertSame(401, $r['status']);
    }

    public function testLogoutBeendetSitzung(): void
    {
        $c = $this->editor();
        $this->assertSame(204, $c->post('/auth/logout')['status']);
        $this->assertSame(401, $c->get('/auth/me')['status']);
    }

    public function testEditorDarfKeineBenutzerVerwalten(): void
    {
        $this->assertSame(403, $this->editor()->get('/benutzer')['status']);
        $this->assertSame(200, $this->admin()->get('/benutzer')['status']);
    }
}
