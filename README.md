# Static HTML forms with server-side processing

Except for this introduction, this project and README were generated with AI.
The idea behind them is a simple human one: many small websites ("WordPress
scale") are almost entirely static, but still need a little dynamic
interaction, such as a contact form.

Traditionally, a site like that was built inside a CMS. The CMS then becomes a
runtime dependency, which makes the site fragile and adds work for security and
long-term maintenance.

Static site generators avoid that, but server-side form processing has to go
somewhere else. Usually it ends up in an external service, embedded through an
iframe or called from JavaScript. The page layout and the form handling are
then kept in separate places and drift apart over time.

This project takes a middle route:

- GET requests are served from static files.
- POST requests go to a single PHP endpoint.

The PHP endpoint gets its behaviour from metadata in the static HTML page. The
form's HTML attributes describe simple validation; a JSON block in the same
page covers actions, messages and other settings. Because the configuration is
read from the server's own copy of the page rather than from the request, the
client does not need to be trusted.

The PHP script is a single, fairly small file. It can be reviewed and hardened
once instead of living inside a different CMS or framework. Another program
could implement the same rules, but for small sites on shared hosting PHP is
still the easiest option.

## Project layout

```text
config.php                 # server secrets/config: database, SMTP, trusted proxies
schema.sql                 # SQLite schema for the example contact form
data/                      # SQLite DB, rate-limit and dedupe files (not web-accessible)
src/forms.php              # form-processing implementation
tests/run.php              # automated checks (php tests/run.php)
public/                    # document root
├── .htaccess              # routes POST to process.php
├── process.php            # thin entry point
└── contact/
    ├── index.html         # example contact form + embedded config
    └── danke/index.html   # example redirect target
```

### Deployment

- Point the web server document root at `public/`.
- Put `config.php` and `data/` outside the document root (already the layout here).
- `.htaccess` needs `mod_rewrite` and `AllowOverride FileInfo` (or `All`).
  If the app is served under a subdirectory, adjust `RewriteBase` in
  `public/.htaccess` to that path.
- `data/` must be writable by the web-server user.
- `public/.htaccess` configures `/404.html` and `/500.html` as error pages;
  adjust those paths if deployed under a subdirectory.
- Initialize SQLite with:

  ```sh
  sqlite3 data/forms.sqlite < schema.sql
  ```

- Run tests with:

  ```sh
  php tests/run.php
  ```

## How a form works

1. `GET /contact/` is served directly from `public/contact/index.html`; no PHP
   runs for the page view.
2. Any `POST` (any path) is rewritten to `public/process.php`.
3. `process.php` reads the corresponding server-side HTML page from `public/`
   (same path as the request), parses it, and finds:
   - the `<form>` whose `id` matches the hidden submitted `form_id`
   - the `<script type="application/json" id="form-config-<form_id>">` config
4. Submitted values are validated using the HTML constraint attributes and the
   JSON `validation` rules.
5. On validation errors, the page is re-rendered with HTTP `422`, preserved
   values, and injected accessible error messages.
6. On success, configured `actions` run in order, then the response redirects
   or replaces the form with a success message.

### Required HTML structure

```html
<form id="contact" method="post" action="">
  <input type="hidden" name="form_id" value="contact" />

  <label for="email">E-Mail</label>
  <input
    id="email"
    name="email"
    type="email"
    required
    aria-describedby="email-error"
  />
  <p class="form-error" id="email-error"></p>

  <button type="submit">Senden</button>
</form>

<script type="application/json" id="form-config-contact">
  {
    "messages": { "required": "Required" },
    "actions": [{ "type": "redirect", "url": "danke/" }]
  }
</script>
```

Rules:

- `form_id` on the hidden field must equal the `<form id="...">`.
- The config script id must be `form-config-<form_id>`.
- Field `name` attributes are what actions and validation reference.
- Error elements are linked through `aria-describedby="<id>"` (and
  `aria-errormessage` is added by the server). If missing, one is created.
- Use `data-form-error` on an optional form-level error summary element.
- Use `data-form-success` on a hidden success block. It is cloned, unhidden,
  and replaces the form on success unless a `redirect` action is used.
- Multiple forms on one page are supported: use distinct form ids, hidden
  `form_id` values, and matching config script ids.
- Success templates outside the form are shared and left in place for other
  forms.

## Configuration reference

The whole config is embedded in the public HTML page, so **never put secrets
or private API keys in it**. Secrets belong in `config.php`.

### Top-level options

| Key              | Type                        | Purpose                                                                                                     |
| ---------------- | --------------------------- | ----------------------------------------------------------------------------------------------------------- |
| `messages`       | object                      | Global validation message templates keyed by rule. Required if validation can fail.                         |
| `fieldMessages`  | object                      | Per-field message overrides: `{"field": {"rule": "template"}}`.                                             |
| `validation`     | object                      | JSON validation rules per field (see below).                                                                |
| `actions`        | array                       | Ordered list of actions to run on success.                                                                  |
| `errorMessage`   | string                      | Form-level summary shown on validation errors.                                                              |
| `successMessage` | string                      | Fallback success text if no `[data-form-success]` is present.                                               |
| `sameOrigin`     | `false`, `true`, `"strict"` | `true` checks Origin/Referer when present; `"strict"` requires one; false disables.                         |
| `honeypot`       | string                      | Name of a hidden trap field. Filled → fake success, no actions run.                                         |
| `rateLimit`      | object                      | `{"max": 10, "window": 3600}` per IP + path + form id.                                                      |
| `dedupeWindow`   | int                         | Seconds during which an identical submission is treated as success without rerunning actions. `0` disables. |

Validation message templates support `{min}`, `{max}` and `{step}`
placeholders.

Message keys: `required`, `email`, `url`, `number`, `minLength`, `maxLength`,
`min`, `max`, `step`, `date`, `time`, `datetimeLocal`, `month`, `week`,
`pattern`.

### Validation

HTML constraints are read from the form controls and combined with JSON rules
(both apply):

- HTML attributes: `required`, `type="email|url|number|range|date|time|datetime-local|month|week"`,
  `minlength`, `maxlength`, `min`, `max`, `step`, `pattern`.
- JSON `validation` per field: `required`, `type` (`email`, `url`, `number`),
  `minLength`, `maxLength`, `min`, `max`, `step`, `pattern`.

```json
"validation": {
  "quantity": {"required": true, "type": "number", "min": 1, "step": 2},
  "email": {"type": "email", "maxLength": 254}
}
```

### Actions

`actions` is executed in order. Supported types are `database`, `email`, and
`redirect`. Unknown types cause a configuration error (`500`).

Database actions run inside one transaction; if any later action fails, the
database changes are rolled back. Place database actions before email actions
if you want DB failure to prevent emails from being sent. A partially sent
email sequence cannot be undone by a transaction; failures are logged with
the count of emails already sent.

#### `database` action

```json
{
  "type": "database",
  "table": "contact_messages",
  "columns": { "name": "name", "email": "email", "message": "message" }
}
```

`columns` maps submitted field names to table column names. Table/column names
must be simple identifiers (`[A-Za-z_][A-Za-z0-9_]*`); values use prepared
statements.

#### `email` action

```json
{
  "type": "email",
  "to": ["owner@example.com", { "field": "email" }],
  "cc": ["office@example.com"],
  "bcc": [{ "field": "copy_to" }],
  "replyTo": { "field": "email" },
  "from": "forms@example.com",
  "subject": "New contact form submission",
  "fields": { "name": "Name", "email": "E-Mail", "message": "Message" },
  "text": "Static intro text.",
  "autoSubmitted": true
}
```

- `to` is required. `to`, `cc`, `bcc`, `replyTo`, and `from` accept literal
  email strings or `{"field": "name"}` field references.
- `fields` can be a list of field names or a `{field: label}` map.
- Message body is plain text: optional static `text` followed by
  `label: value` lines.
- `autoSubmitted: true` adds `Auto-Submitted: auto-replied` (useful for
  auto-replies).
- Messages are UTF-8, plain text, base64-encoded, and include `Date` and
  `Message-ID` headers.

#### `redirect` action

```json
{ "type": "redirect", "url": "danke/", "status": 303 }
```

- Runs after all other actions succeed.
- `url` may be relative (`danke/`, `/thank-you`) or absolute `http(s)://`.
  Protocol-relative URLs (`//host`) and other schemes are rejected.
- `status` defaults to `303`; allowed: `301`, `302`, `303`, `307`, `308`.
- Only one redirect action is allowed.

#### Legacy top-level `database` / `emails`

Older configs using top-level `database` and `emails` are still normalized into
actions for backward compatibility. New pages should use `actions`.

## Responses

| Situation                                      | Response                                                                                                        |
| ---------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Validation failed                              | `422` with the original page, preserved values, errors, ARIA links and `autofocus` on the first invalid control |
| Success without `redirect` action              | `200` with the form replaced by the success template/config message                                             |
| Success with `redirect` action                 | `303` (or configured status) `Location` redirect                                                                |
| Honeypot filled or duplicate submission        | Same success response, no actions run                                                                           |
| Invalid `form_id`, missing page/form/config    | `400`                                                                                                           |
| Cross-origin request with `sameOrigin` enabled | `403`                                                                                                           |
| Non-POST request to `process.php`              | `405` with `Allow: POST`                                                                                        |
| Rate limit exceeded                            | `429`                                                                                                           |
| Unexpected/server/config error                 | `500`                                                                                                           |

For `400`/`403`/`405`/`429`/`500`, `process.php` sets the HTTP status and
serves `public/<status>.html` directly if that file exists (so PHP-generated
`500` responses show `public/500.html` even with PHP-FPM/proxy setups). If no
matching file exists it returns a bare status. `public/404.html` and
`public/500.html` are also configured via `ErrorDocument` in
`public/.htaccess` for errors generated by Apache itself.

## Server configuration (`config.php`)

`config.php` lives outside `public/` and returns an array:

```php
return [
    'database' => [
        'driver' => 'sqlite',
        'sqlite_path' => __DIR__ . '/data/forms.sqlite',
        // Or:
        // 'driver' => 'dsn',
        // 'dsn' => 'mysql:host=localhost;dbname=app;charset=utf8mb4',
        // 'user' => 'app',
        // 'password' => 'secret',
    ],
    'http' => [
        // Only honored when REMOTE_ADDR is in this list.
        'trusted_proxies' => [],
    ],
    'mail' => [
        'transport' => 'smtp', // or 'mail'
        'from' => 'no-reply@example.com',
        'smtp' => [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls', // 'tls' STARTTLS, 'ssl' implicit TLS, 'none'
            'username' => 'smtp-user@example.com',
            'password' => 'change-me',
            'timeout' => 10,
            'verify_peer' => true,
            'helo' => '',
        ],
    ],
];
```

Keep real credentials out of version control.

## Example

See `public/contact/index.html` for a complete German contact form with:

- HTML + JSON validation and per-field messages
- honeypot, rate limit, dedupe, same-origin check
- database insert action
- multiple email actions (`replyTo`, field-based recipient, static labels,
  auto-submitted confirmation)
- redirect action to `contact/danke/`

## Known limitations

- Configuration embedded in HTML is public; secrets must stay in `config.php`.
- CSRF protection is header-based only (`Origin`/`Referer`); there is no session
  token for static pages.
- Only `database`, `email`, and `redirect` actions exist today. Other action
  types (webhooks, files, SMS, etc.) can be added to `normalizeActions()` and
  `executeFormActions()` later.
- Rate limiting and dedupe use local files under `data/`; multi-server setups
  would need shared storage.
- File upload fields, attachments, and HTML email templates are not handled.
