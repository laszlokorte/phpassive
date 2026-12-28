<?php

declare(strict_types=1);

$tempRoot = sys_get_temp_dir() . '/phpassive-tests-' . bin2hex(random_bytes(6));
mkdir($tempRoot, 0700, true);
mkdir($tempRoot . '/public', 0700, true);
mkdir($tempRoot . '/data', 0700, true);
$testPasswordHash = password_hash('secret-pass', PASSWORD_DEFAULT);
file_put_contents(
    $tempRoot . '/config.php',
    "<?php return ["
    . "'database' => ['driver' => 'sqlite', 'sqlite_path' => " . var_export($tempRoot . '/data/forms.sqlite', true) . "], "
    . "'http' => ['trusted_proxies' => ['10.0.0.1']], "
    . "'auth' => ['session_name' => 'test_auth', 'login_path' => '/login/', "
    . "'user_query' => 'SELECT password_hash, roles FROM auth_users WHERE username = :username', "
    . "'users' => ["
    . "'premium' => ['password_hash' => " . var_export($testPasswordHash, true) . ", 'roles' => ['premium-member']]"
    . "]]"
    . "];\n"
);

define('APP_ROOT', $tempRoot);
define('PUBLIC_DIR', $tempRoot . '/public');

require dirname(__DIR__) . '/src/forms.php';
require_once dirname(__DIR__) . '/src/secure.php';

$failures = 0;
$checks = 0;

function check(bool $condition, string $label): void
{
    global $failures, $checks;
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function controlFromHtml(string $html): DOMElement
{
    $dom = new DOMDocument();
    $dom->loadHTML($html);
    $element = $dom->getElementsByTagName('input')->item(0);
    if ($element instanceof DOMElement) {
        return $element;
    }
    $element = $dom->getElementsByTagName('textarea')->item(0);
    if ($element instanceof DOMElement) {
        return $element;
    }
    throw new RuntimeException('No control found');
}

// Validation message resolution: global, per-field, placeholders.
$config = [
    'messages' => [
        'required' => 'Global required',
        'minLength' => 'At least {min}',
    ],
    'fieldMessages' => [
        'name' => [
            'required' => 'Field required',
            'minLength' => 'Name needs {min}',
        ],
    ],
];
check(
    resolveValidationMessage($config, 'name', ['key' => 'minLength', 'params' => ['min' => '3']]) === 'Name needs 3',
    'field message override with placeholder'
);
check(
    resolveValidationMessage($config, 'email', ['key' => 'required', 'params' => []]) === 'Global required',
    'global message fallback'
);

// HTML constraint validation.
$required = controlFromHtml('<input name="name" required>');
$errors = validateHtmlControls([$required], '');
check($errors[0]['key'] === 'required', 'required constraint');

$email = controlFromHtml('<input name="email" type="email">');
$errors = validateHtmlControls([$email], 'not-an-email');
check($errors[0]['key'] === 'email', 'email constraint');

$minLength = controlFromHtml('<input name="name" minlength="3">');
$errors = validateHtmlControls([$minLength], 'ab');
check($errors[0]['key'] === 'minLength' && $errors[0]['params']['min'] === '3', 'minlength constraint');

$number = controlFromHtml('<input name="qty" type="number" min="1" step="2">');
check(validateHtmlControls([$number], '3') === [], 'number step valid');
$errors = validateHtmlControls([$number], '2');
check($errors !== [] && $errors[0]['key'] === 'step', 'number step invalid');

$date = controlFromHtml('<input name="day" type="date" min="2024-01-01" max="2024-12-31">');
$errors = validateHtmlControls([$date], '2024-02-30');
check($errors[0]['key'] === 'date', 'date format invalid');

$errors = validateHtmlControls([$date], '2023-12-31');
check($errors[0]['key'] === 'min' && $errors[0]['params']['min'] === '2024-01-01', 'date min constraint');

check(validateHtmlControls([$date], '2024-06-15') === [], 'date valid');

// Invalid UTF-8 submitted to a pattern must be a validation error, not a 500.
$patternControl = controlFromHtml('<input name="code" pattern="[a-z]+">');
$errors = validateHtmlControls([$patternControl], "\xFF");
check($errors !== [] && $errors[0]['key'] === 'pattern', 'invalid UTF-8 pattern check');

$time = controlFromHtml('<input name="t" type="time">');
$errors = validateHtmlControls([$time], '25:00');
check($errors[0]['key'] === 'time', 'time format invalid');

$week = controlFromHtml('<input name="w" type="week">');
$errors = validateHtmlControls([$week], '2024-W54');
check($errors[0]['key'] === 'week', 'week format invalid');

// JSON validation rules.
$jsonErrors = validateJsonRules(
    ['qty' => ['min' => 1, 'step' => 2]],
    ['qty' => '2']
);
check($jsonErrors['qty'][0]['key'] === 'step', 'JSON step constraint');

$jsonErrors = validateJsonRules(
    ['name' => ['required' => true, 'minLength' => 3]],
    ['name' => '']
);
check($jsonErrors['name'][0]['key'] === 'required', 'JSON required constraint');

// Email recipient resolution.
$recipients = resolveEmailRecipients(
    ['owner@example.com', ['field' => 'email']],
    ['email' => 'user@example.com']
);
check($recipients === ['owner@example.com', 'user@example.com'], 'recipient resolution from field');

$singleFieldRecipient = resolveEmailRecipients(
    ['field' => 'email'],
    ['email' => 'user@example.com']
);
check($singleFieldRecipient === ['user@example.com'], 'single field recipient object');

// Same-origin handling.
$_SERVER['HTTP_HOST'] = 'example.com';
$_SERVER['HTTP_ORIGIN'] = 'https://example.com';
check(isSameOriginRequest(true), 'matching origin');
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
check(!isSameOriginRequest(false), 'mismatched origin');
$_SERVER['HTTP_ORIGIN'] = 'ftp://example.com';
check(!isSameOriginRequest(true), 'non-http origin rejected');
$_SERVER['HTTP_HOST'] = 'example.com/path';
$_SERVER['HTTP_ORIGIN'] = 'https://example.com/path';
check(!isSameOriginRequest(true), 'invalid Host header rejected');
$_SERVER['HTTP_HOST'] = 'example.com';
unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
check(isSameOriginRequest(false), 'missing origin allowed in non-strict mode');
check(!isSameOriginRequest(true), 'missing origin rejected in strict mode');

// Proxy-aware client IP.
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.0.1';
check(clientIp() === '203.0.113.9', 'trusted proxy X-Forwarded-For');
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
check(clientIp() === '198.51.100.7', 'untrusted proxy ignores X-Forwarded-For');

// Rate limit and dedupe files.
$_SERVER['REMOTE_ADDR'] = '198.51.100.50';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '';
check(checkRateLimit(['max' => 2, 'window' => 60], 'test', '/test/'), 'rate limit first request');
check(checkRateLimit(['max' => 2, 'window' => 60], 'test', '/test/'), 'rate limit second request');
check(!checkRateLimit(['max' => 2, 'window' => 60], 'test', '/test/'), 'rate limit third request rejected');

$_POST = ['form_id' => 'test', 'name' => 'Ada'];
check(!isDuplicateSubmission(5, 'test', '/test/'), 'dedupe first submission');
check(isDuplicateSubmission(5, 'test', '/test/'), 'dedupe immediate duplicate');

// Action list normalization and redirect validation.
$actions = normalizeActions([
    'actions' => [
        ['type' => 'database', 'table' => 't', 'columns' => ['a' => 'a']],
        ['type' => 'redirect', 'url' => 'danke/', 'status' => 303],
    ],
]);
check(count($actions) === 2, 'actions list preserved');
$redirect = findRedirectAction($actions);
check(
    $redirect !== null && $redirect['url'] === 'danke/' && $redirect['status'] === 303,
    'redirect action parsed'
);

$legacyActions = normalizeActions([
    'database' => ['table' => 't', 'columns' => ['a' => 'a']],
    'emails' => [['to' => ['a@example.com']]],
]);
check(array_column($legacyActions, 'type') === ['database', 'email'], 'legacy actions normalized');

$badRedirectRejected = false;
try {
    findRedirectAction([['type' => 'redirect', 'url' => '//evil.example']]);
} catch (Throwable) {
    $badRedirectRejected = true;
}
check($badRedirectRejected, 'protocol-relative redirect rejected');

// Local URL and hidden-path hardening.
check(isLocalUrlPath('/downloads/?x=a%20b'), 'local path with encoded space allowed');
check(!isLocalUrlPath('/\\evil.example'), 'backslash local path rejected');
check(!isLocalUrlPath('/%5cevil.example'), 'encoded backslash local path rejected');
check(!isLocalUrlPath('//evil.example'), 'protocol-relative local path rejected');
check(!isLocalUrlPath("/ok\n"), 'control character local path rejected');
check(hasHiddenPathSegment('/.htaccess'), 'hidden file segment detected');
check(hasHiddenPathSegment('/downloads/../secret'), 'parent segment detected');
check(!hasHiddenPathSegment('/downloads/example.txt'), 'normal path accepted');

file_put_contents($tempRoot . '/public/.secret', '<form id="x"></form>');
check(resolveGetTarget('/.secret') === null, 'resolveGetTarget rejects hidden files');

$badBackslashRedirect = false;
try {
    resolveRedirectAction(['type' => 'redirect', 'url' => '/\\evil.example']);
} catch (Throwable) {
    $badBackslashRedirect = true;
}
check($badBackslashRedirect, 'backslash redirect URL rejected');

$badEncodedRedirect = false;
try {
    resolveRedirectAction(['type' => 'redirect', 'url' => '%2f%2fevil.example']);
} catch (Throwable) {
    $badEncodedRedirect = true;
}
check($badEncodedRedirect, 'encoded protocol-relative redirect rejected');

// Partial HTML filtering and login form injection.
check(
    parseSecureRoles('admin, premium-member') === ['admin', 'premium-member'],
    'partial role list parsed'
);
check(parseSecureRoles('') === [], 'empty partial role list');

$negatedRule = parseSecureRule('!admin, premium-member');
check(
    $negatedRule === ['negated' => true, 'roles' => ['admin', 'premium-member']],
    'negated secure rule parsed'
);
check(!secureRuleMatches($negatedRule, ['premium-member'], true), 'negated rule excludes listed role');
check(secureRuleMatches($negatedRule, ['other'], true), 'negated rule allows unlisted role');
check(
    secureRuleMatches(['negated' => true, 'roles' => ['*']], [], false),
    'negated wildcard allows anonymous visitor'
);
check(
    !secureRuleMatches(['negated' => true, 'roles' => ['*']], ['premium-member'], true),
    'negated wildcard rejects authenticated visitor'
);
check(
    secureRuleMatches(['negated' => false, 'roles' => ['*']], [], true),
    'wildcard matches any authenticated visitor'
);

$partialDom = parsePageHtml(
    '<main><p id="public">Public</p>'
    . '<p id="premium" data-secure="premium-member">Premium</p>'
    . '<p id="admin" data-secure="admin">Admin</p>'
    . '<p id="both" data-secure="admin,premium-member">Both</p>'
    . '<p id="none" data-secure="">None</p>'
    . '<p id="loggedout" data-secure="!*">Logged out only</p>'
    . '<p id="notadmin" data-secure="!admin">Not admin</p></main>'
);
$partialResult = filterPartialHtml($partialDom, ['premium-member'], true);
check(
    $partialResult === ['stripped' => 3, 'missingRole' => 2],
    'partial filtering strips unauthorized elements'
);
$partialHtml = $partialDom->saveHTML();
check(
    str_contains($partialHtml, 'id="public"')
    && str_contains($partialHtml, 'id="premium"')
    && str_contains($partialHtml, 'id="both"')
    && str_contains($partialHtml, 'id="notadmin"')
    && !str_contains($partialHtml, 'id="admin"')
    && !str_contains($partialHtml, 'id="none"')
    && !str_contains($partialHtml, 'id="loggedout"'),
    'partial filtering keeps allowed elements'
);

$guestDom = parsePageHtml(
    '<main><p id="any" data-secure="*">Any user</p>'
    . '<p id="anon" data-secure="!*">Anonymous</p></main>'
);
$guestResult = filterPartialHtml($guestDom, [], false);
check(
    $guestResult === ['stripped' => 1, 'missingRole' => 1],
    'partial filtering strips logged-in-only element for guest'
);
$guestHtml = $guestDom->saveHTML();
check(
    !str_contains($guestHtml, 'id="any"') && str_contains($guestHtml, 'id="anon"'),
    'negated wildcard shows logged-out-only element'
);

$injectedDom = parsePageHtml('<main><div data-login></div></main>');
$injectedForm = createInjectedLoginForm(
    $injectedDom,
    '<form id="login" method="post" action="">'
    . '<input type="hidden" name="form_id" value="login">'
    . '<input name="username"></form>',
    '/partial/',
    '/login/?return=%2Fpartial%2F'
);
check(
    $injectedForm !== null && $injectedForm->getAttribute('action') === '/login/?return=%2Fpartial%2F',
    'injected login form points to login page'
);
$injectedReturn = null;
if ($injectedForm !== null) {
    foreach ($injectedForm->getElementsByTagName('input') as $input) {
        if ($input->getAttribute('name') === 'return') {
            $injectedReturn = $input;
            break;
        }
    }
}
check(
    $injectedReturn !== null && $injectedReturn->getAttribute('value') === '/partial/',
    'injected login form carries return path'
);

$_SERVER['REDIRECT_PARTIAL'] = '1';
check(secureEnvFlag('PARTIAL'), 'partial env flag enabled');
$_SERVER['REDIRECT_PARTIAL'] = '0';
check(!secureEnvFlag('PARTIAL'), 'partial env flag disabled');
unset($_SERVER['REDIRECT_PARTIAL']);

// Push action and subscription storage.
$pushAction = [
    'type' => 'push',
    'channel' => 'contact',
    'title' => 'Hi {name}',
    'body' => '{message}',
];
$pushActions = normalizeActions(['actions' => [$pushAction]]);
check($pushActions[0]['type'] === 'push', 'push action normalized');
check(renderNotificationTemplate('Hi {name}', ['name' => 'Ada']) === 'Hi Ada', 'push template');

$pushSubscription = validatePushSubscription([
    'endpoint' => 'https://push.example/abc',
    'keys' => ['p256dh' => 'test-p256dh', 'auth' => 'test-auth'],
]);
check($pushSubscription['endpoint'] === 'https://push.example/abc', 'push subscription validation');

$badPushRejected = false;
try {
    validatePushSubscription([
        'endpoint' => 'http://push.example/abc',
        'keys' => ['p256dh' => 'test-p256dh', 'auth' => 'test-auth'],
    ]);
} catch (Throwable) {
    $badPushRejected = true;
}
check($badPushRejected, 'non-https push endpoint rejected');

$badPushKeysRejected = false;
try {
    validatePushSubscription([
        'endpoint' => 'https://push.example/abc',
        'keys' => ['p256dh' => 'not valid!', 'auth' => 'test-auth'],
    ]);
} catch (Throwable) {
    $badPushKeysRejected = true;
}
check($badPushKeysRejected, 'invalid push key characters rejected');

storePushSubscription('contact', $pushSubscription);
$stored = loadPushSubscriptions('contact');
check(
    count($stored) === 1 && $stored[0]['endpoint'] === 'https://push.example/abc',
    'push subscription stored'
);
deletePushSubscription('contact', 'https://push.example/abc');
check(loadPushSubscriptions('contact') === [], 'push subscription deleted');

// With no subscribers the push action returns without contacting a push service.
sendPushNotification($pushAction, ['name' => 'Ada', 'message' => 'Hello']);
check(true, 'push action without subscribers is a no-op');

// Auth helpers and session login.
check(sanitizeReturnPath('/downloads/x?y=1') === '/downloads/x?y=1', 'local return path allowed');
check(sanitizeReturnPath('https://evil.example') === '/', 'external return URL rejected');
check(sanitizeReturnPath('//evil.example') === '/', 'protocol-relative return URL rejected');
check(sanitizeReturnPath('/\\evil.example') === '/', 'backslash return URL rejected');
check(sanitizeReturnPath('/%5cevil.example') === '/', 'encoded backslash return URL rejected');
check(normalizeLoginPath('/login/admin/') === '/login/admin/', 'absolute login path accepted');
check(normalizeLoginPath('//evil.example') === null, 'protocol-relative login path rejected');
check(normalizeLoginPath('login/') === null, 'relative login path rejected');
check(normalizeLoginPath("/login\nadmin") === null, 'login path with newline rejected');
check(normalizeLoginPath('/\\evil.example') === null, 'login path with backslash rejected');
check(normalizeLoginPath('') === null, 'empty login path rejected');
check(authLoginUrl(['return' => '/downloads/']) === '/login/?return=%2Fdownloads%2F', 'login URL built');
check(
    authLoginUrl(['return' => '/admin/push/'], '/login/admin/') === '/login/admin/?return=%2Fadmin%2Fpush%2F',
    'login URL override'
);
check(
    authLoginUrl(['return' => '/downloads/'], null) === '/login/?return=%2Fdownloads%2F',
    'login URL falls back to configured path'
);
check(
    authLoginUrl(['return' => '/downloads/'], '//evil.example') === '/login/?return=%2Fdownloads%2F',
    'invalid login override falls back to configured path'
);

// Database-backed auth users.
$dbPasswordHash = password_hash('db-pass', PASSWORD_DEFAULT);
$pdo = database();
$pdo->exec('CREATE TABLE auth_users (username TEXT PRIMARY KEY, password_hash TEXT NOT NULL, roles TEXT)');
$insertUser = $pdo->prepare('INSERT INTO auth_users (username, password_hash, roles) VALUES (?, ?, ?)');
$insertUser->execute(['dbuser', $dbPasswordHash, '["editor", "premium-member"]']);
$insertUser->execute(['comma', $dbPasswordHash, 'editor, reviewer']);
$insertUser->execute(['premium', $dbPasswordHash, 'admin']);
check(normalizeAuthRoles('["admin","editor"]') === ['admin', 'editor'], 'database roles JSON parsed');
check(normalizeAuthRoles('admin, editor') === ['admin', 'editor'], 'database roles list parsed');
check(normalizeAuthRoles(null) === [], 'missing database roles empty');
$dbUser = findAuthUser('dbuser');
check(
    $dbUser !== null && $dbUser['roles'] === ['editor', 'premium-member'],
    'database auth user loaded'
);
check(findAuthUser('comma')['roles'] === ['editor', 'reviewer'], 'comma roles loaded');
check(findAuthUser('missing') === null, 'unknown database user not found');
check(attemptAuthLogin('dbuser', 'db-pass'), 'database user login accepted');
check(hasAuthRole('editor'), 'database user role granted');
logoutAuth();
check(!attemptAuthLogin('dbuser', 'wrong-pass'), 'database user wrong password rejected');

$authUser = findAuthUser('premium');
check(
    $authUser !== null && $authUser['roles'] === ['premium-member'],
    'auth user roles loaded'
);
check(
    $authUser !== null && password_verify('secret-pass', $authUser['password_hash']),
    'config user takes precedence over database user'
);
check(!attemptAuthLogin('premium', 'wrong-pass'), 'wrong password rejected');
check(attemptAuthLogin('premium', 'secret-pass'), 'correct password accepted');
check(hasAuthRole('premium-member'), 'session role granted');
check(!hasAuthRole('admin'), 'missing role rejected');
check(isAuthorizedForRoles(['premium-member']), 'role list authorized');
check(!isAuthorizedForRoles(['admin']), 'role list denies missing role');
logoutAuth();
check(!hasAuthRole('premium-member'), 'logout clears session');

// Login/logout actions and dynamic redirect targets.
$loginAction = ['type' => 'login', 'failureMessage' => 'Login failed'];
$authActions = normalizeActions(['actions' => [$loginAction, ['type' => 'logout'], ['type' => 'redirect', 'urlField' => 'return', 'url' => '/']]]);
check(array_column($authActions, 'type') === ['login', 'logout', 'redirect'], 'auth actions normalized');

$loginFailed = false;
try {
    executeFormActions([$loginAction], ['username' => 'premium', 'password' => 'wrong'], 'login', '/login/');
} catch (FormActionUserException $e) {
    $loginFailed = $e->getMessage() === 'Login failed';
}
check($loginFailed, 'login action failure throws user exception');

executeFormActions([$loginAction], ['username' => 'premium', 'password' => 'secret-pass'], 'login', '/login/');
check(hasAuthRole('premium-member'), 'login action sets session');
executeFormActions([['type' => 'logout']], [], 'logout', '/downloads/');
check(!hasAuthRole('premium-member'), 'logout action clears session');

$dynamicRedirect = findRedirectAction([['type' => 'redirect', 'urlField' => 'return', 'url' => '/']]);
check(
    $dynamicRedirect !== null && $dynamicRedirect['urlField'] === 'return',
    'dynamic redirect parsed'
);
$_GET['return'] = '/downloads/';
check(resolveRedirectTarget($dynamicRedirect) === '/downloads/', 'redirect uses local return field');
$_GET['return'] = 'https://evil.example';
check(resolveRedirectTarget($dynamicRedirect) === '/', 'redirect rejects non-local field');
unset($_GET['return']);

// Cleanup temporary test root.
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tempRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($iterator as $item) {
    if ($item->isDir()) {
        rmdir($item->getPathname());
    } else {
        unlink($item->getPathname());
    }
}
rmdir($tempRoot);

if ($failures > 0) {
    fwrite(STDERR, "{$failures} of {$checks} checks failed.\n");
    exit(1);
}

echo "All {$checks} checks passed.\n";
