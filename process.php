<?php

declare(strict_types=1);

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

/**
 * Resolve the static file Apache would serve for a GET to the path.
 */
function resolveGetTarget(string $urlPath): ?string
{
    $root = realpath(__DIR__) ?: __DIR__;

    $relativePath = stripBaseUrl($urlPath);
    if ($relativePath === null) {
        return null;
    }

    $relative = rawurldecode($relativePath);
    if (str_contains($relative, "\0")) {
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
        throw new RuntimeException('Invalid pattern in validation configuration');
    }

    return $result === 1;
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
function resolveValidationMessage(array $config, array $error): string
{
    $messages = $config['messages'] ?? null;
    if (!is_array($messages)) {
        throw new RuntimeException('Missing "messages" form configuration');
    }

    $key = $error['key'];
    $template = $messages[$key] ?? null;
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
}

/**
 * @param array<string, mixed> $config
 */
function replaceFormWithSuccess(DOMDocument $dom, DOMElement $form, array $config): void
{
    $template = findElementByAttribute($form, 'data-form-success');
    $templateInsideForm = $template !== null;

    if ($template === null) {
        $template = findElementByAttribute($dom, 'data-form-success');
    }

    if ($template !== null) {
        $replacement = $template->cloneNode(true);
        if (!$replacement instanceof DOMElement) {
            throw new RuntimeException('Success message template must be an element');
        }
        $replacement->removeAttribute('hidden');

        if (!$templateInsideForm && $template->parentNode !== null) {
            $template->parentNode->removeChild($template);
        }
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

    $path = __DIR__ . '/config.php';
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
        $path = $config['sqlite_path'] ?? (__DIR__ . '/data/forms.sqlite');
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

        $statement = database()->prepare($sql);
        $statement->execute($values);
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
 * @param list<string> $recipients
 */
function sendSmtpEmail(array $smtpConfig, string $from, array $recipients, string $subject, string $body): void
{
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

        smtpCommand($socket, 'EHLO ' . $helo, [250]);

        if ($encryption === 'tls') {
            smtpCommand($socket, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS failed');
            }
            smtpCommand($socket, 'EHLO ' . $helo, [250]);
        }

        if ($username !== '') {
            smtpCommand($socket, 'AUTH LOGIN', [334]);
            smtpCommand($socket, base64_encode($username), [334]);
            smtpCommand($socket, base64_encode($password), [235]);
        }

        smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);

        foreach ($recipients as $recipient) {
            smtpCommand($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        }

        smtpCommand($socket, 'DATA', [354]);

        $headers = [
            'From: ' . $from,
            'To: ' . implode(', ', $recipients),
            'Subject: ' . encodeMailHeader($subject),
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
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
 */
function sendEmailMessage(array $recipients, string $subject, string $body): void
{
    if ($recipients === []) {
        throw new RuntimeException('No recipients configured for email');
    }

    $mailConfig = mailConfig();
    $from = mailFrom();
    $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
    if ($subject === '') {
        throw new RuntimeException('Empty email subject');
    }

    $transport = strtolower(is_string($mailConfig['transport'] ?? null) ? $mailConfig['transport'] : 'mail');

    if ($transport === 'mail') {
        $headers = [
            'From: ' . $from,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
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
        sendSmtpEmail($smtpConfig, $from, $recipients, $subject, $body);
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
    $entries = is_array($to) ? $to : [$to];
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

function sendConfiguredEmails(mixed $emailConfigs, array $post): void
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

        $text = $emailConfig['text'] ?? '';
        if (!is_string($text)) {
            throw new RuntimeException('Invalid email static text');
        }

        $lines = [];
        if ($text !== '') {
            $lines[] = $text;
            if ($fields !== []) {
                $lines[] = '';
            }
        }
        foreach ($fields as $field) {
            if (!is_string($field)) {
                throw new RuntimeException('Invalid email field name');
            }
            $lines[] = $field . ': ' . fieldValue($post, $field);
        }

        $body = implode("\r\n", $lines);
        sendEmailMessage($validRecipients, $subject, $body);
    }
}

function renderHtml(DOMDocument $dom, int $status): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');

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
    exit;
}

$requestPath = requestPath();

// Server-side page corresponding to the request path (the same file GET serves).
$getTarget = resolveGetTarget($requestPath);
$getBody = $getTarget !== null ? file_get_contents($getTarget) : null;

$formId = $_POST['form_id'] ?? null;
if (!is_string($formId) || !preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $formId)) {
    abortWithHttpError(400);
}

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
                $resolvedErrors[$fieldName][] = resolveValidationMessage($config, $error);
            }
        }

        $formErrorMessage = is_string($config['errorMessage'] ?? null)
            ? $config['errorMessage']
            : '';

        applySubmittedValues($form, $_POST);
        injectValidationErrors($dom, $form, $controls, $resolvedErrors, $formErrorMessage);
        renderHtml($dom, 422);
    }

    // Validation passed: perform the configured backend work.
    try {
        if (isset($config['emails'])) {
            sendConfiguredEmails($config['emails'], $_POST);
        }
        if (isset($config['database'])) {
            storeInDatabase($config['database'], $_POST);
        }
    } catch (Throwable $e) {
        error_log('Form processing failed: ' . $e->getMessage());
        abortWithHttpError(500);
    }

    replaceFormWithSuccess($dom, $form, $config);
    renderHtml($dom, 200);
} catch (FormRequestException $e) {
    error_log('Form request rejected: ' . $e->getMessage());
    abortWithHttpError(400);
} catch (Throwable $e) {
    error_log('Form handling failed: ' . $e->getMessage());
    abortWithHttpError(500);
}
