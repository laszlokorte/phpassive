<?php

declare(strict_types=1);

// Local configuration for process.php.
// This file is blocked from direct web access by .htaccess. If it contains
// real credentials, keep it out of version control and ideally place it
// outside the document root.

return [
    'database' => [
        'driver' => 'sqlite',
        // SQLite file path; the directory is created if missing and must be
        // writable by the web server user. The root .htaccess blocks /data.
        'sqlite_path' => __DIR__ . '/data/forms.sqlite',

        // Alternative: use any PDO driver via a DSN instead of SQLite.
        // 'driver' => 'dsn',
        // 'dsn' => 'mysql:host=localhost;dbname=app;charset=utf8mb4',
        // 'user' => 'app',
        // 'password' => 'secret',
    ],

    'http' => [
        // If Apache runs behind a trusted reverse proxy, list the proxy IPs
        // here so X-Forwarded-For can be used by the rate limiter.
        'trusted_proxies' => [],
    ],

    'mail' => [
        // 'smtp' for authenticated SMTP delivery, or 'mail' for PHP mail().
        'transport' => 'smtp',
        'from' => 'no-reply@example.com',
        'smtp' => [
            'host' => 'smtp.example.com',
            'port' => 587,
            // 'tls' = STARTTLS, 'ssl' = implicit TLS, 'none' = plaintext.
            'encryption' => 'tls',
            'username' => 'smtp-user@example.com',
            'password' => 'change-me',
            'timeout' => 10,
            'verify_peer' => true,
            'helo' => '', // optional; defaults to the server hostname
        ],
    ],
];
