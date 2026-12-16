<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

/**
 * Startet bei Bedarf PHP-Entwicklungsserver für API und Website mit der Test-Konfiguration
 * (Umgebungsvariable STST_CONFIG) und beendet sie am Ende des Testlaufs.
 */
final class TestServer
{
    /** @var array<string, array{prozess: resource, url: string}> */
    private static array $server = [];

    public static function api(): string
    {
        $repo = dirname(__DIR__, 3);
        return self::starten('api', $repo . '/backend/public', $repo . '/backend/public/router.php');
    }

    public static function website(): string
    {
        $repo = dirname(__DIR__, 3);
        return self::starten('website', $repo . '/website', $repo . '/website/router.php');
    }

    private static function starten(string $name, string $docroot, string $router): string
    {
        if (isset(self::$server[$name])) {
            return self::$server[$name]['url'];
        }

        $port = self::freierPort();
        $log  = (getenv('STST_TEST_TMP') ?: sys_get_temp_dir()) . "/server-{$name}.log";
        $befehl = [
            PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'xdebug.mode=off',
            '-d', 'upload_max_filesize=25M', '-d', 'post_max_size=100M',
            '-S', "127.0.0.1:{$port}", '-t', $docroot, $router,
        ];
        $umgebung = array_merge(getenv(), [
            'STST_CONFIG' => dirname(__DIR__) . '/config.test.php',
        ], TestServer::ohneNetz());
        $prozess = proc_open($befehl, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $docroot, $umgebung);
        if (!is_resource($prozess)) {
            throw new \RuntimeException("Testserver {$name} ließ sich nicht starten.");
        }

        $url = "http://127.0.0.1:{$port}";
        $bis = microtime(true) + 10;
        while (microtime(true) < $bis) {
            $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($s) {
                fclose($s);
                self::$server[$name] = ['prozess' => $prozess, 'url' => $url];
                if (count(self::$server) === 1) {
                    register_shutdown_function([self::class, 'alleBeenden']);
                }
                return $url;
            }
            usleep(50_000);
        }
        proc_terminate($prozess);
        throw new \RuntimeException("Testserver {$name} antwortet nicht (Log: {$log}).");
    }

    /**
     * Proxy-Variablen, die jeden externen HTTP-Zugriff (curl) ins Leere laufen lassen:
     * Tests dürfen weder Commons noch Wikipedia noch OSM erreichen.
     */
    public static function ohneNetz(): array
    {
        $proxy = 'http://127.0.0.1:9';
        return [
            'http_proxy' => $proxy, 'HTTP_PROXY' => $proxy,
            'https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy,
            'no_proxy' => '127.0.0.1,localhost', 'NO_PROXY' => '127.0.0.1,localhost',
        ];
    }

    public static function alleBeenden(): void
    {
        foreach (self::$server as $s) {
            proc_terminate($s['prozess']);
            proc_close($s['prozess']);
        }
        self::$server = [];
    }

    private static function freierPort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }
}
