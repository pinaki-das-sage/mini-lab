<!--
Purpose: Introduces the IntelliFlow Hub Day 1 starter kit, its local setup, and ownership boundaries.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# IntelliFlow Hub

IntelliFlow Hub is a learning project for turning vendor invoices into reviewed, approved, and Sage Intacct-ready records. It uses PHP 8, Oracle OCI8, Smarty templates, HTML, CSS, and vanilla JavaScript, with no framework or ORM hiding the fundamentals.

## What Day 1 provides

- An Oracle baseline with vendors, GL accounts, invoices, invoice lines, approval audit logs, constraints, indexes, and sequences.
- A small `OracleDatabase` wrapper that centralizes OCI8 connection handling, named parameter binding, exceptions, and transactions.
- Versioned PHP migrations and optional development sample data: 50 vendors, 50 GL accounts, 50 invoices, 100 invoice lines, and approval history for approved seed invoices.
- A shared Smarty layout, local login, admin-only user management, and a session-based JSON user API.
- A permissions registry and per-object CRUD permissions for non-admin users; the four team pages are still placeholders.

## Directory map

```text
.env.example               # Configuration template; copy to ignored .env.
composer.json, composer.lock # Smarty dependency and reproducible versions.
app/
  common/
    auth/permissions.php   # Registered objects and shared permission checks.
    config/environment.php # Reads .env and process environment settings.
    db/class.db.php        # Shared OCI8 wrapper used by every team.
    view/web.php           # Smarty rendering, login sessions and URL helpers.
  users/                   # Shared user and permission service.
  views/                   # Smarty templates, including the common layout.
  master_data/             # Team 1 domain code.
  ingestion/               # Team 2 domain code and server-side AI integration.
  approvals/               # Team 3 domain code and transactional approval workflow.
  export/                  # Team 4 dashboard queries and Intacct payload transformation.
database/
  001-master-data/         # Vendor and GL-account migrations.
  002-ingestion/           # Invoice and invoice-line migrations.
  003-approvals/           # Approval audit migrations.
  004-export/              # Reserved for the export team; no initial migration.
  005-sample-data/         # Optional development data; runs after schema migrations.
  006-users/               # Users, permissions and initial local admin account.
migration.sh               # Launches the PHP migration runner.
scripts/migrate.php        # CLI and migration orchestration.
public/                    # Web-server document root; contains only thin page entry points and assets.
storage/                   # Ignored runtime uploads and generated export files.
agent-output/architecture/ # Architecture notes and diagram.
```

## Local setup

1. Install PHP 8 with OCI8, a compatible Oracle client, and Composer. Confirm the PHP environment you will use has OCI8 enabled: `php -m | grep -i oci8`. For Apache or PHP-FPM, check that OCI8 is enabled in the web server's PHP environment as well. From the project root, run `composer install` to install the locked Smarty dependency. The web server user must be able to write to `storage/smarty/`; it is created on first use and is ignored by Git.
2. Obtain a disposable, empty Oracle development schema. The schema user needs permission to create tables, sequences and indexes, and to read and modify its own migration tables. No `DBMS_LOCK` grant is required.
3. From the project root, create your private configuration file:

   ```bash
   cp .env.example .env
   ```

   Edit `.env` and fill in `INTELLIFLOW_DB_USERNAME`, `INTELLIFLOW_DB_PASSWORD`, and `INTELLIFLOW_DB_DSN`. The DSN uses Oracle's `//host:port/service-name` format; for example, `//db.example.test:1521/FREEPDB1`. Ask your database administrator for the host, port, service name, and development schema credentials. The default character set is `AL32UTF8`. Leave `APP_BASE_PATH` blank for automatic URL detection, or set it to a mount such as `/mini-erp/public` (`/` forces site-root URLs).

   `.env` is ignored by Git and belongs in the project root, outside the `public/` document root. Restrict its file permissions and never commit or share credentials. Existing `app/config/database.php` and `app/config/ai.php` files are no longer read; move any needed settings into `.env` or the process environment.

   Settings are `KEY=value`, one per line. Blank lines and lines starting with `#` are ignored. Values are literal: `#`, `=`, `$`, and backslashes have no special meaning, and interpolation and escape sequences are not supported. Optional matching single or double quotes preserve leading or trailing spaces. Do not put comments after a value. A process environment variable takes precedence over the corresponding `.env` value, even when it is empty. The AI settings are placeholders for future implementation and are not required for the current pages.

4. Check the connection from the project root:

   ```bash
   php -r 'require "app/bootstrap.php"; try { intelliFlowDatabase()->select("SELECT 1 FROM DUAL"); echo "Oracle connection OK\n"; } catch (Throwable $e) { fwrite(STDERR, "Oracle connection failed; check configuration, OCI8, and database access.\n"); exit(1); }'
   ```

5. Review and apply migrations:

   ```bash
   ./migration.sh --plan
   ./migration.sh
   ```

   The offline plan lists files without connecting to Oracle or checking what is applied. The second command connects using `.env`, displays the database and schema, and asks whether to include sample data. Press Enter for **yes**, or enter `n` to leave the schema empty of sample records. This is development data; choose no on any schema where it is not appropriate.

   For non-interactive runs, explicitly choose one of `./migration.sh --with-seed` or `./migration.sh --without-seed`. You can later run `--with-seed` to add sample data once. If your default `php` is not PHP 8 with OCI8, select the correct binary, for example `PHP_BIN=/path/to/php ./migration.sh --without-seed`.

6. Start PHP's local development server from the project root:

   ```bash
   php -S localhost:8080 -t public
   ```

7. Open `http://localhost:8080` and sign in with **admin / admin**. The initial admin is created by a required schema migration even when sample data is excluded; migration reruns do not reset the password. Login and user management require the Oracle schema and OCI8. For a remote host, use SSH port forwarding or a properly configured web server with `public/` as its document root.

The supplied DDL targets Oracle 19c-compatible syntax. It is a local learning-schema baseline, not a production migration tool.

## Remote setup with Apache

LAMP provides Apache and PHP, but this project uses **Oracle**, not MySQL. The server also needs Composer, Oracle client libraries and the PHP OCI8 extension, plus access to an Oracle development schema. PHP's CLI and Apache/PHP-FPM may use different installations and configuration files; both must have a compatible OCI8 setup. If PHP is on a different host from Oracle, install compatible Oracle Instant Client libraries on the PHP host. For OCI8 requirements and version-specific installation, see the [PHP OCI8 documentation](https://www.php.net/manual/en/oci8.requirements.php) and [installation instructions](https://www.php.net/manual/en/oci8.installation.php).

The example below uses `/srv/intelliflow` and the URL `/intelliflow/`; replace them with your server's paths. The Apache snippets must be added to the intended existing site or virtual host by someone who manages that Apache configuration.

1. **Transfer the current project files** to `/srv/intelliflow`. If the files have not been committed and pushed, a clone will not contain them. One option from a local checkout, after the remote directory is writable by your SSH user, is:

   ```bash
   rsync -av --include='/.env.example' --exclude='/.env' --exclude='/.env.*' \
     --exclude='/.git/' --exclude='/vendor/' --exclude='/storage/smarty/' \
     --exclude='/storage/uploads/*' --exclude='/storage/exports/*' \
     ./ your-user@your-server:/srv/intelliflow/
   ```

   This includes uncommitted project files but excludes local credentials, dependencies, generated templates, uploads and exports. Alternatively, clone a revision that already contains the required changes.

2. **Check dependencies and install Smarty** on the server:

   ```bash
   cd /srv/intelliflow
   php -v
   php -m | grep -i oci8
   composer install --no-dev
   ```

   Use PHP 8 with OCI8 for the CLI, and enable compatible OCI8 in the PHP configuration used by Apache or PHP-FPM as well. `composer install` uses the committed lock file. If a different CLI PHP binary is needed, select that PHP consistently for Composer, connection checks and `PHP_BIN` when running migrations.

3. **Configure the Oracle connection** without overwriting an existing `.env`:

   ```bash
   test -e .env || cp .env.example .env
   nano .env
   ```

   Set the Oracle username, password and DSN, for example `INTELLIFLOW_DB_DSN=//db-host:1521/service-name`. Set `APP_BASE_PATH=/intelliflow` for the Apache alias below, or leave it blank to detect the path. The schema must be a disposable development schema with table, sequence and index creation privileges. The migration runner does not require `DBMS_LOCK`. Ensure network access to its listener and service.

4. **Make the configuration readable and Smarty's compile directory writable by the PHP web-server process.** For example, if the PHP process uses the `www-data` group:

   ```bash
   mkdir -p storage/smarty/compile
   sudo chgrp www-data .env
   chmod 640 .env
   sudo chgrp -R www-data storage/smarty
   chmod -R ug+rwX storage/smarty
   ```

   Replace `www-data` with the actual PHP process group. The PHP process also needs read/traverse access to the project and write access to its configured PHP session directory. Do not place `.env`, `app/`, `vendor/`, or `storage/` inside the web document root.

5. **Check Oracle and apply migrations** as described in Local setup above:

   ```bash
   php -r 'require "app/bootstrap.php"; try { intelliFlowDatabase()->select("SELECT 1 FROM DUAL"); echo "Oracle connection OK\n"; } catch (Throwable $e) { fwrite(STDERR, "Oracle connection failed; check configuration, OCI8, and database access.\n"); exit(1); }'
   ./migration.sh --plan
   ./migration.sh
   ```

   The interactive sample-data choice defaults to yes. Use `--with-seed` or `--without-seed` for a non-interactive run. The initial `admin` user is created by a required schema migration regardless of the sample-data choice.

6. **Add an Apache alias** inside the appropriate site configuration, leaving the existing site's document root alone:

   ```apache
   Alias /intelliflow/ "/srv/intelliflow/public/"
   <Directory "/srv/intelliflow/public">
       Options FollowSymLinks
       Require all granted
       DirectoryIndex index.php
       AcceptPathInfo On
   </Directory>
   ```

   The existing Apache/PHP handler must execute PHP in the aliased directory and pass `PATH_INFO` to PHP for URLs such as `/api/index.php/session`. The Apache process must be able to traverse the project path. Validate with `sudo apachectl configtest`, then reload the appropriate Apache service for your system, for example `sudo systemctl reload apache2` on Debian/Ubuntu or `sudo systemctl reload httpd` on RHEL-family systems.

7. **Verify from a browser:** open `http://your-server/intelliflow/`, sign in with `admin` / `admin`, then open **Users**. The unauthenticated API URL `http://your-server/intelliflow/api/index.php/session` should return JSON with HTTP 401. A successful CLI database check does not prove that Apache's separate PHP configuration has OCI8 or can read `.env`; if login fails, inspect the Apache/PHP error log and web PHP configuration.

These are setup instructions; the Oracle schema and Apache deployment have not been verified by this repository's offline tests.

### Shared hosting without Apache configuration access

If the whole project checkout is under an existing web directory, the application entry point is its `public/` subdirectory. For example, if the checkout is reachable at `https://host.example/users/example/mini-lab/`, start with `https://host.example/users/example/mini-lab/public/index.php`. The name of the checkout directory is not fixed. If automatic URL detection does not match the deployment, set `APP_BASE_PATH=/users/example/mini-lab/public` in the root `.env`. This setting controls URLs; it does not configure Apache.

This URL does not require a project `.htaccess` file provided the host already executes PHP and forwards `PATH_INFO`. An unauthenticated request to `public/api/index.php/session` should return JSON with status 401; redirects to host authentication, a 404, or HTML require investigation of the existing server configuration. If `PATH_INFO` is not passed to PHP, the user-management API cannot dispatch its routes even if the login page loads. The host administrator may need to adjust PHP/Apache configuration.

**A checkout under a web-served directory may also expose files outside `public/`, including `.env`.** Using the `/public/` URL alone does not make those other files inaccessible. Prefer placing the full project outside the web-served tree and exposing only `public/`, for example through an existing host-supported mapping or a symlink where Apache permits it. In that arrangement, set `APP_BASE_PATH` to the public URL prefix without `/public`. Otherwise use host-provided access controls for the rest of the checkout and verify they are actually enforced before storing database credentials there.

An `.htaccess` redirect from the project root to `public/` is optional and does not by itself protect private files. Apache only honors `.htaccess` directives permitted by the server's `AllowOverride` or `AllowOverrideList` settings; the checkout owner cannot enable those settings without server configuration access. See the [Apache `.htaccess` documentation](https://httpd.apache.org/docs/2.4/en/howto/htaccess.html). If access controls cannot be verified or the host does not permit the needed configuration, ask the host administrator for a mapping that exposes only `public/`.

## Adding migrations

The runner discovers numbered folders and PHP files recursively, ignoring `README.md` files. At each directory level, use unique three-digit prefixes such as `001-master-data` and `001-create-vendors.php`; entries execute in numeric, depth-first order. Initial folders follow object dependencies. The export team currently has no database objects. For a later change, use a **new top-level folder number after all existing folders**, named for the responsible team, such as `007-approvals/001-add-review-note.php`. This prevents a new migration from sorting before one already applied.

Each PHP migration returns an array containing `type` (`schema` or `seed`) and an `up` callable accepting the database wrapper. Keep the SQL and all migration behavior in that file so its SHA-256 checksum covers the change. See an existing migration for an example. SQL statements passed to OCI8 omit SQL*Plus commands and the terminating SQL*Plus `/`; PL/SQL blocks retain their final `END;`. Avoid explicit commits in data migrations so the runner can commit the data and success record together.

`IFLOW_MIGRATIONS` records each path, checksum, type, status and timestamps. Applied files are immutable: create a new migration for an alteration, and do not rename or delete an applied file. Before running anything, the runner checks the full history and stops on changed, missing, failed, or out-of-order migrations. Schema and optional sample-data migrations have separate ordering histories; all pending schema changes run before selected sample-data changes. Re-running skips already successful migrations instead of refreshing sample records.

Oracle commits DDL implicitly, so a failed migration can leave changes behind. A `RUNNING` or `FAILED` record blocks subsequent runs; inspect the actual database state and resolve it deliberately before repairing the history. Never simply delete the history row and retry without checking. An existing application schema without migration history is also blocked rather than automatically baselined.

The runner creates `IFLOW_MIGRATION_LOCK` in the application schema and claims a single row before checking or applying migrations. Its primary key prevents concurrent runners using this version, including runners on different hosts, from claiming the lock at the same time. The row survives Oracle DDL commits and is removed by its owner when the runner finishes. A process crash or lost connection can leave the row behind: the runner stops rather than clearing it automatically. Older runners that use `DBMS_LOCK` do not coordinate with the table-based lock, so do not run an older and a newer version simultaneously.

If a lock remains, first check the row:

```sql
SELECT LOCK_NAME, OWNER_TOKEN, ACQUIRED_AT
FROM IFLOW_MIGRATION_LOCK
WHERE LOCK_NAME = 'SCHEMA';
```

Confirm that no migration runner is still active on any host using this schema. Only after confirming that, remove the exact observed lock using its `OWNER_TOKEN`, then commit. Inspect `IFLOW_MIGRATIONS` and the affected schema objects separately: an interrupted migration may still be marked `RUNNING` and must be resolved before a retry. Do not clear a lock held by a running process or automatically reset a failed migration.

## Users and permissions

The admin can create, view, edit and delete users from **Users**. An account has a username, display name, password, active status and either `admin` or `non-admin` role. Admins can manage users and have all registered object permissions. Non-admins cannot manage users and only have the CRUD permissions explicitly assigned to them. The last active administrator cannot be removed, deactivated or demoted. Passwords are stored as hashes, and an empty password during an edit keeps the existing password.

Each business object is registered by adding a stable key and display label to `intelliFlowObjects()` in [the permissions registry](app/common/auth/permissions.php). The user editor then displays its create, read, update and delete checkboxes for existing and new users. Unassigned permissions default to denied. A team adding real functionality must call `intelliFlowCan($user, 'object_key', 'read')` (or the appropriate action) in its server-side UI and API code; registering a label alone does not enforce authorization. Existing team pages are informational placeholders and do not yet implement their objects' CRUD operations.

## JSON user API

The API uses the same users and session as the UI. URLs below are relative to the public document root; include `APP_BASE_PATH` if the app is mounted in a subdirectory.

| Method and path | Purpose |
| --- | --- |
| `POST /api/index.php/session` | Sign in with JSON `username` and `password`; returns a session cookie and `csrf_token`. |
| `GET /api/index.php/session` | Get the current user and CSRF token. |
| `DELETE /api/index.php/session` | Sign out. |
| `GET /api/index.php/objects` | List registered permission objects and CRUD actions (admin only). |
| `GET` or `POST /api/index.php/users` | List or create users (admin only). |
| `GET /api/index.php/users/{id}` | View a user (admin only). |
| `POST /api/index.php/users/{id}/update` | Update a user (admin only). |
| `POST /api/index.php/users/{id}/delete` | Delete a user (admin only). |

Keep the session cookie on later requests. For `POST`, `PUT`, and `DELETE` after sign-in, send the returned token in `X-CSRF-Token`. For example, sign in with `curl -c cookies.txt -H 'Content-Type: application/json' -d '{"username":"admin","password":"admin"}' http://localhost:8080/api/index.php/session`, then pass `-b cookies.txt` on later calls. Treat the cookie file as private.

Create and update requests use JSON like the example below. `active` is a boolean; `permissions` maps registered object keys to CRUD booleans. An update requires `username`, `display_name`, `role`, and `active`; omit `password` to keep it and omit `permissions` to keep a non-admin's existing permissions. If `permissions` is supplied, it replaces the complete permission set.

```json
{
  "username": "graduate1",
  "display_name": "Graduate One",
  "password": "admin",
  "role": "non-admin",
  "active": true,
  "permissions": {
    "vendors": { "create": true, "read": true, "update": false, "delete": false }
  }
}
```

JSON files cannot contain comment headers. The purpose, author and copyright metadata for `composer.json` and the generated `composer.lock` are stored in their valid JSON metadata fields. Installed third-party files retain their own license and attribution.

## Swagger UI

Sign in to IntelliFlow Hub, then open **`/swagger.html`** directly for development and testing. The standalone page uses [Swagger UI 5.34.1 from jsDelivr](https://www.jsdelivr.com/package/npm/swagger-ui-dist?version=5.34.1). The catalog and OpenAPI documents require the current IntelliFlow Hub session and existing read permissions. Complete API opens by default for administrators. Other users see their permitted team specifications and start with the first available one.

| Selection | OpenAPI entry point | Required read permission |
| --- | --- | --- |
| Complete API | `openapi/openapi.yaml` | Users (administrator) |
| Master Data | `openapi/master_data/openapi.yaml` | Vendors or GL accounts |
| Ingestion | `openapi/ingestion/openapi.yaml` | Invoices |
| Approvals | `openapi/approvals/openapi.yaml` | Approvals |
| Export | `openapi/export/openapi.yaml` | Exports |

The browser requests the selected entry point and the fragments it references. Successful requests are reused for the life of the page. Operations marked `x-status: planned` remain draft contracts. **Try it out** uses the current session cookie and retrieves a fresh CSRF token for authenticated writes to the local API. The legacy `/openapi/index.php/…` URLs use the same permissions as `/docs/index.php/spec/…`.

To add a contract, put its path item in the owning team's folder and reference it from that team's entry point and `openapi/openapi.yaml`. Add an exact route and its read permission to the allowlist in `app/common/view/openapi.php`. Register an entry in the page catalog when adding a dropdown choice. Keep the directory-relative references intact and test the new route with an authorized user and a user without that permission.

## Team ownership rules

- Team 1 will own vendor and GL-account lifecycle code. It does not directly edit approval state.
- Team 2 will own uploads and server-side LLM calls. Browser code must never receive an LLM API key.
- Team 3 will own approval-state transitions. An invoice status update and its `APPROVAL_LOGS` row belong in the same database transaction.
- Team 4 will read approved records and build payload previews for `/v1/purchasing/bills` and `/v1/accounts-payable/vendors`. The starter does not call Sage Intacct; validate the live API contract before implementing an HTTP client.

Every application query that includes values must use named OCI bind variables through `OracleDatabase`; never concatenate user input into SQL.

## Verification included

Run PHP syntax checks after changing PHP files:

```bash
find app public database scripts tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

Run the migration runner's offline checks with `php tests/test_migrations.php` and user service checks with `php tests/test_users.php`. After installing Composer dependencies, `PHP_BIN=/path/to/php python3 tests/test_http.py` exercises the Smarty pages and API with a temporary SQLite stand-in. These tests do not verify Oracle behavior.

This starter kit has no Oracle instance or Sage Intacct tenant bundled with it. PHP linting verifies source syntax only; run the migrations in a disposable Oracle schema to verify database compatibility and seed counts.
