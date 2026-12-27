<?php

declare(strict_types=1);

require_once __DIR__ . '/forms.php';

function secureEnv(string $name): ?string
{
    $value = $_SERVER['REDIRECT_' . $name] ?? $_SERVER[$name] ?? null;
    if (!is_string($value) || trim($value) === '') {
        $env = getenv('REDIRECT_' . $name);
        if (!is_string($env) || trim($env) === '') {
            $env = getenv($name);
        }
        $value = is_string($env) ? $env : null;
    }

    return is_string($value) && trim($value) !== '' ? trim($value) : null;
}

function protectedContentType(string $path): string
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $types = [
        'html' => 'text/html; charset=UTF-8',
        'htm' => 'text/html; charset=UTF-8',
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'txt' => 'text/plain; charset=UTF-8',
        'csv' => 'text/csv; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
    ];

    if (isset($types[$extension])) {
        return $types[$extension];
    }

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = finfo_file($finfo, $path);
            finfo_close($finfo);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
    }

    return 'application/octet-stream';
}

function serveProtectedStaticFile(string $relativePath, string $requestPath, bool $headOnly): never
{
    $root = realpath(PUBLIC_DIR) ?: PUBLIC_DIR;
    $decoded = rawurldecode($relativePath);
    if (
        str_contains($decoded, "\0")
        || str_contains($decoded, '\\')
        || hasHiddenPathSegment($decoded)
    ) {
        abortWithHttpError(404);
    }

    $relative = ltrim($decoded, '/');
    $candidate = realpath($root . ($relative === '' ? '' : '/' . $relative));
    if ($candidate === false) {
        abortWithHttpError(404);
    }
    if ($candidate !== $root && !str_starts_with($candidate, $root . DIRECTORY_SEPARATOR)) {
        abortWithHttpError(404);
    }

    if (is_dir($candidate)) {
        if (!str_ends_with($requestPath, '/')) {
            $query = $_SERVER['QUERY_STRING'] ?? '';
            if (!is_string($query)) {
                $query = '';
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $query) === 1) {
                abortWithHttpError(400);
            }
            $location = $requestPath . '/' . ($query !== '' ? '?' . $query : '');
            http_response_code(301);
            header('Location: ' . $location);
            exit;
        }

        $candidate = $candidate . DIRECTORY_SEPARATOR . 'index.html';
    }

    if (!is_file($candidate)) {
        abortWithHttpError(404);
    }

    $basename = basename($candidate);
    if (str_starts_with($basename, '.') || strtolower(pathinfo($candidate, PATHINFO_EXTENSION)) === 'php') {
        abortWithHttpError(404);
    }

    $size = filesize($candidate);
    if ($size === false) {
        abortWithHttpError(500);
    }

    http_response_code(200);
    header('Content-Type: ' . protectedContentType($candidate));
    header('Content-Length: ' . (string) $size);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');

    if ($headOnly) {
        exit;
    }

    readfile($candidate);
    exit;
}

function runSecureHandler(): never
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $method = is_string($method) && $method !== '' ? strtoupper($method) : 'GET';
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

    if (preg_match('/[\x00-\x1F\x7F]/', $requestPath) === 1) {
        abortWithHttpError(400);
    }

    $relativePath = stripBaseUrl($requestPath);
    if (
        $relativePath === null
        || $relativePath === '/secure.php'
        || str_starts_with($relativePath, '/secure.php/')
    ) {
        abortWithHttpError(404);
    }

    $requiredRoles = secureEnv('REQUIRED_ROLE');
    $loginPathOverride = secureEnv('LOGIN_PATH');

    $allowedRoles = [];
    if (is_string($requiredRoles)) {
        foreach (preg_split('/[\s,]+/', $requiredRoles) ?: [] as $role) {
            if ($role !== '') {
                $allowedRoles[] = $role;
            }
        }
    }
    $allowedRoles = array_values(array_unique($allowedRoles));

    if ($allowedRoles === []) {
        error_log('secure.php: missing REQUIRED_ROLE environment variable');
        abortWithHttpError(500);
    }

    try {
        $authorized = isAuthorizedForRoles($allowedRoles);
    } catch (Throwable $e) {
        error_log('secure.php: auth check failed: ' . $e->getMessage());
        abortWithHttpError(500);
    }

    if (!$authorized) {
        $return = $requestPath;
        $query = $_SERVER['QUERY_STRING'] ?? '';
        if (is_string($query) && $query !== '') {
            $return .= '?' . $query;
        }

        try {
            $loginUrl = authLoginUrl(['return' => sanitizeReturnPath($return)], $loginPathOverride);
        } catch (Throwable $e) {
            error_log('secure.php: login URL generation failed: ' . $e->getMessage());
            abortWithHttpError(500);
        }

        header('Location: ' . $loginUrl, true, 303);
        exit;
    }

    if ($method === 'POST') {
        runFormProcessor();
        exit;
    }

    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD, POST');
        abortWithHttpError(405);
    }

    serveProtectedStaticFile($relativePath, $requestPath, $method === 'HEAD');
}
