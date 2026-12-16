<?php

declare(strict_types=1);

/**
 * Konfiguration für die automatisierten Tests.
 *
 * Alle Werte lassen sich über Umgebungsvariablen anpassen (z. B. in der CI):
 *   STST_TEST_DB_HOST, STST_TEST_DB_PORT, STST_TEST_DB_NAME, STST_TEST_DB_USER, STST_TEST_DB_PASS
 * Lokal reicht der Standard: MariaDB über den Unix-Socket mit dem eigenen Benutzer.
 *
 * Die Datenbank MUSS auf „_test“ enden – der Bootstrap verweigert sonst den Start,
 * weil er sie bei jedem Lauf leert und neu aufbaut.
 */

$tmp = getenv('STST_TEST_TMP') ?: sys_get_temp_dir() . '/stst-test';

return [
    'db' => [
        'host'     => getenv('STST_TEST_DB_HOST') ?: 'localhost',
        'port'     => (int) (getenv('STST_TEST_DB_PORT') ?: 3306),
        'name'     => getenv('STST_TEST_DB_NAME') ?: 'Stolpersteine_test',
        'user'     => getenv('STST_TEST_DB_USER') ?: (getenv('USER') ?: 'root'),
        'password' => getenv('STST_TEST_DB_PASS') ?: '',
    ],

    'app' => [
        'debug'        => true,
        'log_level'    => 'DEBUG',
        'upload_dir'   => $tmp . '/uploads',
        'log_dir'      => $tmp . '/logs',
        'spiegel_dir'  => $tmp . '/spiegel',
        'cache_dir'    => $tmp . '/cache',
        'base_url'     => 'http://localhost',
        'website_url'  => 'https://stolpersteine.test',
        'instanz_id'   => 'test-instanz',
        'instanz_name' => 'Test',
        'remember_lifetime' => 3600,
        'cors_origins' => [],
    ],

    'session' => [
        'name'     => 'stolpersteine_test',
        'lifetime' => 3600,
    ],

    // Kein echter Upload/Mailversand in Tests
    'commons' => [
        'api_url'      => 'http://127.0.0.1:9/w/api.php',
        'bot_user'     => '',
        'bot_password' => '',
        'user_agent'   => 'Stolpersteine-Tests/1.0',
    ],

    'mail' => [],
];
