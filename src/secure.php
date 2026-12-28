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

function secureEnvFlag(string $name): bool
{
    $value = secureEnv($name);
    return $value !== null && in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
}

/**
 * @return list<string>
 */
function parseSecureRoles(?string $value): array
{
    if (!is_string($value) || trim($value) === '') {
        return [];
    }

    $roles = [];
    foreach (preg_split('/[\s,]+/', trim($value)) ?: [] as $role) {
        if ($role !== '') {
            $roles[] = $role;
        }
    }

    return array_values(array_unique($roles));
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

function isHtmlFile(string $path): bool
{
    return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['html', 'htm'], true);
}

function resolveProtectedStaticFile(string $relativePath, string $requestPath): string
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

    return $candidate;
}

function serveResolvedProtectedFile(string $candidate, bool $headOnly): never
{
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

function serveProtectedStaticFile(string $relativePath, string $requestPath, bool $headOnly): never
{
    serveResolvedProtectedFile(resolveProtectedStaticFile($relativePath, $requestPath), $headOnly);
}

/**
 * Parse a data-secure attribute. A leading "!" inverts the rule. The special
 * role "*" matches any authenticated user (and no anonymous user).
 *
 * @return array{negated:bool, roles:list<string>}
 */
function parseSecureRule(string $value): array
{
    $value = trim($value);
    $negated = false;
    if (str_starts_with($value, '!')) {
        $negated = true;
        $value = trim(substr($value, 1));
    }

    return ['negated' => $negated, 'roles' => parseSecureRoles($value)];
}

/**
 * @param array{negated:bool, roles:list<string>} $rule
 * @param list<string> $userRoles
 */
function secureRuleMatches(array $rule, array $userRoles, bool $authenticated): bool
{
    $roles = $rule['roles'];
    if ($roles === []) {
        return false;
    }

    $matched = false;
    foreach ($roles as $role) {
        if ($role === '*') {
            if ($authenticated) {
                $matched = true;
                break;
            }
        } elseif (in_array($role, $userRoles, true)) {
            $matched = true;
            break;
        }
    }

    return $rule['negated'] ? !$matched : $matched;
}

/**
 * Remove elements whose data-secure rule does not match the current user.
 * `missingRole` counts stripped elements with a positive role requirement
 * (useful for deciding whether to show the login form).
 *
 * @param list<string> $userRoles
 * @return array{stripped:int, missingRole:int}
 */
function filterPartialHtml(DOMDocument $dom, array $userRoles, bool $authenticated): array
{
    $targets = [];
    foreach ($dom->getElementsByTagName('*') as $element) {
        if ($element->hasAttribute('data-secure')) {
            $targets[] = $element;
        }
    }

    $stripped = 0;
    $missingRole = 0;
    foreach ($targets as $element) {
        $rule = parseSecureRule($element->getAttribute('data-secure'));
        if (secureRuleMatches($rule, $userRoles, $authenticated)) {
            continue;
        }

        if ($element->parentNode !== null) {
            $element->parentNode->removeChild($element);
            $stripped++;
            if (!$rule['negated']) {
                $missingRole++;
            }
        }
    }

    return ['stripped' => $stripped, 'missingRole' => $missingRole];
}

function findLoginFormElement(DOMDocument $dom): ?DOMElement
{
    $first = null;
    foreach ($dom->getElementsByTagName('form') as $form) {
        if ($first === null) {
            $first = $form;
        }
        foreach ($form->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('name') === 'form_id' && trim($input->getAttribute('value')) !== '') {
                return $form;
            }
        }
    }

    return $first;
}

function createInjectedLoginForm(
    DOMDocument $targetDom,
    string $loginHtml,
    string $returnPath,
    string $loginAction
): ?DOMElement {
    try {
        $loginDom = parsePageHtml($loginHtml);
    } catch (Throwable $e) {
        error_log('secure.php: unable to parse login page: ' . $e->getMessage());
        return null;
    }

    $form = findLoginFormElement($loginDom);
    if ($form === null) {
        error_log('secure.php: no login form found in login page');
        return null;
    }

    $imported = $targetDom->importNode($form, true);
    if (!$imported instanceof DOMElement) {
        return null;
    }

    $imported->setAttribute('action', $loginAction);

    $returnInput = null;
    foreach ($imported->getElementsByTagName('input') as $input) {
        if ($input->getAttribute('name') === 'return') {
            $returnInput = $input;
            break;
        }
    }
    if ($returnInput === null) {
        $returnInput = $targetDom->createElement('input');
        $returnInput->setAttribute('type', 'hidden');
        $returnInput->setAttribute('name', 'return');
        if ($imported->firstChild !== null) {
            $imported->insertBefore($returnInput, $imported->firstChild);
        } else {
            $imported->appendChild($returnInput);
        }
    }
    $returnInput->setAttribute('value', $returnPath);

    return $imported;
}

function secureCurrentReturnPath(string $requestPath): string
{
    $return = $requestPath;
    $query = $_SERVER['QUERY_STRING'] ?? '';
    if (is_string($query) && $query !== '') {
        $return .= '?' . $query;
    }

    return sanitizeReturnPath($return);
}

function injectLoginForm(DOMDocument $dom, string $requestPath, ?string $loginPathOverride): bool
{
    $container = null;
    foreach ($dom->getElementsByTagName('*') as $element) {
        if ($element->hasAttribute('data-login')) {
            $container = $element;
            break;
        }
    }
    if ($container === null) {
        return false;
    }

    try {
        $loginPath = normalizeLoginPath($loginPathOverride) ?? authConfig()['login_path'];
        $returnPath = secureCurrentReturnPath($requestPath);
        $loginAction = authLoginUrl(['return' => $returnPath], $loginPathOverride);
    } catch (Throwable $e) {
        error_log('secure.php: login form setup failed: ' . $e->getMessage());
        return false;
    }

    $loginUrlPath = parse_url($loginPath, PHP_URL_PATH);
    $loginFile = is_string($loginUrlPath) && $loginUrlPath !== ''
        ? resolveGetTarget($loginUrlPath)
        : null;
    if ($loginFile === null || !isHtmlFile($loginFile)) {
        error_log('secure.php: login page not found for injection: ' . $loginPath);
        return false;
    }

    $loginHtml = file_get_contents($loginFile);
    if (!is_string($loginHtml)) {
        error_log('secure.php: unable to read login page for injection: ' . $loginPath);
        return false;
    }

    $form = createInjectedLoginForm($dom, $loginHtml, $returnPath, $loginAction);
    if ($form === null) {
        return false;
    }

    while ($container->firstChild !== null) {
        $container->removeChild($container->firstChild);
    }
    $container->appendChild($form);

    return true;
}

/**
 * Serve an HTML page with data-secure elements removed and, when needed, the
 * login form injected into the first element with a data-login attribute.
 *
 * @param list<string> $userRoles
 */
function servePartialHtmlFile(
    string $candidate,
    string $requestPath,
    bool $headOnly,
    array $userRoles,
    bool $authenticated,
    bool $pageAuthorized,
    ?string $loginPathOverride
): never {
    $html = file_get_contents($candidate);
    if (!is_string($html)) {
        abortWithHttpError(500);
    }

    try {
        $dom = parsePageHtml($html);
    } catch (Throwable $e) {
        error_log('secure.php: failed to parse HTML page: ' . $e->getMessage());
        abortWithHttpError(500);
    }

    $filterResult = filterPartialHtml($dom, $userRoles, $authenticated);
    $needsLogin = !$authenticated || $filterResult['missingRole'] > 0 || !$pageAuthorized;
    if ($needsLogin) {
        injectLoginForm($dom, $requestPath, $loginPathOverride);
    }

    $output = $dom->saveHTML();
    if ($output === false) {
        abortWithHttpError(500);
    }

    http_response_code(200);
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Length: ' . (string) strlen($output));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');

    if ($headOnly) {
        exit;
    }

    echo $output;
    exit;
}

function redirectToSecureLogin(string $requestPath, ?string $loginPathOverride): never
{
    try {
        $loginUrl = authLoginUrl(
            ['return' => secureCurrentReturnPath($requestPath)],
            $loginPathOverride
        );
    } catch (Throwable $e) {
        error_log('secure.php: login URL generation failed: ' . $e->getMessage());
        abortWithHttpError(500);
    }

    header('Location: ' . $loginUrl, true, 303);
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

    $partial = secureEnvFlag('PARTIAL');
    $requiredRoles = secureEnv('REQUIRED_ROLE');
    $loginPathOverride = secureEnv('LOGIN_PATH');
    $allowedRoles = parseSecureRoles($requiredRoles);

    if ($allowedRoles === [] && !$partial) {
        error_log('secure.php: missing REQUIRED_ROLE environment variable');
        abortWithHttpError(500);
    }

    try {
        $authUser = currentAuthUser();
    } catch (Throwable $e) {
        error_log('secure.php: auth check failed: ' . $e->getMessage());
        abortWithHttpError(500);
    }

    $authenticated = $authUser !== null;
    $userRoles = $authUser['roles'] ?? [];
    $pageAuthorized = $allowedRoles === []
        ? $partial
        : array_intersect($allowedRoles, $userRoles) !== [];

    if (!$pageAuthorized && !$partial) {
        redirectToSecureLogin($requestPath, $loginPathOverride);
    }

    if ($method === 'POST') {
        if ($partial && !$pageAuthorized) {
            redirectToSecureLogin($requestPath, $loginPathOverride);
        }
        runFormProcessor();
        exit;
    }

    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD, POST');
        abortWithHttpError(405);
    }

    if (!$partial) {
        serveProtectedStaticFile($relativePath, $requestPath, $method === 'HEAD');
    }

    if (!$pageAuthorized) {
        $extension = strtolower(pathinfo($requestPath, PATHINFO_EXTENSION));
        if ($extension !== '' && !in_array($extension, ['html', 'htm'], true)) {
            redirectToSecureLogin($requestPath, $loginPathOverride);
        }
    }

    $candidate = resolveProtectedStaticFile($relativePath, $requestPath);
    if (isHtmlFile($candidate)) {
        servePartialHtmlFile(
            $candidate,
            $requestPath,
            $method === 'HEAD',
            $userRoles,
            $authenticated,
            $pageAuthorized,
            $loginPathOverride
        );
    }

    if (!$pageAuthorized) {
        redirectToSecureLogin($requestPath, $loginPathOverride);
    }

    serveResolvedProtectedFile($candidate, $method === 'HEAD');
}
