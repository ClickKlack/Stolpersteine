<?php

// Kopiere diese Datei nach config.php und trage deine Werte ein.
// config.php darf NICHT ins Git-Repository!

return [

    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'name'     => 'stolpersteine',
        'user'     => 'db_user',
        'password' => 'geheimes_passwort',
    ],

    'app' => [
        'debug'        => false,           // true nur lokal, nie auf Produktion!
        // Log-Level: DEBUG, INFO, WARNING, ERROR, CRITICAL
        // Wird automatisch aus 'debug' abgeleitet wenn nicht gesetzt (debug=true → DEBUG, sonst WARNING).
        // 'log_level' => 'WARNING',
        'upload_dir'   => __DIR__ . '/../uploads',
        'log_dir'      => __DIR__ . '/../storage/logs',     // Lokal: neben config.php; Produktion: stst/storage/logs
        'spiegel_dir'  => __DIR__ . '/../storage/spiegel',  // lokale PDF-Spiegelung, nicht web-zugänglich
        'base_url'         => 'https://example.com',
        // Öffentliche Adresse der Website (QR-Codes, canonical, Sitemap, Open Graph).
        // Ohne Angabe: Verwaltung nimmt Schema + Host von base_url, die Website die Adresse der Anfrage.
        // 'website_url'  => 'https://example.com',
        // Cache der Website (Seiten, Commons-Bilder, Ratenbegrenzung). Ohne Angabe: Nachbarordner von spiegel_dir (storage/cache).
        // 'cache_dir'    => __DIR__ . '/../storage/cache',
        // Kennung dieser Installation für Export/Import-Dateien (z. B. Zuschnitt-ZIP ↔ inschriften.json).
        // Leer lassen: wird automatisch in storage/instanz-id erzeugt. instanz_name erscheint in Fehlermeldungen.
        // 'instanz_id'   => '',
        // 'instanz_name' => 'Produktion',
        // Gültigkeitsdauer des persistenten Remember-Me-Tokens in Sekunden.
        // Standard: 2592000 (30 Tage). Nutzer bleiben nach Browser-Schließen eingeloggt.
        'remember_lifetime' => 2592000,
        // CORS: erlaubte Frontend-Origins (nur relevant wenn debug = true)
        'cors_origins' => [
            // 'http://localhost:8001',
        ],
    ],

    'session' => [
        'name'     => 'stolpersteine_sess',
        'lifetime' => 7200,               // Sekunden (2 Stunden)
    ],

    // E-Mail-Versand (PHPMailer via SMTP) – für Passwort-Reset
    // Commons-Upload (optional). Bot-Passwort anlegen unter
    // https://commons.wikimedia.org/wiki/Special:BotPasswords  (Rechte: „Neue Dateien hochladen“, „Vorhandene Seiten bearbeiten“, „Seiten erstellen, bearbeiten und verschieben“)
    // Zum Testen api_url auf https://commons.wikimedia.beta.wmflabs.org/w/api.php setzen (eigenes Konto dort nötig).
    // Wikipedia (optional): Benutzername für „seit letztem Wikipedia-Upload“ im Änderungsprotokoll.
    // Fehlt er, gilt der Kontoname aus commons.bot_user (Teil vor dem „@“).
    // 'wikipedia' => ['benutzer' => 'Benutzername'],

    'commons' => [
        'api_url'         => 'https://commons.wikimedia.org/w/api.php',
        'bot_user'        => '',                          // "Benutzername@BotName"
        'bot_password'    => '',
        'user_agent'      => 'Stolpersteine-App/1.0 (kontakt@example.com)', // Wikimedia verlangt Kontaktangabe
        // Optional:
        // 'autor'           => '[[User:Benutzername|Vorname Nachname]]',  // Standard: [[User:Benutzername|Benutzername]]
        // 'lizenz'          => '{{self|cc-by-sa-4.0}}',
        // 'dateiname_stein' => 'Stolperstein {stadt} {strasse} {hausnummer} {name}',
        // 'dateiname_schwelle' => 'Stolperschwelle {stadt} {strasse} {hausnummer} {name}',  // {name} = Bezeichnung
        // 'dateiname_ort'   => 'Stolpersteine {stadt} {strasse} {hausnummer} {typ}',
    ],

    'mail' => [
        'from'        => 'noreply@example.com',      // Absender-Adresse
        'from_name'   => 'Stolpersteine Verwaltung', // Absender-Name
        'smtp_host'   => 'smtp.example.com',         // SMTP-Server
        'smtp_port'   => 587,                        // 587 (STARTTLS) oder 465 (SSL)
        'smtp_user'   => 'user@example.com',         // SMTP-Benutzername
        'smtp_pass'   => 'geheimes_passwort',        // SMTP-Passwort
        'smtp_secure' => 'tls',                      // 'tls' (STARTTLS) oder 'ssl' (SMTPS)
    ],

];
