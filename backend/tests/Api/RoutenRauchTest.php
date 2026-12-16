<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use Stolpersteine\Tests\Support\ApiTestCase;
use Stolpersteine\Tests\Support\Beispieldaten;

/**
 * Rauchtest über alle lesenden API-Routen: keine 500er, JSON-Antworten,
 * ohne Anmeldung gesperrt (außer öffentliche Routen).
 *
 * Externe Dienste sind in Tests nicht erreichbar (siehe TestServer::ohneNetz) –
 * Routen, die sie brauchen, müssen das mit einer verständlichen Fehlermeldung quittieren.
 */
final class RoutenRauchTest extends ApiTestCase
{
    /** GET-Routen; Platzhalter {name} werden mit IDs aus Beispieldaten ersetzt */
    public static function routen(): array
    {
        $r = [
            '/public/statistiken', '/public/stolpersteine', '/public/stolpersteine/{s_cohn_max}', '/public/suche?q=Cohn',
            '/personen', '/personen/{p_cohn_max}', '/personen?suche=Cohn',
            '/verlegeorte', '/verlegeorte/{ort_breiter_weg}', '/verlegeorte/{ort_breiter_weg}/fotos',
            '/verlegeort-fotos/{foto_breiter_weg}/erfassung', '/verlegeort-fotos/{foto_breiter_weg}/zuordnung',
            '/verlegeort-fotos/{foto_breiter_weg}/vergleich',
            '/stolpersteine', '/stolpersteine/{s_cohn_max}', '/stolpersteine?status=validierung',
            '/stolpersteine/{s_cohn_max}/foto/vergleich',
            '/commons-abgleich/stein/{s_cohn_max}', '/commons-upload/stein/{s_cohn_max}',
            '/dokumente', '/dokumente/{dok_bio}', '/dokumente/url-pruefung',
            '/suche?q=Cohn',
            '/wikipedia/pruefen-bestand',
            '/export/wikipedia?stadtteil_id={altstadt}', '/export/wikipedia/diff?stadtteil_id={altstadt}',
            '/export/osm?stadtteil_id={altstadt}', '/export/osm/diff?stadtteil_id={altstadt}',
            '/templates', '/templates/1',
            '/adressen/strassen?q=Breit', '/adressen/stadtteile', '/adressen/staedte', '/adressen/staedte/{stadt}',
            '/adressen/alle-stadtteile', '/adressen/alle-stadtteile/{altstadt}', '/adressen/alle-strassen',
            '/adressen/alle-plz', '/adressen/alle-plz/{plz}', '/adressen/alle-lokationen',
            '/dashboard/statistiken',
            '/konfiguration', '/konfiguration/details',
            '/website/pruefliste', '/website/lizenzen', '/website/quellen', '/website/hinweise', '/website/bilder',
            '/auth/me', '/auth/profil',
            '/benutzer',
        ];
        $faelle = array_combine($r, array_map(fn($x) => [$x, []], $r));

        // Brauchen externe Dienste: ohne Netz eine saubere 502 mit Fehlermeldung
        foreach ([
            '/verlegeort-fotos/{foto_breiter_weg}/vergleich', '/stolpersteine/{s_cohn_max}/foto/vergleich',
            '/commons-abgleich/stein/{s_cohn_max}', '/commons-upload/stein/{s_cohn_max}',
            '/export/osm/diff?stadtteil_id={altstadt}',
        ] as $netz) {
            $faelle[$netz] = [$netz, [502]];
        }
        // Allgemeiner Export kennt nur „wikipedia“ (OSM läuft über /export/osm/datei und /diff)
        $faelle['/export/osm?stadtteil_id={altstadt}'] = ['/export/osm?stadtteil_id={altstadt}', [501]];
        return $faelle;
    }

    private function pfad(string $route, array $id): string
    {
        return preg_replace_callback('/\{(\w+)\}/', fn($m) => (string) $id[$m[1]], $route);
    }

    #[DataProvider('routen')]
    public function testRouteAntwortetOhneServerfehler(string $route, array $erlaubt5xx): void
    {
        $id   = Beispieldaten::anlegen();
        $pfad = $this->pfad($route, $id);
        $ok   = fn(int $status) => $status < 500 || in_array($status, $erlaubt5xx, true);

        $admin = $this->admin()->get($pfad);
        $this->assertTrue($ok($admin['status']), "Admin GET {$pfad}: {$admin['status']} " . substr($admin['body'], 0, 800));
        $this->assertIsArray($admin['json'], "Admin GET {$pfad} liefert kein JSON: " . substr($admin['body'], 0, 300));
        if ($admin['status'] >= 500) {
            $this->assertNotEmpty($admin['json']['error'] ?? null, 'Fehlermeldung fehlt');
        }

        $editor = $this->editor()->get($pfad);
        $this->assertTrue($ok($editor['status']), "Editor GET {$pfad}: {$editor['status']} " . substr($editor['body'], 0, 800));

        $anonym = $this->client()->get($pfad);
        if (str_starts_with($route, '/public/')) {
            $this->assertSame(200, $anonym['status'], "Öffentliche Route {$pfad}");
        } else {
            $this->assertSame(401, $anonym['status'], "Ohne Anmeldung muss {$pfad} gesperrt sein");
        }
    }

    public function testUnbekannteRouteIst404(): void
    {
        $r = $this->admin()->get('/gibt-es-nicht');
        $this->assertSame(404, $r['status']);
    }
}
