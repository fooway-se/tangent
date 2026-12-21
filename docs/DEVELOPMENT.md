# Development

Local backend development and integration tests use Docker Compose. The default stack provides PHP 8.4.27 CLI and a real MySQL 8.4 test database. The same stack can be configured for PHP 8.5.12 or MariaDB 11.4. Production installation remains a PHP and MySQL or MariaDB upload for ordinary shared hosting; Composer is only used in the development container.

## Start the environment

```sh
docker compose up -d --build
docker compose exec php composer install
docker compose exec php php bin/migrate.php
docker compose exec -it php php bin/seed-admin.php
```

Composer installs PHPUnit and PHPStan from the `require-dev` section of `composer.json`. PHPStan checks `src/` at level 8 and runs as part of `composer test`; run only the analyzer with `docker compose exec php composer analyse`. These tools do not add runtime dependencies to the release.
The seed command is enabled only when `TANGENT_ENV=development`; enter an admin name, email, and password when prompted. Then open [http://localhost:8081](http://localhost:8081) to sign in. The seed command is for local development; production setup creates the workspace and first admin through the installer, which also saves the public site URL and sender email address in the private config.
If port 8081 is already in use, start the stack with `TANGENT_HTTP_PORT=8082 docker compose up -d --build` and open [http://localhost:8082](http://localhost:8082).

To open the development server from a phone on the same network, browse to `http://<development-machine-LAN-IP>:8081` (replace `8081` if you changed `TANGENT_HTTP_PORT`). This is enough to sign in. Set `TANGENT_APP_URL` to that same address only if Tangent needs to generate invite, password recovery, or GitHub links that you will open from the phone. For example, replace `192.168.1.50` with the machine’s address and run:

```sh
TANGENT_APP_URL=http://192.168.1.50:8081 docker compose up -d --build
```

The default `TANGENT_APP_URL` uses `localhost`; links generated with that default refer to the phone itself when opened there, so use the LAN address above if you need those links on the phone.

To test the PHP 8.5 baseline, rebuild and run the suite with:

```sh
TANGENT_PHP_VERSION=8.5.12 docker compose up -d --build
docker compose exec php composer install
docker compose exec php composer test
```

To run the database integration suite on MariaDB 11.4 instead of MySQL, use a separate volume so the engines never share database files:

```sh
export TANGENT_DB_IMAGE=mariadb
export TANGENT_DB_VERSION=11.4
export TANGENT_DB_VOLUME=mariadb_data
docker compose up -d --build
docker compose exec php composer test
```

Unset those three variables and run `docker compose up -d --build` to switch back to MySQL 8.4. MariaDB 11.4 is an LTS series maintained through May 2029.

Migration 011 stops before applying if one normalized email belongs to multiple legacy accounts. Reconcile those accounts explicitly before retrying; the migration will not silently combine their credentials.

## Workspace invites and password resets

Workspace admins create developer or guest invites from **Workspace admin**. A guest invite must select at least one active project. Tangent emails a random single-use link to the invited address; it expires after seven days and is never returned to the admin or shown in pending invite lists. Only the SHA-256 token hash is stored for new invites. New global accounts choose a password after opening the emailed link, which verifies access to the invited mailbox. Existing accounts must enter their current password before Tangent links the membership. Admins can resend an invite, which invalidates the previous link, or revoke it. Pending invites created before this email flow may still require their emailed verification code.

Tangent has no self-service **Forgot password?** form. After the login attempt limit is reached, the sign-in screen tells the user to contact a workspace admin. An admin can request a one-use, one-hour password reset email from the member list; the reset URL is sent directly to the account email and is never returned to the admin. Completing the reset revokes every active session and API token for the account across workspaces, so a reset also cuts off integrations using that account's tokens.

Configure these values in the host environment or in `config.php` for production:

| Environment variable | `config.php` key | Purpose | Default |
|---|---|---|---|
| `TANGENT_APP_URL` | `app.url` | Public base URL used to build invite, recovery, and notification-summary links; set this to the exact HTTPS site address. | `http://localhost:8080` |
| `TANGENT_MAIL_FROM` | `mail.from` | Sender address used for workspace invitations, password recovery, and notification summaries. The installer saves it in `config.php`; this environment variable overrides that value. | unset |
| `TANGENT_HIBP_ENABLED` | `security.hibp_enabled` | Enables the optional Have I Been Pwned Pwned Passwords range lookup. | `false` |
| `TANGENT_SSE_ENABLED` | `realtime.stream_enabled` | Enables the SSE event stream. Leave disabled on hosts where long-running requests could consume too much of the PHP worker pool. | `false` |
| `TANGENT_SSE_MAX_CONNECTIONS` | `realtime.max_connections` | Global maximum number of active SSE streams across workspaces. Set this below the worker capacity reserved for ordinary requests; only one active stream per workspace user is allowed. | `1` |
| `TANGENT_EMAIL_NOTIFICATIONS_HTTP_TRIGGER_ENABLED` | `email_notifications.http_trigger.enabled` | Enables the optional external HTTP trigger for notification summaries. | `false` |
| `TANGENT_EMAIL_NOTIFICATIONS_HTTP_TRIGGER_TOKEN_HASH` | `email_notifications.http_trigger.token_hash` | SHA-256 hash of the random bearer token used by the external scheduler. | unset |
| `TANGENT_GITHUB_APP_ID` | `github.app_id` | Numeric GitHub App ID for repository selection and pull-request, commit, and check-run tracking. | unset |
| `TANGENT_GITHUB_APP_SLUG` | `github.app_slug` | GitHub App URL slug. | unset |
| `TANGENT_GITHUB_PRIVATE_KEY` | `github.private_key` | GitHub App PEM private key; environment values and single-quoted PHP strings may use `\n` for newlines. | unset |
| `TANGENT_GITHUB_OAUTH_CLIENT_ID` | `github.oauth_client_id` | OAuth client ID for the GitHub App user authorization step. | unset |
| `TANGENT_GITHUB_OAUTH_CLIENT_SECRET` | `github.oauth_client_secret` | OAuth client secret for the GitHub App user authorization step. | unset |
| `TANGENT_GITHUB_WEBHOOK_SECRET` | `github.webhook_secret` | Secret used to verify GitHub webhook signatures. | unset |

Tangent sends plain-text invitation and recovery email through PHP's configured mail transport. Invites fail closed when delivery is unavailable, and no usable invite link is issued. Existing-account invite acceptance still requires the account password. The optional breach lookup sends only the first five hexadecimal characters of the password's SHA-1 hash to the service, verifies the full hash against the returned suffix list, and fails open when the network check is unavailable. Leave it disabled on hosts without outbound HTTPS access.

Email notification summaries are opt-in per active workspace admin. After applying migration 050, configure the public app URL and sender address above, then schedule the bundled PHP CLI runner hourly where PHP CLI jobs are available. It sends a current summary only when the admin has a due subscription and qualifying items; it does not send empty summaries. For example, on a self-hosted Linux server, edit the crontab for the account that can run the site's PHP CLI:

```cron
0 * * * * cd /path/to/tangent && /usr/bin/php bin/email-notification-summaries.php >> /var/log/tangent-email-summaries.log 2>&1
```

Use the PHP executable and writable log location provided by the host. The runner uses the same `mail.from` sender and PHP mail transport as invitations, serializes overlapping runs with a database advisory lock, and can be invoked manually to inspect its sent/empty/failed counts. It is included in generated release packages.

If the host does not allow scheduled PHP commands, an external HTTP scheduler can trigger the same runner. Generate a random token and its SHA-256 hash on a trusted machine:

```sh
php -r '$token = rtrim(strtr(base64_encode(random_bytes(32)), "+/", "-_"), "="); echo "Token: $token\nSHA-256: " . hash("sha256", $token) . "\n";'
```

Enable the endpoint in the private `config.php` and store only the printed hash in Tangent. Put the raw token in the scheduler's `Authorization` header as `Bearer <token>`:

```php
'email_notifications' => [
    'http_trigger' => [
        'enabled' => true,
        'token_hash' => '64-character-sha256-hash',
    ],
],
```

Configure the scheduler to send `POST` requests with an empty body to `https://your-tangent-host/api/v1/cron/email-notification-summaries`. Do not put the token in the URL. A 200 response means the run completed; a 503 response means configuration is invalid or at least one delivery failed, so a later scheduled call can retry. The endpoint is disabled unless explicitly enabled, and it uses the same advisory lock and delivery idempotency as the CLI runner. Requests run synchronously, so set the scheduler timeout above the expected run time and ensure the hosting provider's PHP execution limit allows it. A 15-minute schedule is also safe; Tangent sends only summaries whose saved schedule is due.

The installer writes `config.php` in the private application directory, alongside `src/` and outside `public/`. Existing installations must move their current values into the grouped sections below; upgrades do not rewrite `config.php`, and flat root-level settings are ignored. Keep the `database` section unchanged and preserve your actual values when moving the other settings:

```php
'app' => [
    'workspace_id' => 1,
    'url' => 'https://tangent.example',
],
'security' => [
    'cookie_secure' => true,
    'hibp_enabled' => false,
],
'mail' => [
    'from' => 'no-reply@tangent.example',
],
'realtime' => [
    'stream_enabled' => false,
    'max_connections' => 1,
],
'email_notifications' => [
    'http_trigger' => [
        'enabled' => false,
        'token_hash' => '',
    ],
],
'github' => [],
```

Add any GitHub credentials or repository allowlist inside the `github` section. Keep SSE disabled if the host has too few PHP workers for long-running requests. Environment variables, when available, override the file values. Changes normally apply on the next request; a host's OPcache settings may delay them.

Configure the GitHub App's Setup URL as `{TANGENT_APP_URL}/api/v1/github/setup` and its OAuth callback URL as `{TANGENT_APP_URL}/api/v1/github/setup/authorize`. Use the App's OAuth client ID and secret for the OAuth settings above; the user who starts setup must remain signed into the same Tangent browser session and must be able to manage the selected GitHub installation.

Passwords are NFC-normalized and checked by one shared policy for seed, direct API account creation, invite acceptance, and reset: 15–128 Unicode code points, all characters allowed, no silent truncation, common-password and contextual checks, Argon2id hashing, and hash upgrades at login. This follows the password guidance in [NIST SP 800-63B-4](https://pages.nist.gov/800-63-4/sp800-63b.html): 15 characters for single-factor passwords, blocklist checks, Unicode code-point counting, and no composition rules. Paste and password-manager autofill are supported; scheduled password rotations are not used. The bundled common-password blocklist and its license attribution are in `resources/`.

Login attempts are limited to five per email and source address, plus 100 attempts per source address in 15 minutes. Expired rate-limit buckets are pruned after one day.

When enabled, the HIBP integration uses the [Pwned Passwords range API](https://haveibeenpwned.com/API/v3): it hashes locally with SHA-1, sends only the first five hex characters, then compares the returned suffixes locally.

For the TypeScript UI, install the development compiler and build the browser module using the optional Node container:

```sh
docker compose --profile frontend run --rm frontend ci --ignore-scripts
docker compose --profile frontend run --rm frontend run build
```

See [GitHub pull-request tracking](GITHUB.md) for GitHub App permissions and setup.

## Test-driven development

Write a failing test before implementing behavior, then make the smallest change that passes it and run the full suite:

```sh
docker compose exec php composer test
docker compose --profile frontend run --rm frontend test
```

Tests use the MySQL or MariaDB service configured by Compose. The test database connection is provided through `TANGENT_TEST_DB_HOST`, `TANGENT_TEST_DB_PORT`, `TANGENT_TEST_DB_NAME`, `TANGENT_TEST_DB_USER`, and `TANGENT_TEST_DB_PASSWORD`. Tests must not mock database access; migrations run in setup and each test rolls back its transaction.

Open a shell in the PHP container with:

```sh
docker compose exec php sh
```

Stop the containers with `docker compose down`. Remove the test database volume as well with `docker compose down --volumes`.
