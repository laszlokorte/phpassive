<?php

declare(strict_types=1);

/**
 * @return array<string, mixed>
 */
function authConfig(): array
{
    $config = appConfig()['auth'] ?? null;
    if (!is_array($config)) {
        throw new RuntimeException('Missing auth configuration');
    }

    if (!isset($config['users']) || !is_array($config['users'])) {
        throw new RuntimeException('Invalid auth users configuration');
    }
    foreach ($config['users'] as $user) {
        if (normalizeAuthUser($user) === null) {
            throw new RuntimeException('Invalid auth user configuration');
        }
    }

    if (array_key_exists('user_query', $config) && $config['user_query'] !== null) {
        $query = $config['user_query'];
        if (!is_string($query) || trim($query) === '' || !str_contains($query, ':username')) {
            throw new RuntimeException('Invalid auth user_query configuration');
        }
    }

    $loginPath = $config['login_path'] ?? '/login/';
    if (normalizeLoginPath($loginPath) === null) {
        throw new RuntimeException('Invalid auth login_path configuration');
    }

    return $config;
}

/**
 * @return list<string>
 */
function normalizeAuthRoles(mixed $roles): array
{
    if (is_array($roles)) {
        $items = $roles;
    } elseif (is_string($roles)) {
        $trimmed = trim($roles);
        if ($trimmed === '') {
            return [];
        }

        $items = null;
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = $decoded;
            }
        }
        if ($items === null) {
            $items = preg_split('/[\s,]+/', $trimmed) ?: [];
        }
    } else {
        return [];
    }

    $roleList = [];
    foreach ($items as $role) {
        if (is_string($role) && trim($role) !== '') {
            $roleList[] = trim($role);
        }
    }

    return array_values(array_unique($roleList));
}

/**
 * @return array{password_hash:string, roles:list<string>}|null
 */
function normalizeAuthUser(mixed $user): ?array
{
    if (!is_array($user)) {
        return null;
    }

    $hash = $user['password_hash'] ?? null;
    if (!is_string($hash) || $hash === '') {
        return null;
    }
    if (!array_key_exists('roles', $user) || !is_array($user['roles'])) {
        return null;
    }

    return ['password_hash' => $hash, 'roles' => normalizeAuthRoles($user['roles'])];
}

/**
 * @param array<string, mixed> $config
 */
function authSessionName(array $config): string
{
    $sessionName = $config['session_name'] ?? 'phpassive_auth';
    if (!is_string($sessionName) || preg_match('/^[A-Za-z0-9_-]+$/', $sessionName) !== 1) {
        throw new RuntimeException('Invalid auth session_name configuration');
    }

    return $sessionName;
}

function requestIsHttps(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';
    if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
        return true;
    }

    $proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
    if (is_string($proto)) {
        $first = strtolower(trim(explode(',', $proto)[0]));
        if ($first === 'https') {
            return true;
        }
    }

    return false;
}

function startAuthSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $config = authConfig();
    $sessionName = authSessionName($config);
    $isHttps = requestIsHttps();

    session_name($sessionName);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!session_start(['use_strict_mode' => true])) {
        throw new RuntimeException('Unable to start auth session');
    }
}

/**
 * @return array{username:string, roles:list<string>}|null
 */
function currentAuthUser(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $sessionName = authSessionName(authConfig());
        $sessionCookie = $_COOKIE[$sessionName] ?? null;
        if (!is_string($sessionCookie) || $sessionCookie === '') {
            return null;
        }
        startAuthSession();
    }

    $username = $_SESSION['auth_user'] ?? null;
    $roles = $_SESSION['auth_roles'] ?? null;
    if (!is_string($username) || !is_array($roles)) {
        return null;
    }

    $roleList = [];
    foreach ($roles as $role) {
        if (is_string($role)) {
            $roleList[] = $role;
        }
    }

    return ['username' => $username, 'roles' => $roleList];
}

function hasAuthRole(string $role): bool
{
    $user = currentAuthUser();
    return $user !== null && in_array($role, $user['roles'], true);
}

/**
 * @param list<string> $roles
 */
function isAuthorizedForRoles(array $roles): bool
{
    $user = currentAuthUser();
    if ($user === null) {
        return false;
    }

    foreach ($roles as $role) {
        if (in_array($role, $user['roles'], true)) {
            return true;
        }
    }

    return false;
}

function sanitizeReturnPath(mixed $return): string
{
    return isLocalUrlPath($return) ? $return : '/';
}

function normalizeLoginPath(mixed $path): ?string
{
    if (!is_string($path)) {
        return null;
    }
    $path = trim($path);
    return isLocalUrlPath($path) ? $path : null;
}

/**
 * @param array<string, string> $params
 */
function authLoginUrl(array $params = [], ?string $loginPathOverride = null): string
{
    $loginPath = normalizeLoginPath($loginPathOverride) ?? authConfig()['login_path'];
    if ($params === []) {
        return $loginPath;
    }

    return $loginPath . (str_contains($loginPath, '?') ? '&' : '?') . http_build_query($params);
}

/**
 * @return array{password_hash:string, roles:list<string>}|null
 */
function findDatabaseAuthUser(string $query, string $username): ?array
{
    $statement = database()->prepare($query);
    $statement->bindValue(':username', $username, PDO::PARAM_STR);
    $statement->execute();

    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }

    $hash = $row['password_hash'] ?? null;
    if (!is_string($hash) || $hash === '') {
        throw new RuntimeException('Database auth query must return a password_hash column');
    }

    return [
        'password_hash' => $hash,
        'roles' => normalizeAuthRoles($row['roles'] ?? []),
    ];
}

/**
 * @return array{password_hash:string, roles:list<string>}|null
 */
function findAuthUser(string $username): ?array
{
    $config = authConfig();
    $users = $config['users'];

    if (array_key_exists($username, $users)) {
        return normalizeAuthUser($users[$username]);
    }

    $query = $config['user_query'] ?? null;
    if (is_string($query) && trim($query) !== '') {
        return findDatabaseAuthUser($query, $username);
    }

    return null;
}

function attemptAuthLogin(string $username, string $password): bool
{
    $user = findAuthUser($username);
    if ($user === null || !password_verify($password, $user['password_hash'])) {
        return false;
    }

    startAuthSession();
    session_regenerate_id(true);
    $_SESSION['auth_user'] = $username;
    $_SESSION['auth_roles'] = $user['roles'];

    return true;
}

function logoutAuth(): void
{
    $sessionName = authSessionName(authConfig());

    if (session_status() !== PHP_SESSION_ACTIVE) {
        $sessionCookie = $_COOKIE[$sessionName] ?? null;
        if (!is_string($sessionCookie) || $sessionCookie === '') {
            if (ini_get('session.use_cookies')) {
                setcookie($sessionName, '', [
                    'expires' => time() - 42000,
                    'path' => '/',
                    'domain' => '',
                    'secure' => requestIsHttps(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
            return;
        }
        startAuthSession();
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}
