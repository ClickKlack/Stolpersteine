<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

use Stolpersteine\Service\SuchindexService;

/**
 * Basis für Tests der öffentlichen Website über HTTP (PHP-Entwicklungsserver mit website/router.php).
 * Legt den Beispieldatensatz an, baut den Suchindex und leert den Seiten-Cache.
 */
abstract class WebsiteTestCase extends DbTestCase
{
    protected array $id;
    protected HttpClient $web;

    protected function setUp(): void
    {
        parent::setUp();
        self::cacheLeeren();
        $this->id = Beispieldaten::anlegen();
        $suche = new SuchindexService();
        foreach ($this->pdo->query('SELECT id FROM stolpersteine')->fetchAll(\PDO::FETCH_COLUMN) as $steinId) {
            $suche->update((int) $steinId);
        }
        $this->web = new HttpClient(TestServer::website());
    }

    /** Seiten- und Bild-Cache leeren: Der Cache-Schlüssel hängt am Datenstand (Sekunden), Tests sind schneller. */
    protected static function cacheLeeren(): void
    {
        $cache = (getenv('STST_TEST_TMP') ?: sys_get_temp_dir()) . '/cache';
        if (!is_dir($cache)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($cache, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
    }

    protected function seite(string $pfad, int $status = 200): string
    {
        $r = $this->web->get($pfad);
        $this->assertSame($status, $r['status'], "GET {$pfad}: " . substr(strip_tags($r['body']), 0, 500));
        return $r['body'];
    }
}
