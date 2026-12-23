<?php

declare(strict_types=1);

$tempRoot = sys_get_temp_dir() . '/phpassive-tests-' . bin2hex(random_bytes(6));
mkdir($tempRoot, 0700, true);
mkdir($tempRoot . '/public', 0700, true);
mkdir($tempRoot . '/data', 0700, true);
file_put_contents(
    $tempRoot . '/config.php',
    "<?php return ['http' => ['trusted_proxies' => ['10.0.0.1']]];\n"
);

define('APP_ROOT', $tempRoot);
define('PUBLIC_DIR', $tempRoot . '/public');

require dirname(__DIR__) . '/src/forms.php';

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
