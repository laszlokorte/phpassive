<?php

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
if (!defined('PUBLIC_DIR')) {
    define('PUBLIC_DIR', APP_ROOT . '/public');
}

require_once __DIR__ . '/push.php';
require_once __DIR__ . '/auth.php';

// ---------------------------------------------------------------------------
// Single POST handler for all paths.
//
// The posted form carries a hidden "form_id", and the <form> element has the
// same id. process.php loads the server-hosted HTML page for the request path,
// finds that form and its matching JSON config script
// <script type="application/json" id="form-config-<form_id>">, validates the
// submitted values using both HTML constraint attributes and the JSON
// "validation" rules, and then either:
//   - re-renders the page with validation errors injected into the form, or
//   - performs the configured email/database work and replaces the form with
//     the configured success message (or an HTML [data-form-success] block).
//
// Malformed requests and unexpected failures return bare HTTP error statuses
// so the web server's configured error documents can handle them.
// ---------------------------------------------------------------------------

final class FormRequestException extends RuntimeException
{
}

final class FormActionUserException extends RuntimeException
{
}

function requestPath(): string
{
    return parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
}

/**
 * Strip the URL prefix of the directory containing process.php, so the same
 * code works whether the app is at / or deployed under /subdir/.
 */
function stripBaseUrl(string $urlPath): ?string
{
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '/process.php';
    $baseUrl = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

    if ($baseUrl === '') {
        return $urlPath;
    }
    if ($urlPath === $baseUrl) {
        return '/';
    }
    if (str_starts_with($urlPath, $baseUrl . '/')) {
        return substr($urlPath, strlen($baseUrl));
    }
    return null;
}

function hasHiddenPathSegment(string $path): bool
{
    foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
        if ($segment === '') {
            continue;
        }
        if ($segment[0] === '.') {
            return true;
        }
    }

    return false;
}

/**
 * Reject control characters and backslashes, including percent-encoded ones.
 * Browsers may normalize backslashes to slashes, which can turn a local path
 * such as "/\\evil.example" into a protocol-relative redirect.
 */
function hasUnsafeUrlCharacters(string $value): bool
{
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $value) === 1) {
        return true;
    }

    $decoded = rawurldecode($value);
    return preg_match('/[\x00-\x1F\x7F\\\\]/', $decoded) === 1;
}

/**
 * Resolve the static file Apache would serve for a GET to the path.
 */
function resolveGetTarget(string $urlPath): ?string
{
    $root = realpath(PUBLIC_DIR) ?: PUBLIC_DIR;

    $relativePath = stripBaseUrl($urlPath);
    if ($relativePath === null) {
        return null;
    }

    $relative = rawurldecode($relativePath);
    if (
        str_contains($relative, "\0")
        || str_contains($relative, '\\')
        || hasHiddenPathSegment($relative)
    ) {
        return null;
    }
    $relative = ltrim($relative, '/');

    $real = realpath($root . ($relative === '' ? '' : '/' . $relative));
    if ($real === false) {
        return null;
    }

    // Never read anything outside the project root.
    if ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        return null;
    }

    // Mirrors Apache serving the directory index for paths like /contact or /contact/.
    if (is_dir($real)) {
        $index = null;
        foreach (['index.html', 'index.htm'] as $name) {
            if (is_file($real . DIRECTORY_SEPARATOR . $name)) {
                $index = $real . DIRECTORY_SEPARATOR . $name;
                break;
            }
        }
        if ($index === null) {
            return null;
        }
        $real = $index;
    }

    if (!is_file($real)) {
        return null;
    }

    // A GET to a .php file executes it; reading its source would be wrong
    // (and would leak it), so do not treat PHP files as static content.
    if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) === 'php') {
        return null;
    }

    return $real;
}

function parsePageHtml(string $html): DOMDocument
{
    $dom = new DOMDocument('1.0', 'UTF-8');

    $previous = libxml_use_internal_errors(true);
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if ($loaded === false) {
        throw new RuntimeException('Failed to parse the HTML page');
    }

    // Drop the artificial XML encoding processing instruction/comment.
    foreach (iterator_to_array($dom->childNodes) as $node) {
        if ($node instanceof DOMProcessingInstruction) {
            $dom->removeChild($node);
        } elseif ($node instanceof DOMComment && str_contains($node->data, '?xml encoding=')) {
            $dom->removeChild($node);
        }
    }

    return $dom;
}

function findFormById(DOMDocument $dom, string $formId): ?DOMElement
{
    foreach ($dom->getElementsByTagName('form') as $form) {
        if ($form->getAttribute('id') === $formId) {
            return $form;
        }
    }
    return null;
}

/**
 * @return array<string, mixed>
 */
function loadFormConfig(DOMDocument $dom, string $formId): array
{
    $wantedId = 'form-config-' . $formId;

    foreach ($dom->getElementsByTagName('script') as $script) {
        $type = strtolower(trim($script->getAttribute('type')));
        if ($type !== 'application/json' && $type !== 'json') {
            continue;
        }
        if ($script->getAttribute('id') !== $wantedId) {
            continue;
        }

        try {
            $config = json_decode($script->textContent, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON in form configuration', 0, $e);
        }

        if (!is_array($config)) {
            throw new RuntimeException('Form configuration must be a JSON object');
        }

        return $config;
    }

    throw new RuntimeException('No matching form configuration found');
}

function findElementByAttribute(DOMDocument|DOMElement $scope, string $attribute, ?string $value = null): ?DOMElement
{
    foreach ($scope->getElementsByTagName('*') as $element) {
        if (!$element->hasAttribute($attribute)) {
            continue;
        }
        if ($value === null || $element->getAttribute($attribute) === $value) {
            return $element;
        }
    }
    return null;
}

function findElementById(DOMElement $scope, string $id): ?DOMElement
{
    foreach ($scope->getElementsByTagName('*') as $element) {
        if ($element->getAttribute('id') === $id) {
            return $element;
        }
    }
    return null;
}

/**
 * Find an error element linked from the field controls through ARIA attributes.
 *
 * @param list<DOMElement> $controls
 */
function findErrorElementForControls(DOMElement $form, array $controls): ?DOMElement
{
    foreach ($controls as $control) {
        foreach (['aria-errormessage', 'aria-describedby'] as $attribute) {
            $ids = trim($control->getAttribute($attribute));
            if ($ids === '') {
                continue;
            }

            foreach (preg_split('/\s+/', $ids) as $id) {
                $element = findElementById($form, $id);
                if ($element === null) {
                    continue;
                }

                $classes = ' ' . $element->getAttribute('class') . ' ';
                if (str_contains($classes, ' form-error ') || str_ends_with($id, '-error') || str_starts_with($id, 'error-')) {
                    return $element;
                }
            }
        }
    }

    return null;
}

function makeErrorElementId(DOMElement $form, string $field): string
{
    $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', $field) ?: 'field';
    $id = $base . '-error';
    $suffix = 2;

    while (findElementById($form, $id) !== null) {
        $id = $base . '-error-' . $suffix;
        $suffix++;
    }

    return $id;
}

function ensureAriaRelationship(DOMElement $control, string $errorId): void
{
    $describedBy = trim($control->getAttribute('aria-describedby'));
    $ids = $describedBy === '' ? [] : preg_split('/\s+/', $describedBy);

    if (!in_array($errorId, $ids, true)) {
        $ids[] = $errorId;
        $control->setAttribute('aria-describedby', implode(' ', $ids));
    }

    if (trim($control->getAttribute('aria-errormessage')) === '') {
        $control->setAttribute('aria-errormessage', $errorId);
    }
}

/**
 * @return array<string, list<DOMElement>>
 */
function collectFormControls(DOMElement $form): array
{
    $controls = [];

    foreach (['input', 'textarea', 'select'] as $tagName) {
        foreach ($form->getElementsByTagName($tagName) as $control) {
            if ($control->hasAttribute('disabled')) {
                continue;
            }

            $name = trim($control->getAttribute('name'));
            if ($name === '') {
                continue;
            }

            if ($tagName === 'input') {
                $type = strtolower($control->getAttribute('type') ?: 'text');
                if (in_array($type, ['submit', 'button', 'reset', 'image', 'file', 'hidden'], true)) {
                    continue;
                }
            }

            $fieldName = preg_replace('/\[\]$/', '', $name);
            $controls[$fieldName][] = $control;
        }
    }

    return $controls;
}

function valueLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function firstControlAttribute(array $controls, string $attribute): ?string
{
    foreach ($controls as $control) {
        if ($control->hasAttribute($attribute)) {
            return $control->getAttribute($attribute);
        }
    }
    return null;
}

function matchesPattern(string $pattern, string $value): bool
{
    $regex = '~\A(?:' . str_replace('~', '\~', $pattern) . ')\z~u';
    $result = @preg_match($regex, $value);

    if ($result === false) {
        $error = preg_last_error();
        if ($error === PREG_BAD_UTF8_ERROR || $error === PREG_BAD_UTF8_OFFSET_ERROR) {
            // Invalid UTF-8 in submitted input is a validation failure, not a
            // server configuration error.
            return false;
        }
        throw new RuntimeException('Invalid pattern in validation configuration');
    }

    return $result === 1;
}

function parseDateTimeValueForValidation(string $type, string $value): ?float
{
    $utc = new DateTimeZone('UTC');

    if ($type === 'date') {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) !== 1 || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);
        return $dt === false ? null : $dt->getTimestamp() / 86400;
    }

    if ($type === 'time') {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,3}))?)?$/', $value, $match) !== 1) {
            return null;
        }
        $seconds = (int) $match[1] * 3600 + (int) $match[2] * 60 + (int) ($match[3] ?? 0);
        if (($match[4] ?? '') !== '') {
            $seconds += (float) ('0.' . $match[4]);
        }
        return (float) $seconds;
    }

    if ($type === 'datetime-local') {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T((?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,3})?)?)$/', $value, $match) !== 1) {
            return null;
        }
        if (!checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($value, $utc);
        } catch (Throwable) {
            return null;
        }
        return (float) $dt->getTimestamp();
    }

    if ($type === 'month') {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $value, $match) !== 1) {
            return null;
        }
        return (float) (((int) $match[1]) * 12 + ((int) $match[2] - 1));
    }

    if ($type === 'week') {
        if (preg_match('/^(\d{4})-W(0[1-9]|[1-4]\d|5[0-3])$/', $value, $match) !== 1) {
            return null;
        }
        $year = (int) $match[1];
        $week = (int) $match[2];
        $maxWeek = (int) date('W', strtotime($year . '-12-28'));
        if ($week > $maxWeek) {
            return null;
        }
        try {
            $dt = new DateTimeImmutable(sprintf('%04d-W%02d-1', $year, $week), $utc);
        } catch (Throwable) {
            return null;
        }
        return (float) ($dt->getTimestamp() / 604800);
    }

    return null;
}

/**
 * @param list<DOMElement> $controls
 * @return list<array{key:string, params:array<string,string>}>
 */
function validateHtmlControls(array $controls, string $value): array
{
    $errors = [];
    $control = $controls[0];
    $inputType = $control->tagName === 'input'
        ? strtolower($control->getAttribute('type') ?: 'text')
        : '';

    $required = false;
    foreach ($controls as $candidate) {
        if ($candidate->hasAttribute('required')) {
            $required = true;
            break;
        }
    }

    if ($required && $value === '') {
        $errors[] = ['key' => 'required', 'params' => []];
    }

    if ($value === '') {
        return $errors;
    }

    if ($inputType === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = ['key' => 'email', 'params' => []];
    } elseif ($inputType === 'url' && filter_var($value, FILTER_VALIDATE_URL) === false) {
        $errors[] = ['key' => 'url', 'params' => []];
    } elseif (($inputType === 'number' || $inputType === 'range') && !is_numeric($value)) {
        $errors[] = ['key' => 'number', 'params' => []];
    }

    $length = valueLength($value);

    $minLength = firstControlAttribute($controls, 'minlength');
    if ($minLength !== null && is_numeric($minLength)) {
        $minimum = (int) $minLength;
        if ($length < $minimum) {
            $errors[] = ['key' => 'minLength', 'params' => ['min' => (string) $minimum]];
        }
    }

    $maxLength = firstControlAttribute($controls, 'maxlength');
    if ($maxLength !== null && is_numeric($maxLength)) {
        $maximum = (int) $maxLength;
        if ($length > $maximum) {
            $errors[] = ['key' => 'maxLength', 'params' => ['max' => (string) $maximum]];
        }
    }

    if ($inputType === 'number' || $inputType === 'range') {
        if (is_numeric($value)) {
            $min = firstControlAttribute($controls, 'min');
            if ($min !== null && is_numeric($min) && (float) $value < (float) $min) {
                $errors[] = ['key' => 'min', 'params' => ['min' => $min]];
            }

            $max = firstControlAttribute($controls, 'max');
            if ($max !== null && is_numeric($max) && (float) $value > (float) $max) {
                $errors[] = ['key' => 'max', 'params' => ['max' => $max]];
            }

            $step = firstControlAttribute($controls, 'step');
            if ($step !== null && strtolower($step) !== 'any' && is_numeric($step) && (float) $step > 0) {
                $base = 0.0;
                if ($min !== null && is_numeric($min)) {
                    $base = (float) $min;
                }
                $quotient = ((float) $value - $base) / (float) $step;
                if (abs($quotient - round($quotient)) > 1e-9) {
                    $errors[] = ['key' => 'step', 'params' => ['step' => $step]];
                }
            }
        }
    }

    if (in_array($inputType, ['date', 'time', 'datetime-local', 'month', 'week'], true)) {
        $numericValue = parseDateTimeValueForValidation($inputType, $value);
        if ($numericValue === null) {
            $messageKeys = [
                'date' => 'date',
                'time' => 'time',
                'datetime-local' => 'datetimeLocal',
                'month' => 'month',
                'week' => 'week',
            ];
            $errors[] = ['key' => $messageKeys[$inputType], 'params' => []];
        } else {
            $minValue = firstControlAttribute($controls, 'min');
            $minNumeric = null;
            if ($minValue !== null && $minValue !== '') {
                $minNumeric = parseDateTimeValueForValidation($inputType, $minValue);
                if ($minNumeric !== null && $numericValue < $minNumeric) {
                    $errors[] = ['key' => 'min', 'params' => ['min' => $minValue]];
                }
            }

            $maxValue = firstControlAttribute($controls, 'max');
            if ($maxValue !== null && $maxValue !== '') {
                $maxNumeric = parseDateTimeValueForValidation($inputType, $maxValue);
                if ($maxNumeric !== null && $numericValue > $maxNumeric) {
                    $errors[] = ['key' => 'max', 'params' => ['max' => $maxValue]];
                }
            }

            $step = firstControlAttribute($controls, 'step');
            if ($step !== null && strtolower($step) !== 'any' && is_numeric($step) && (float) $step > 0) {
                $base = $minNumeric ?? 0.0;
                $quotient = ($numericValue - $base) / (float) $step;
                if (abs($quotient - round($quotient)) > 1e-6) {
                    $errors[] = ['key' => 'step', 'params' => ['step' => $step]];
                }
            }
        }
    }

    $pattern = firstControlAttribute($controls, 'pattern');
    if ($pattern !== null && $pattern !== '' && !matchesPattern($pattern, $value)) {
        $errors[] = ['key' => 'pattern', 'params' => []];
    }

    return $errors;
}

/**
 * @return array<string, list<array{key:string, params:array<string,string>}>>
 */
function validateJsonRules(mixed $validation, array $post): array
{
    $errors = [];
    if ($validation === null) {
        return $errors;
    }
    if (!is_array($validation)) {
        throw new RuntimeException('Invalid validation configuration');
    }

    foreach ($validation as $field => $rules) {
        if (!is_string($field) || !is_array($rules)) {
            throw new RuntimeException('Invalid validation rule configuration');
        }

        $fieldName = preg_replace('/\[\]$/', '', $field);
        $value = fieldValue($post, $fieldName);

        if (array_key_exists('required', $rules)) {
            if (!is_bool($rules['required'])) {
                throw new RuntimeException('"required" validation rule must be boolean');
            }
            if ($rules['required'] && $value === '') {
                $errors[$fieldName][] = ['key' => 'required', 'params' => []];
            }
        }

        if ($value === '') {
            continue;
        }

        if (array_key_exists('type', $rules)) {
            if (!is_string($rules['type'])) {
                throw new RuntimeException('"type" validation rule must be a string');
            }
            $type = strtolower($rules['type']);
            if ($type === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $errors[$fieldName][] = ['key' => 'email', 'params' => []];
            } elseif ($type === 'url' && filter_var($value, FILTER_VALIDATE_URL) === false) {
                $errors[$fieldName][] = ['key' => 'url', 'params' => []];
            } elseif ($type === 'number' && !is_numeric($value)) {
                $errors[$fieldName][] = ['key' => 'number', 'params' => []];
            } elseif (!in_array($type, ['email', 'url', 'number'], true)) {
                throw new RuntimeException('Unknown validation type: ' . $type);
            }
        }

        $length = valueLength($value);

        if (array_key_exists('minLength', $rules)) {
            if (!is_int($rules['minLength']) || $rules['minLength'] < 0) {
                throw new RuntimeException('"minLength" validation rule must be a non-negative integer');
            }
            if ($length < $rules['minLength']) {
                $errors[$fieldName][] = ['key' => 'minLength', 'params' => ['min' => (string) $rules['minLength']]];
            }
        }

        if (array_key_exists('maxLength', $rules)) {
            if (!is_int($rules['maxLength']) || $rules['maxLength'] < 0) {
                throw new RuntimeException('"maxLength" validation rule must be a non-negative integer');
            }
            if ($length > $rules['maxLength']) {
                $errors[$fieldName][] = ['key' => 'maxLength', 'params' => ['max' => (string) $rules['maxLength']]];
            }
        }

        if (array_key_exists('min', $rules)) {
            if (!is_int($rules['min']) && !is_float($rules['min'])) {
                throw new RuntimeException('"min" validation rule must be a number');
            }
            if (!is_numeric($value)) {
                $errors[$fieldName][] = ['key' => 'number', 'params' => []];
            } elseif ((float) $value < (float) $rules['min']) {
                $errors[$fieldName][] = ['key' => 'min', 'params' => ['min' => (string) $rules['min']]];
            }
        }

        if (array_key_exists('max', $rules)) {
            if (!is_int($rules['max']) && !is_float($rules['max'])) {
                throw new RuntimeException('"max" validation rule must be a number');
            }
            if (!is_numeric($value)) {
                $errors[$fieldName][] = ['key' => 'number', 'params' => []];
            } elseif ((float) $value > (float) $rules['max']) {
                $errors[$fieldName][] = ['key' => 'max', 'params' => ['max' => (string) $rules['max']]];
            }
        }

        if (array_key_exists('step', $rules)) {
            if ((!is_int($rules['step']) && !is_float($rules['step'])) || (float) $rules['step'] <= 0) {
                throw new RuntimeException('"step" validation rule must be a positive number');
            }
            if (!is_numeric($value)) {
                $errors[$fieldName][] = ['key' => 'number', 'params' => []];
            } else {
                $base = 0.0;
                if (array_key_exists('min', $rules) && (is_int($rules['min']) || is_float($rules['min']))) {
                    $base = (float) $rules['min'];
                }
                $step = (float) $rules['step'];
                $quotient = ((float) $value - $base) / $step;
                if (abs($quotient - round($quotient)) > 1e-9) {
                    $errors[$fieldName][] = ['key' => 'step', 'params' => ['step' => (string) $rules['step']]];
                }
            }
        }

        if (array_key_exists('pattern', $rules)) {
            if (!is_string($rules['pattern'])) {
                throw new RuntimeException('"pattern" validation rule must be a string');
            }
            if (!matchesPattern($rules['pattern'], $value)) {
                $errors[$fieldName][] = ['key' => 'pattern', 'params' => []];
            }
        }
    }

    return $errors;
}

/**
 * @param array<string, mixed> $config
 * @param array{key:string, params:array<string,string>} $error
 */
function resolveValidationMessage(array $config, string $field, array $error): string
{
    $key = $error['key'];
    $template = null;

    if (array_key_exists('fieldMessages', $config)) {
        $fieldMessages = $config['fieldMessages'];
        if (!is_array($fieldMessages)) {
            throw new RuntimeException('Invalid "fieldMessages" form configuration');
        }
        if (array_key_exists($field, $fieldMessages)) {
            $fieldMap = $fieldMessages[$field];
            if (!is_array($fieldMap)) {
                throw new RuntimeException('Invalid field message configuration');
            }
            if (array_key_exists($key, $fieldMap)) {
                $template = $fieldMap[$key];
            }
        }
    }

    if ($template === null) {
        $messages = $config['messages'] ?? null;
        if (!is_array($messages)) {
            throw new RuntimeException('Missing "messages" form configuration');
        }
        $template = $messages[$key] ?? null;
    }

    if (!is_string($template) || $template === '') {
        throw new RuntimeException('Missing validation message for rule: ' . $key);
    }

    $replacements = [];
    foreach ($error['params'] as $name => $value) {
        $replacements['{' . $name . '}'] = $value;
    }

    return strtr($template, $replacements);
}

function fieldValue(array $post, string $name): string
{
    if (!array_key_exists($name, $post)) {
        return '';
    }

    $value = $post[$name];
    if (is_array($value)) {
        $parts = [];
        array_walk_recursive($value, static function (mixed $item) use (&$parts): void {
            $parts[] = is_scalar($item) ? (string) $item : '';
        });
        return implode(', ', $parts);
    }

    return is_scalar($value) ? (string) $value : '';
}

function applySubmittedValues(DOMElement $form, array $post): void
{
    foreach ($form->getElementsByTagName('input') as $input) {
        if ($input->hasAttribute('disabled')) {
            continue;
        }

        $type = strtolower($input->getAttribute('type') ?: 'text');
        if (in_array($type, ['submit', 'button', 'reset', 'image', 'file', 'hidden'], true)) {
            continue;
        }

        $name = trim($input->getAttribute('name'));
        if ($name === '') {
            continue;
        }
        $fieldName = preg_replace('/\[\]$/', '', $name);

        if ($type === 'checkbox' || $type === 'radio') {
            $submitted = $post[$fieldName] ?? null;
            $controlValue = $input->getAttribute('value');
            if ($controlValue === '') {
                $controlValue = 'on';
            }

            $checked = false;
            if (is_array($submitted)) {
                $values = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $submitted);
                $checked = in_array($controlValue, $values, true);
            } elseif (is_scalar($submitted)) {
                $checked = (string) $submitted === $controlValue;
            }

            if ($checked) {
                $input->setAttribute('checked', 'checked');
            } else {
                $input->removeAttribute('checked');
            }
            continue;
        }

        if ($type === 'password') {
            $input->setAttribute('value', '');
            continue;
        }

        $submitted = $post[$fieldName] ?? '';
        $input->setAttribute('value', is_scalar($submitted) ? (string) $submitted : '');
    }

    foreach ($form->getElementsByTagName('textarea') as $textarea) {
        if ($textarea->hasAttribute('disabled')) {
            continue;
        }
        $name = trim($textarea->getAttribute('name'));
        if ($name === '') {
            continue;
        }
        $fieldName = preg_replace('/\[\]$/', '', $name);
        $submitted = $post[$fieldName] ?? '';
        $textarea->textContent = is_scalar($submitted) ? (string) $submitted : '';
    }

    foreach ($form->getElementsByTagName('select') as $select) {
        if ($select->hasAttribute('disabled')) {
            continue;
        }
        $name = trim($select->getAttribute('name'));
        if ($name === '') {
            continue;
        }
        $fieldName = preg_replace('/\[\]$/', '', $name);
        $submitted = $post[$fieldName] ?? null;

        $selectedValues = [];
        if (is_array($submitted)) {
            foreach ($submitted as $value) {
                if (is_scalar($value)) {
                    $selectedValues[] = (string) $value;
                }
            }
        } elseif (is_scalar($submitted)) {
            $selectedValues[] = (string) $submitted;
        }

        foreach ($select->getElementsByTagName('option') as $option) {
            $value = $option->hasAttribute('value')
                ? $option->getAttribute('value')
                : trim($option->textContent);
            $selected = in_array($value, $selectedValues, true);
            if ($selected) {
                $option->setAttribute('selected', 'selected');
            } else {
                $option->removeAttribute('selected');
            }
        }
    }
}

/**
 * @param array<string, list<DOMElement>> $controls
 * @param array<string, list<string>> $errors
 */
function injectValidationErrors(
    DOMDocument $dom,
    DOMElement $form,
    array $controls,
    array $errors,
    string $formErrorMessage
): void {
    $firstInvalidControl = null;

    foreach ($errors as $field => $messages) {
        $uniqueMessages = array_values(array_unique(array_filter(
            $messages,
            static fn (mixed $message): bool => is_string($message) && $message !== ''
        )));

        if ($uniqueMessages === []) {
            continue;
        }

        $message = implode(' ', $uniqueMessages);
        $fieldControls = $controls[$field] ?? [];
        if ($firstInvalidControl === null && isset($fieldControls[0])) {
            $firstInvalidControl = $fieldControls[0];
        }
        $errorElement = findErrorElementForControls($form, $fieldControls);

        if ($errorElement === null) {
            $errorElement = $dom->createElement('p');
            $errorElement->setAttribute('class', 'form-error');
            $errorElement->setAttribute('id', makeErrorElementId($form, $field));

            if (isset($fieldControls[0])) {
                $control = $fieldControls[0];
                $parent = $control->parentNode;

                if ($parent !== null) {
                    if ($control->nextSibling !== null) {
                        $parent->insertBefore($errorElement, $control->nextSibling);
                    } else {
                        $parent->appendChild($errorElement);
                    }
                } else {
                    $form->appendChild($errorElement);
                }
            } else {
                $form->appendChild($errorElement);
            }
        }

        $errorId = $errorElement->getAttribute('id');
        if ($errorId === '') {
            $errorId = makeErrorElementId($form, $field);
            $errorElement->setAttribute('id', $errorId);
        }

        $errorElement->textContent = $message;

        foreach ($fieldControls as $control) {
            $control->setAttribute('aria-invalid', 'true');
            ensureAriaRelationship($control, $errorId);
        }
    }

    $summary = null;
    if ($formErrorMessage !== '') {
        $summary = findElementByAttribute($form, 'data-form-error');
        if ($summary === null) {
            $summary = $dom->createElement('div');
            $summary->setAttribute('class', 'form-error');
            $summary->setAttribute('role', 'alert');
            $summary->setAttribute('data-form-error', '');

            if ($form->firstChild !== null) {
                $form->insertBefore($summary, $form->firstChild);
            } else {
                $form->appendChild($summary);
            }
        }
        $summary->textContent = $formErrorMessage;
    }

    if ($firstInvalidControl !== null) {
        $firstInvalidControl->setAttribute('autofocus', 'autofocus');
    } elseif ($summary !== null) {
        $summary->setAttribute('tabindex', '-1');
        $summary->setAttribute('autofocus', 'autofocus');
    }
}

/**
 * @param array<string, mixed> $config
 */
function replaceFormWithSuccess(DOMDocument $dom, DOMElement $form, array $config): void
{
    $template = findElementByAttribute($form, 'data-form-success');
    if ($template === null) {
        $template = findElementByAttribute($dom, 'data-form-success');
    }

    if ($template !== null) {
        $replacement = $template->cloneNode(true);
        if (!$replacement instanceof DOMElement) {
            throw new RuntimeException('Success message template must be an element');
        }
        $replacement->removeAttribute('hidden');
        // Leave the original template in place: it may be shared by other
        // forms on the same page.
    } else {
        $message = $config['successMessage'] ?? null;
        if (!is_string($message) || $message === '') {
            throw new RuntimeException('Missing success message configuration');
        }

        $replacement = $dom->createElement('div');
        $replacement->setAttribute('class', 'form-success');
        $replacement->setAttribute('role', 'status');
        $replacement->textContent = $message;
    }

    if ($form->parentNode === null) {
        throw new RuntimeException('Form has no parent node');
    }

    $form->parentNode->replaceChild($replacement, $form);
}

function assertIdentifier(string $identifier): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
        throw new RuntimeException('Invalid database identifier in form configuration');
    }
    return $identifier;
}

/**
 * @return array<string, mixed>
 */
function appConfig(): array
{
    static $config = null;
    if (is_array($config)) {
        return $config;
    }

    $path = APP_ROOT . '/config.php';
    if (!is_file($path)) {
        $config = [];
        return $config;
    }

    $loaded = require $path;
    if (!is_array($loaded)) {
        throw new RuntimeException('config.php must return an array');
    }

    $config = $loaded;
    return $config;
}

/**
 * @return array<string, mixed>
 */
function mailConfig(): array
{
    $mail = appConfig()['mail'] ?? [];
    if (!is_array($mail)) {
        throw new RuntimeException('Invalid mail configuration');
    }
    return $mail;
}

function database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = appConfig()['database'] ?? [];
    if (!is_array($config)) {
        throw new RuntimeException('Invalid database configuration');
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $driver = is_string($config['driver'] ?? null) ? strtolower($config['driver']) : 'sqlite';

    if ($driver === 'sqlite') {
        $path = $config['sqlite_path'] ?? (APP_ROOT . '/data/forms.sqlite');
        if (!is_string($path) || trim($path) === '') {
            throw new RuntimeException('Invalid SQLite database path');
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create SQLite database directory');
        }

        $dsn = 'sqlite:' . $path;
        $user = null;
        $password = null;
        $options[PDO::ATTR_TIMEOUT] = 5;
    } elseif ($driver === 'dsn') {
        $dsn = $config['dsn'] ?? null;
        if (!is_string($dsn) || $dsn === '') {
            throw new RuntimeException('Invalid database DSN configuration');
        }
        $user = is_string($config['user'] ?? null) ? $config['user'] : null;
        $password = is_string($config['password'] ?? null) ? $config['password'] : null;
    } else {
        throw new RuntimeException('Unsupported database driver: ' . $driver);
    }

    $pdo = new PDO($dsn, $user, $password, $options);

    if ($driver === 'sqlite') {
        $pdo->exec('PRAGMA busy_timeout = 5000');
    }

    return $pdo;
}

function storeInDatabase(mixed $databaseConfig, array $post): void
{
    if ($databaseConfig === null || $databaseConfig === []) {
        return;
    }
    if (!is_array($databaseConfig)) {
        throw new RuntimeException('Invalid database configuration');
    }

    $operations = array_is_list($databaseConfig) ? $databaseConfig : [$databaseConfig];
    if ($operations === []) {
        return;
    }

    $pdo = database();
    $ownTransaction = !$pdo->inTransaction();

    if ($ownTransaction) {
        $pdo->beginTransaction();
    }

    try {
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                throw new RuntimeException('Invalid database operation');
            }

            $table = $operation['table'] ?? null;
            $columns = $operation['columns'] ?? null;
            if (!is_string($table) || !is_array($columns) || $columns === []) {
                throw new RuntimeException('Invalid database table/column configuration');
            }

            $table = assertIdentifier($table);
            $columnNames = [];
            $placeholders = [];
            $values = [];

            foreach ($columns as $field => $column) {
                if (!is_string($field) || !is_string($column)) {
                    throw new RuntimeException('Invalid database column mapping');
                }
                $columnNames[] = assertIdentifier($column);
                $placeholders[] = '?';
                $values[] = fieldValue($post, $field);
            }

            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $table,
                implode(', ', $columnNames),
                implode(', ', $placeholders)
            );

            $statement = $pdo->prepare($sql);
            $statement->execute($values);
        }

        if ($ownTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function mailFrom(): string
{
    $from = mailConfig()['from'] ?? null;
    if (is_string($from) && filter_var($from, FILTER_VALIDATE_EMAIL) !== false) {
        return $from;
    }

    $from = getenv('MAIL_FROM');
    if (is_string($from) && filter_var($from, FILTER_VALIDATE_EMAIL) !== false) {
        return $from;
    }

    return 'no-reply@localhost';
}

function encodeMailHeader(string $value): string
{
    $value = str_replace(["\r", "\n"], ' ', $value);
    if (function_exists('mb_encode_mimeheader')) {
        return mb_encode_mimeheader($value, 'UTF-8');
    }
    return $value;
}

function generateMessageId(): string
{
    $host = preg_replace('/[^A-Za-z0-9.-]/', '', gethostname() ?: 'localhost') ?: 'localhost';
    return '<' . bin2hex(random_bytes(16)) . '@' . $host . '>';
}

/**
 * @return list<string>
 */
function smtpAuthMethods(string $ehloResponse): array
{
    $methods = [];

    foreach (preg_split('/\r\n|\r|\n/', $ehloResponse) as $line) {
        if (preg_match('/^250[ -]AUTH[ =](.+)$/i', $line, $match) !== 1) {
            continue;
        }

        foreach (preg_split('/\s+/', trim($match[1])) as $method) {
            if ($method !== '') {
                $methods[] = strtoupper($method);
            }
        }
    }

    return array_values(array_unique($methods));
}

/**
 * @param list<string> $methods
 */
function smtpAuthenticate(mixed $socket, string $username, string $password, array $methods): void
{
    $usePlain = in_array('PLAIN', $methods, true) && !in_array('LOGIN', $methods, true);

    if ($usePlain) {
        $token = base64_encode("\0" . $username . "\0" . $password);
        $response = smtpCommand($socket, 'AUTH PLAIN ' . $token, [235, 334]);
        if (str_starts_with($response, '334')) {
            smtpCommand($socket, $token, [235]);
        }
        return;
    }

    smtpCommand($socket, 'AUTH LOGIN', [334]);
    smtpCommand($socket, base64_encode($username), [334]);
    smtpCommand($socket, base64_encode($password), [235]);
}

function smtpWrite(mixed $socket, string $data): void
{
    $length = strlen($data);
    $written = 0;

    while ($written < $length) {
        $chunk = @fwrite($socket, substr($data, $written));
        if ($chunk === false || $chunk === 0) {
            throw new RuntimeException('Failed to write SMTP command');
        }
        $written += $chunk;
    }
}

/**
 * @param list<int> $expectedCodes
 */
function smtpReadResponse(mixed $socket, array $expectedCodes): string
{
    $lines = [];
    $code = null;

    while (true) {
        $line = @fgets($socket, 515);
        if ($line === false) {
            $meta = stream_get_meta_data($socket);
            throw new RuntimeException(!empty($meta['timed_out']) ? 'SMTP read timed out' : 'SMTP connection closed');
        }

        $line = rtrim($line, "\r\n");
        $lines[] = $line;

        if (preg_match('/^(\d{3})([ -]?)(.*)$/', $line, $match) !== 1) {
            throw new RuntimeException('Unexpected SMTP response');
        }

        $code = (int) $match[1];
        if ($match[2] !== '-') {
            break;
        }
    }

    if ($code === null || !in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('SMTP error ' . ($code ?? '?') . ': ' . implode(' ', $lines));
    }

    return implode("\n", $lines);
}

/**
 * @param list<int> $expectedCodes
 */
function smtpCommand(mixed $socket, string $command, array $expectedCodes): string
{
    smtpWrite($socket, $command . "\r\n");
    return smtpReadResponse($socket, $expectedCodes);
}

/**
 * @param array<string, mixed> $smtpConfig
 * @param list<string> $to
 * @param list<string> $cc
 * @param list<string> $bcc
 * @param list<string> $replyTo
 */
function sendSmtpEmail(
    array $smtpConfig,
    string $from,
    array $to,
    array $cc,
    array $bcc,
    string $subject,
    string $body,
    array $replyTo = [],
    bool $autoSubmitted = false
): void {
    $host = $smtpConfig['host'] ?? null;
    if (!is_string($host) || trim($host) === '') {
        throw new RuntimeException('Invalid SMTP host');
    }
    $host = trim($host);

    $port = $smtpConfig['port'] ?? 25;
    if (!is_int($port) && !(is_string($port) && ctype_digit($port))) {
        throw new RuntimeException('Invalid SMTP port');
    }
    $port = (int) $port;
    if ($port < 1 || $port > 65535) {
        throw new RuntimeException('Invalid SMTP port');
    }

    $encryption = $smtpConfig['encryption'] ?? 'none';
    $encryption = is_string($encryption) ? strtolower($encryption) : '';
    if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
        throw new RuntimeException('Invalid SMTP encryption');
    }

    $timeout = $smtpConfig['timeout'] ?? 10;
    if (!is_int($timeout) && !is_float($timeout)) {
        throw new RuntimeException('Invalid SMTP timeout');
    }
    $timeout = max(1.0, (float) $timeout);

    $username = $smtpConfig['username'] ?? '';
    $password = $smtpConfig['password'] ?? '';
    if (!is_string($username) || !is_string($password)) {
        throw new RuntimeException('Invalid SMTP credentials');
    }

    $verifyPeer = ($smtpConfig['verify_peer'] ?? true) !== false;
    $scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';

    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeer,
            'peer_name' => $host,
        ],
    ]);

    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client(
        $scheme . '://' . $host . ':' . $port,
        $errno,
        $errstr,
        $timeout,
        STREAM_CLIENT_CONNECT,
        $context
    );

    if ($socket === false) {
        throw new RuntimeException('Could not connect to SMTP server: ' . $errstr);
    }

    stream_set_timeout($socket, (int) ceil($timeout));

    try {
        smtpReadResponse($socket, [220]);

        $helo = $smtpConfig['helo'] ?? '';
        if (!is_string($helo) || trim($helo) === '') {
            $helo = gethostname() ?: 'localhost';
        }
        $helo = preg_replace('/[^A-Za-z0-9.-]/', '', $helo) ?: 'localhost';

        $ehloResponse = smtpCommand($socket, 'EHLO ' . $helo, [250]);

        if ($encryption === 'tls') {
            smtpCommand($socket, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS failed');
            }
            $ehloResponse = smtpCommand($socket, 'EHLO ' . $helo, [250]);
        }

        if ($username !== '') {
            smtpAuthenticate($socket, $username, $password, smtpAuthMethods($ehloResponse));
        }

        smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);

        $envelopeRecipients = array_values(array_unique(array_merge($to, $cc, $bcc)));
        foreach ($envelopeRecipients as $recipient) {
            smtpCommand($socket, 'RCPT TO:<' . $recipient . '>', [250, 251, 252]);
        }

        smtpCommand($socket, 'DATA', [354]);

        $headers = [
            'From: ' . $from,
            'To: ' . implode(', ', $to),
        ];
        if ($cc !== []) {
            $headers[] = 'Cc: ' . implode(', ', $cc);
        }
        $headers[] = 'Subject: ' . encodeMailHeader($subject);
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'Message-ID: ' . generateMessageId();
        if ($replyTo !== []) {
            $headers[] = 'Reply-To: ' . implode(', ', $replyTo);
        }
        if ($autoSubmitted) {
            $headers[] = 'Auto-Submitted: auto-replied';
        }
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $encodedBody = rtrim(chunk_split(base64_encode($body), 76, "\r\n"));
        $messageData = implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody;

        foreach (preg_split('/\r\n|\r|\n/', $messageData) as $line) {
            if (str_starts_with($line, '.')) {
                $line = '.' . $line;
            }
            smtpWrite($socket, $line . "\r\n");
        }
        smtpWrite($socket, ".\r\n");
        smtpReadResponse($socket, [250]);

        try {
            smtpCommand($socket, 'QUIT', [221]);
        } catch (Throwable) {
            // Ignore QUIT errors after the message was accepted.
        }
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
    }
}

/**
 * @param list<string> $recipients
 * @param list<string> $replyTo
 * @param list<string> $cc
 * @param list<string> $bcc
 */
function sendEmailMessage(
    array $recipients,
    string $subject,
    string $body,
    array $replyTo = [],
    array $cc = [],
    array $bcc = [],
    ?string $fromOverride = null,
    bool $autoSubmitted = false
): void {
    $envelopeRecipients = array_values(array_unique(array_merge($recipients, $cc, $bcc)));
    if ($envelopeRecipients === []) {
        throw new RuntimeException('No recipients configured for email');
    }

    $mailConfig = mailConfig();
    $from = $fromOverride ?? mailFrom();
    if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('Invalid sender address');
    }

    $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
    if ($subject === '') {
        throw new RuntimeException('Empty email subject');
    }

    $transport = strtolower(is_string($mailConfig['transport'] ?? null) ? $mailConfig['transport'] : 'mail');

    if ($transport === 'mail') {
        $headers = [
            'From: ' . $from,
            'To: ' . implode(', ', $recipients),
            'Date: ' . date('r'),
            'Message-ID: ' . generateMessageId(),
        ];
        if ($cc !== []) {
            $headers[] = 'Cc: ' . implode(', ', $cc);
        }
        if ($bcc !== []) {
            $headers[] = 'Bcc: ' . implode(', ', $bcc);
        }
        if ($replyTo !== []) {
            $headers[] = 'Reply-To: ' . implode(', ', $replyTo);
        }
        if ($autoSubmitted) {
            $headers[] = 'Auto-Submitted: auto-replied';
        }
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $encodedBody = rtrim(chunk_split(base64_encode($body), 76, "\r\n"));
        if (!@mail(implode(', ', $recipients), encodeMailHeader($subject), $encodedBody, implode("\r\n", $headers))) {
            throw new RuntimeException('Failed to send email');
        }
        return;
    }

    if ($transport === 'smtp') {
        $smtpConfig = $mailConfig['smtp'] ?? null;
        if (!is_array($smtpConfig)) {
            throw new RuntimeException('Invalid SMTP configuration');
        }
        sendSmtpEmail($smtpConfig, $from, $recipients, $cc, $bcc, $subject, $body, $replyTo, $autoSubmitted);
        return;
    }

    throw new RuntimeException('Unsupported mail transport: ' . $transport);
}

/**
 * Resolve an email "to" list. Each entry can be a literal address string or
 * {"field": "field_name"} to use the submitted value of that form field.
 *
 * @return list<string>
 */
function resolveEmailRecipients(mixed $to, array $post): array
{
    if (is_array($to) && !array_is_list($to)) {
        // A single {"field": "name"} reference object.
        $entries = [$to];
    } else {
        $entries = is_array($to) ? $to : [$to];
    }
    $recipients = [];

    foreach ($entries as $entry) {
        if (is_string($entry)) {
            $address = $entry;
        } elseif (is_array($entry) && is_string($entry['field'] ?? null)) {
            $address = fieldValue($post, $entry['field']);
        } else {
            throw new RuntimeException('Invalid recipient configuration');
        }

        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Invalid recipient address');
        }

        $recipients[] = $address;
    }

    return array_values(array_unique($recipients));
}

function sendConfiguredEmails(mixed $emailConfigs, array $post, int &$sentCount = 0): void
{
    if (!is_array($emailConfigs)) {
        throw new RuntimeException('Invalid emails configuration');
    }

    foreach ($emailConfigs as $emailConfig) {
        if (!is_array($emailConfig)) {
            throw new RuntimeException('Invalid email entry');
        }

        $validRecipients = resolveEmailRecipients($emailConfig['to'] ?? null, $post);
        if ($validRecipients === []) {
            throw new RuntimeException('No recipients configured for email');
        }

        $replyTo = array_key_exists('replyTo', $emailConfig)
            ? resolveEmailRecipients($emailConfig['replyTo'], $post)
            : [];
        $cc = array_key_exists('cc', $emailConfig)
            ? resolveEmailRecipients($emailConfig['cc'], $post)
            : [];
        $bcc = array_key_exists('bcc', $emailConfig)
            ? resolveEmailRecipients($emailConfig['bcc'], $post)
            : [];

        $fromOverride = null;
        if (array_key_exists('from', $emailConfig)) {
            $fromList = resolveEmailRecipients($emailConfig['from'], $post);
            if (count($fromList) !== 1) {
                throw new RuntimeException('Email "from" must resolve to exactly one address');
            }
            $fromOverride = $fromList[0];
        }

        $autoSubmitted = $emailConfig['autoSubmitted'] ?? false;
        if (!is_bool($autoSubmitted)) {
            throw new RuntimeException('"autoSubmitted" must be boolean');
        }

        $subject = $emailConfig['subject'] ?? null;
        if (!is_string($subject)) {
            throw new RuntimeException('Invalid email subject');
        }
        $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
        if ($subject === '') {
            throw new RuntimeException('Empty email subject');
        }

        $fields = $emailConfig['fields'] ?? [];
        if (!is_array($fields)) {
            throw new RuntimeException('Invalid email fields');
        }

        $fieldLabels = [];
        if (array_is_list($fields)) {
            foreach ($fields as $field) {
                if (!is_string($field)) {
                    throw new RuntimeException('Invalid email field name');
                }
                $fieldLabels[] = [$field, $field];
            }
        } else {
            foreach ($fields as $field => $label) {
                if (!is_string($field) || !is_string($label)) {
                    throw new RuntimeException('Invalid email field label mapping');
                }
                $fieldLabels[] = [$field, $label];
            }
        }

        $text = $emailConfig['text'] ?? '';
        if (!is_string($text)) {
            throw new RuntimeException('Invalid email static text');
        }

        $lines = [];
        if ($text !== '') {
            $lines[] = $text;
            if ($fieldLabels !== []) {
                $lines[] = '';
            }
        }
        foreach ($fieldLabels as [$field, $label]) {
            $lines[] = $label . ': ' . fieldValue($post, $field);
        }

        $body = implode("\r\n", $lines);
        sendEmailMessage(
            $validRecipients,
            $subject,
            $body,
            $replyTo,
            $cc,
            $bcc,
            $fromOverride,
            $autoSubmitted
        );
        $sentCount++;
    }
}

function renderHtml(DOMDocument $dom, int $status): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $output = $dom->saveHTML();
    if ($output === false) {
        abortWithHttpError(500);
    }

    echo $output;
    exit;
}

function abortWithHttpError(int $status): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    // Apache's ErrorDocument is not reliably applied to PHP-generated
    // responses (especially with PHP-FPM/proxy setups), so serve the matching
    // custom error page from public/ directly when one exists.
    $errorPage = PUBLIC_DIR . DIRECTORY_SEPARATOR . $status . '.html';
    if (is_file($errorPage)) {
        header('Content-Type: text/html; charset=UTF-8');
        readfile($errorPage);
    }

    exit;
}

function isSameOriginRequest(bool $requireHeader = false): bool
{
    $source = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!is_string($source) || trim($source) === '') {
        $source = $_SERVER['HTTP_REFERER'] ?? '';
    }
    if (!is_string($source) || trim($source) === '') {
        // Non-browser clients typically omit both headers.
        return !$requireHeader;
    }

    $sourceParts = parse_url($source);
    if (!is_array($sourceParts) || !isset($sourceParts['host'])) {
        return false;
    }

    $hostHeader = $_SERVER['HTTP_HOST'] ?? '';
    if (
        !is_string($hostHeader)
        || $hostHeader === ''
        || preg_match('/^(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._~-]+)(?::\d{1,5})?$/', $hostHeader) !== 1
    ) {
        return false;
    }

    $hostParts = parse_url('http://' . $hostHeader);
    if (!is_array($hostParts) || !isset($hostParts['host'])) {
        return false;
    }

    if (strtolower($sourceParts['host']) !== strtolower($hostParts['host'])) {
        return false;
    }

    $sourceScheme = strtolower($sourceParts['scheme'] ?? '');
    if (!in_array($sourceScheme, ['http', 'https'], true)) {
        return false;
    }
    $sourcePort = $sourceParts['port'] ?? ($sourceScheme === 'https' ? 443 : 80);
    $hostPort = $hostParts['port'] ?? null;

    if ($hostPort !== null && $sourcePort !== null && $hostPort !== $sourcePort) {
        return false;
    }

    return true;
}

function clientIp(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $remote = is_string($remote) && $remote !== '' ? $remote : 'unknown';

    $httpConfig = appConfig()['http'] ?? [];
    $trustedProxies = is_array($httpConfig) ? ($httpConfig['trusted_proxies'] ?? []) : [];

    if (is_array($trustedProxies) && in_array($remote, $trustedProxies, true)) {
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if (is_string($forwarded) && $forwarded !== '') {
            foreach (array_reverse(explode(',', $forwarded)) as $part) {
                $ip = trim($part);
                if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                if (in_array($ip, $trustedProxies, true)) {
                    continue;
                }
                return $ip;
            }
        }
    }

    return $remote;
}

function pruneDirectoryFiles(string $directory, int $maxAgeSeconds): void
{
    $entries = @scandir($directory);
    if (!is_array($entries)) {
        return;
    }

    $cutoff = time() - max(1, $maxAgeSeconds);
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (!is_file($path)) {
            continue;
        }
        $mtime = @filemtime($path);
        if ($mtime !== false && $mtime < $cutoff) {
            @unlink($path);
        }
    }
}

function checkRateLimit(mixed $config, string $formId, string $path): bool
{
    if (!is_array($config)) {
        throw new RuntimeException('Invalid rateLimit configuration');
    }

    $max = $config['max'] ?? null;
    $window = $config['window'] ?? null;
    if (!is_int($max) || $max < 1) {
        throw new RuntimeException('Invalid rateLimit max configuration');
    }
    if (!is_int($window) || $window < 1) {
        throw new RuntimeException('Invalid rateLimit window configuration');
    }

    $ip = clientIp();

    $directory = APP_ROOT . '/data/rate-limit';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create rate limit directory');
    }

    $key = hash('sha256', $ip . "\0" . $path . "\0" . $formId);
    $file = $directory . DIRECTORY_SEPARATOR . $key . '.json';

    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Unable to open rate limit file');
    }

    $locked = false;

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock rate limit file');
        }
        $locked = true;

        $raw = stream_get_contents($handle);
        $timestamps = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $timestamp) {
                    if (is_int($timestamp) || is_float($timestamp)) {
                        $timestamps[] = (int) $timestamp;
                    }
                }
            }
        }

        $now = time();
        $cutoff = $now - $window;
        $timestamps = array_values(array_filter(
            $timestamps,
            static fn (int $timestamp): bool => $timestamp > $cutoff
        ));

        if (count($timestamps) >= $max) {
            return false;
        }

        $timestamps[] = $now;
        if (!ftruncate($handle, 0) || rewind($handle) === false || fwrite($handle, json_encode($timestamps)) === false) {
            throw new RuntimeException('Unable to write rate limit file');
        }
        fflush($handle);

        if (random_int(1, 100) === 1) {
            pruneDirectoryFiles($directory, max(86400, $window));
        }

        return true;
    } finally {
        if ($locked) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}

function clearSubmissionReservation(?string $file): void
{
    if ($file !== null && $file !== '' && is_file($file)) {
        @unlink($file);
    }
}

function isDuplicateSubmission(int $window, string $formId, string $path, ?string &$reservationFile = null): bool
{
    $reservationFile = null;
    if ($window < 1) {
        return false;
    }

    $post = $_POST;
    ksort($post);
    $signature = json_encode($post, JSON_UNESCAPED_UNICODE);
    if (!is_string($signature)) {
        throw new RuntimeException('Unable to encode submission for dedupe');
    }

    $directory = APP_ROOT . '/data/dedupe';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create dedupe directory');
    }

    $key = hash('sha256', clientIp() . "\0" . $path . "\0" . $formId . "\0" . $signature);
    $file = $directory . DIRECTORY_SEPARATOR . $key . '.json';
    $reservationFile = $file;

    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Unable to open dedupe file');
    }

    $locked = false;

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock dedupe file');
        }
        $locked = true;

        $raw = trim((string) stream_get_contents($handle));
        $now = time();
        $last = ctype_digit($raw) ? (int) $raw : 0;
        $duplicate = $last > 0 && ($now - $last) < $window;

        if (!$duplicate) {
            if (!ftruncate($handle, 0) || rewind($handle) === false || fwrite($handle, (string) $now) === false) {
                throw new RuntimeException('Unable to write dedupe file');
            }
            fflush($handle);

            if (random_int(1, 100) === 1) {
                pruneDirectoryFiles($directory, 86400);
            }
        }

        return $duplicate;
    } finally {
        if ($locked) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}

/**
 * @return list<array<string, mixed>>
 */
function normalizeActions(array $config): array
{
    if (array_key_exists('actions', $config)) {
        $actions = $config['actions'];
        if (!is_array($actions) || !array_is_list($actions)) {
            throw new RuntimeException('"actions" configuration must be a list');
        }
    } else {
        // Backward compatibility with older top-level database/emails config.
        $actions = [];

        if (isset($config['database'])) {
            if (!is_array($config['database'])) {
                throw new RuntimeException('Invalid database configuration');
            }
            $operations = array_is_list($config['database']) ? $config['database'] : [$config['database']];
            foreach ($operations as $operation) {
                if (!is_array($operation)) {
                    throw new RuntimeException('Invalid database action');
                }
                $operation['type'] = 'database';
                $actions[] = $operation;
            }
        }

        if (isset($config['emails'])) {
            if (!is_array($config['emails'])) {
                throw new RuntimeException('Invalid emails configuration');
            }
            foreach ($config['emails'] as $email) {
                if (!is_array($email)) {
                    throw new RuntimeException('Invalid email action');
                }
                $email['type'] = 'email';
                $actions[] = $email;
            }
        }
    }

    $supportedTypes = ['database', 'email', 'push', 'login', 'logout', 'redirect'];
    foreach ($actions as $action) {
        if (!is_array($action) || !is_string($action['type'] ?? null)) {
            throw new RuntimeException('Each action must be an object with a string "type"');
        }
        if (!in_array($action['type'], $supportedTypes, true)) {
            throw new RuntimeException('Unsupported action type: ' . $action['type']);
        }
        if (array_key_exists('continueOnError', $action) && !is_bool($action['continueOnError'])) {
            throw new RuntimeException('"continueOnError" must be boolean');
        }
    }

    return $actions;
}

function isLocalUrlPath(mixed $value): bool
{
    if (!is_string($value) || $value === '' || hasUnsafeUrlCharacters($value)) {
        return false;
    }

    $decoded = rawurldecode($value);
    if ($decoded === '' || $decoded[0] !== '/' || str_starts_with($decoded, '//')) {
        return false;
    }

    return true;
}

/**
 * @param array<string, mixed> $action
 * @return array{url:string|null, urlField:string|null, status:int}
 */
function resolveRedirectAction(array $action): array
{
    $url = $action['url'] ?? null;
    $urlField = $action['urlField'] ?? null;

    if ($url === null && $urlField === null) {
        throw new RuntimeException('Redirect action requires "url" or "urlField"');
    }

    $staticUrl = null;
    if ($url !== null) {
        if (!is_string($url)) {
            throw new RuntimeException('Redirect action "url" must be a string');
        }
        $url = trim($url);
        if ($url === '' || hasUnsafeUrlCharacters($url)) {
            throw new RuntimeException('Invalid redirect URL');
        }
        if (str_starts_with($url, '//')) {
            throw new RuntimeException('Protocol-relative redirect URLs are not allowed');
        }

        $parts = parse_url($url);
        if ($parts === false) {
            throw new RuntimeException('Invalid redirect URL');
        }
        if (isset($parts['scheme'])) {
            $scheme = strtolower($parts['scheme']);
            if (!in_array($scheme, ['http', 'https'], true) || !isset($parts['host'])) {
                throw new RuntimeException('Redirect URL must be relative or http(s)');
            }
        } elseif (str_starts_with(rawurldecode($url), '//')) {
            throw new RuntimeException('Protocol-relative redirect URLs are not allowed');
        }
        $staticUrl = $url;
    }

    $fieldName = null;
    if ($urlField !== null) {
        if (!is_string($urlField) || trim($urlField) === '') {
            throw new RuntimeException('Redirect action "urlField" must be a non-empty string');
        }
        $fieldName = trim($urlField);
    }

    $status = $action['status'] ?? 303;
    if (!is_int($status) || !in_array($status, [301, 302, 303, 307, 308], true)) {
        throw new RuntimeException('Invalid redirect status code');
    }

    return ['url' => $staticUrl, 'urlField' => $fieldName, 'status' => $status];
}

/**
 * @param array{url:string|null, urlField:string|null, status:int} $redirectAction
 */
function resolveRedirectTarget(array $redirectAction): string
{
    $urlField = $redirectAction['urlField'] ?? null;
    if (is_string($urlField) && $urlField !== '') {
        $candidate = $_POST[$urlField] ?? $_GET[$urlField] ?? null;
        if (isLocalUrlPath($candidate)) {
            return $candidate;
        }
    }

    $url = $redirectAction['url'] ?? null;
    if (is_string($url) && $url !== '') {
        return $url;
    }

    throw new RuntimeException('Redirect action has no valid target URL');
}

/**
 * @param list<array<string, mixed>> $actions
 * @return array{url:string|null, urlField:string|null, status:int}|null
 */
function findRedirectAction(array $actions): ?array
{
    $redirect = null;

    foreach ($actions as $action) {
        if ($action['type'] !== 'redirect') {
            continue;
        }
        if ($redirect !== null) {
            throw new RuntimeException('Multiple redirect actions configured');
        }
        $redirect = resolveRedirectAction($action);
    }

    return $redirect;
}

function redirectResponse(string $url, int $status): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    header('Cache-Control: no-store');
    header('Location: ' . $url);
    exit;
}

/**
 * @param array<string, mixed> $config
 * @param array{url:string|null, urlField:string|null, status:int}|null $redirectAction
 */
function sendSuccessResponse(DOMDocument $dom, DOMElement $form, array $config, ?array $redirectAction): never
{
    if ($redirectAction !== null) {
        redirectResponse(resolveRedirectTarget($redirectAction), $redirectAction['status']);
    }

    replaceFormWithSuccess($dom, $form, $config);
    renderHtml($dom, 200);
}

/**
 * Execute actions in order. Database inserts run inside a transaction that is
 * committed only after all actions succeed; redirects are applied afterwards.
 */
function executeFormActions(
    array $actions,
    array $post,
    string $formId,
    string $path,
    ?string $dedupeFile = null
): void {
    $pdo = null;
    $ownTransaction = false;
    $emailsSent = 0;
    $emailTotal = count(array_filter(
        $actions,
        static fn (array $action): bool => $action['type'] === 'email'
    ));
    $currentAction = 'validation';

    try {
        foreach ($actions as $action) {
            $type = $action['type'];
            $currentAction = $type;

            if ($type === 'database') {
                $pdo = database();
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $ownTransaction = true;
                }
                storeInDatabase($action, $post);
            } elseif ($type === 'email') {
                try {
                    sendConfiguredEmails([$action], $post, $emailsSent);
                } catch (Throwable $e) {
                    if (($action['continueOnError'] ?? false) === true) {
                        error_log(sprintf(
                            'Optional action "%s" failed for "%s" at %s: %s',
                            $type,
                            $formId,
                            $path,
                            $e->getMessage()
                        ));
                        continue;
                    }
                    throw $e;
                }
            } elseif ($type === 'push') {
                try {
                    sendPushNotification($action, $post);
                } catch (Throwable $e) {
                    if (($action['continueOnError'] ?? false) === true) {
                        error_log(sprintf(
                            'Optional action "%s" failed for "%s" at %s: %s',
                            $type,
                            $formId,
                            $path,
                            $e->getMessage()
                        ));
                        continue;
                    }
                    throw $e;
                }
            } elseif ($type === 'login') {
                $usernameField = is_string($action['usernameField'] ?? null) ? $action['usernameField'] : 'username';
                $passwordField = is_string($action['passwordField'] ?? null) ? $action['passwordField'] : 'password';
                $username = trim(fieldValue($post, $usernameField));
                $password = $post[$passwordField] ?? '';
                if (!is_string($password)) {
                    $password = '';
                }

                if ($username === '' || $password === '' || !attemptAuthLogin($username, $password)) {
                    $failure = $action['failureMessage'] ?? null;
                    if (!is_string($failure) || trim($failure) === '') {
                        throw new RuntimeException('Login action requires a "failureMessage"');
                    }
                    throw new FormActionUserException($failure);
                }
            } elseif ($type === 'logout') {
                logoutAuth();
            } elseif ($type === 'redirect') {
                // The redirect response is applied after all actions succeed.
                continue;
            } else {
                throw new RuntimeException('Unsupported action type: ' . $type);
            }
        }

        if ($ownTransaction && $pdo instanceof PDO) {
            $pdo->commit();
        }
    } catch (FormActionUserException $e) {
        if ($ownTransaction && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        clearSubmissionReservation($dedupeFile);
        throw $e;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        clearSubmissionReservation($dedupeFile);

        error_log(sprintf(
            'Form processing failed for "%s" at %s during "%s" after %d/%d email(s): %s',
            $formId,
            $path,
            $currentAction,
            $emailsSent,
            $emailTotal,
            $e->getMessage()
        ));
        abortWithHttpError(500);
    }
}

function runFormProcessor(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        abortWithHttpError(405);
    }

    $requestPath = requestPath();

    // Server-side page corresponding to the request path (the same file GET serves).
    $getTarget = resolveGetTarget($requestPath);
    $getBody = $getTarget !== null ? file_get_contents($getTarget) : null;

    $formId = $_POST['form_id'] ?? null;
    if (!is_string($formId) || !preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $formId)) {
        abortWithHttpError(400);
    }

    $dedupeFile = null;

    try {
        if ($getBody === null || $getBody === false) {
            throw new FormRequestException('No server-side page found for this path');
        }

        $dom = parsePageHtml($getBody);

        $form = findFormById($dom, $formId);
        if ($form === null) {
            throw new FormRequestException('Form not found by id');
        }

        $config = loadFormConfig($dom, $formId);
        $actions = normalizeActions($config);
        $redirectAction = findRedirectAction($actions);

        if (array_key_exists('sameOrigin', $config)) {
            $sameOrigin = $config['sameOrigin'];
            if (!is_bool($sameOrigin) && $sameOrigin !== 'strict') {
                throw new RuntimeException('"sameOrigin" configuration must be boolean or "strict"');
            }
            if ($sameOrigin !== false && !isSameOriginRequest($sameOrigin === 'strict')) {
                abortWithHttpError(403);
            }
        }

        if (array_key_exists('honeypot', $config)) {
            if (!is_string($config['honeypot']) || trim($config['honeypot']) === '') {
                throw new RuntimeException('Invalid honeypot configuration');
            }
            if (fieldValue($_POST, $config['honeypot']) !== '') {
                // Pretend success for bots so they get no feedback.
                sendSuccessResponse($dom, $form, $config, $redirectAction);
            }
        }

        if (array_key_exists('rateLimit', $config)) {
            if (!checkRateLimit($config['rateLimit'], $formId, $requestPath)) {
                abortWithHttpError(429);
            }
        }

        // Validate using both HTML constraints and JSON rules.
        $controls = collectFormControls($form);
        $errors = [];

        foreach ($controls as $fieldName => $fieldControls) {
            foreach (validateHtmlControls($fieldControls, fieldValue($_POST, $fieldName)) as $error) {
                $errors[$fieldName][] = $error;
            }
        }

        foreach (validateJsonRules($config['validation'] ?? null, $_POST) as $fieldName => $fieldErrors) {
            foreach ($fieldErrors as $error) {
                $errors[$fieldName][] = $error;
            }
        }

        if ($errors !== []) {
            $resolvedErrors = [];
            foreach ($errors as $fieldName => $fieldErrors) {
                foreach ($fieldErrors as $error) {
                    $resolvedErrors[$fieldName][] = resolveValidationMessage($config, $fieldName, $error);
                }
            }

            $formErrorMessage = is_string($config['errorMessage'] ?? null)
                ? $config['errorMessage']
                : '';

            applySubmittedValues($form, $_POST);
            injectValidationErrors($dom, $form, $controls, $resolvedErrors, $formErrorMessage);
            renderHtml($dom, 422);
        }

        if (array_key_exists('dedupeWindow', $config)) {
            $dedupeWindow = $config['dedupeWindow'];
            if (!is_int($dedupeWindow) || $dedupeWindow < 0) {
                throw new RuntimeException('Invalid dedupeWindow configuration');
            }
            if ($dedupeWindow > 0 && isDuplicateSubmission($dedupeWindow, $formId, $requestPath, $dedupeFile)) {
                sendSuccessResponse($dom, $form, $config, $redirectAction);
            }
        }

        executeFormActions($actions, $_POST, $formId, $requestPath, $dedupeFile);

        sendSuccessResponse($dom, $form, $config, $redirectAction);
    } catch (FormActionUserException $e) {
        clearSubmissionReservation($dedupeFile);
        applySubmittedValues($form, $_POST);
        injectValidationErrors($dom, $form, $controls, [], $e->getMessage());
        renderHtml($dom, 422);
    } catch (FormRequestException $e) {
        clearSubmissionReservation($dedupeFile);
        error_log(sprintf('Form request rejected for "%s" at %s: %s', $formId, $requestPath, $e->getMessage()));
        abortWithHttpError(400);
    } catch (Throwable $e) {
        clearSubmissionReservation($dedupeFile);
        error_log(sprintf('Form handling failed for "%s" at %s: %s', $formId, $requestPath, $e->getMessage()));
        abortWithHttpError(500);
    }
}
