<?php

declare(strict_types=1);

// Example configuration for process.php.
// Copy this file to config.php and adjust the values for your deployment.
// config.php is ignored by git and blocked from direct web access by .htaccess.
// Keep real credentials out of version control and outside the document root.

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

    'auth' => [
        'session_name' => 'phpassive_auth',
        // Optional fallback login page URL when a protected folder's .htaccess
        // does not set LOGIN_PATH. Defaults to /login/.
        // 'login_path' => '/login/',
        // Optional additional database-backed users. The query is hardcoded
        // here, prepared, and :username is bound as a string. It must return
        // one row with password_hash and optionally roles (JSON array or
        // comma/space separated). Entries in users take precedence.
        // 'user_query' => 'SELECT password_hash, roles FROM auth_users WHERE username = :username',
        'users' => [
            // Demo users — change/remove these before production.
            // Generate hashes with: php -r 'echo password_hash("...", PASSWORD_DEFAULT), "\n";'
            'admin' => [
                'password_hash' => '$2y$12$ovmCli7uLDb9iwRIU6M2/OaXvYMmOG/k5qa/4ZVao0bTq3SdmTaZK',
                'roles' => ['admin'],
            ],
            'premium' => [
                'password_hash' => '$2y$12$bmYJmC9dCMHtnv8SJ5vzNuMSe.Aw8cvPhfyQptLf.rW3rR.peFQhK',
                'roles' => ['premium-member'],
            ],
        ],
    ],

    'push' => [
        // Browser Web Push (VAPID). Generate your own keys for production:
        // php -r 'require "vendor/autoload.php"; echo json_encode(Minishlink\WebPush\VAPID::createVapidKeys(), JSON_PRETTY_PRINT);'
        'public_key' => 'BH55pCSlCEcWFc7-ppRQhT3ex1Bqp1mJiXyq9pO3UC8y_N1LCjQhfS8o7WnyrSIY_c4a9AZsV1m_81ifFFnzLK4',
        'private_key' => 'grV8zK_yDc5K9NvdxrXhD6J0wG2CS9iRT14zZDOV1aY',
        'subject' => 'mailto:admin@example.com',
        // Shared secret required by the admin subscription endpoint.
        'admin_token' => 'change-me-admin-token',
        'ttl' => 3600,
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
