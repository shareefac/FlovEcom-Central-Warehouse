# Developing and testing CW

Code is edited in this repo (on the Vape and Go web server). **Nothing that executes CW code runs
here**: tests, migrations and scripts run on the CW **staging** server `46.101.55.135`
(`FlovEcom-Central-Warehouse`, PHP 8.3, 2 vCPU) against the staging managed MySQL (8.4, private
network, TLS). No live or proto site or database is ever touched.

## Quick start

```bash
scripts/remote.sh base vendor/bin/phpunit                          # everything
scripts/remote.sh base vendor/bin/phpunit --testsuite unit         # unit only
scripts/remote.sh base vendor/bin/phpunit --filter SmokeTest       # one class
scripts/remote.sh base 'vendor/bin/phpunit 2>&1 | tail -20'        # one argument = shell string
scripts/remote.sh base env CW_TEST_DB=0 vendor/bin/phpunit --testsuite unit   # no database
```

`scripts/remote.sh <slot> <command...>`:
1. rsyncs the repo (without `vendor/`, `.git/`, PHPUnit caches) to `root@46.101.55.135:/opt/cw-<slot>/`
   with `--delete` (the remote copy mirrors your tree; its `vendor/` is kept);
2. runs `composer install` there when `vendor/` is missing or `composer.json`/`composer.lock`
   changed (fingerprint in `vendor/.cw-composer-hash`); if the repo has no `composer.lock`, the one
   resolved on staging is copied back — commit it;
3. runs the command in `/opt/cw-<slot>` with `CW_SLOT=<slot>` and returns its exit status.

Runs for the same slot are serialised by a local lock (`$XDG_RUNTIME_DIR` or `/tmp`
`cw-remote-<slot>.lock`); different slots run in parallel. Use your own slot name
(`[a-z0-9_]{1,24}`) per workstream so directories and test schemas never collide. rsync runs
under `nice -n 19` because this box is the live web server; do not run heavy work locally.
Overrides: `CW_REMOTE_HOST`, `CW_REMOTE_KEY`.

## Test schemas

- `tests/bootstrap.php` drops, re-creates and migrates **`cw_test_<slot>`** (or `CW_DB_NAME`, which
  must start with `cw_test_`) once per PHPUnit run, as the admin login from `/etc/cw/db.env`.
  Only `cw_test_*` schemas are ever dropped. `CW_TEST_DB=0` skips the database.
- Integration tests extend `CW\Tests\Support\IntegrationTestCase`: `self::$db` is an admin
  connection to the test schema and every test starts with empty tables (seeded warehouses
  `MAIN`/`VERIFY`/`UNSTAMPED` and `schema_migrations` are kept). Helpers: `makeChannel()`,
  `makeSku()`, `warehouseId()`, `mysqlError(fn)` (returns the MySQL error code raised).
- `TestDb::connect()` opens an extra connection (concurrency tests); `DbTest` shows a real
  two-session deadlock driven with an async `mysqli` session.
- Suites: `unit` = `tests/Unit`, `integration` = `tests/Integration` (phpunit.xml).
- **Connection budget:** the staging cluster allows `max_connections = 76` in total, shared by
  all slots. A hammer test must use a bounded pool, not one connection per simulated request:
  `tests/concurrency/hammer.php` holds at most 30 (`docs/ops.md`), `WorkerPool` at most 12.

## Staging database

| Thing | Where |
|---|---|
| Admin login (doadmin) | `/etc/cw/db.env` on staging, DigitalOcean `key = value` (username, password, host, port, database, sslmode) |
| App login (`cw_app`) | `/etc/cw/app.env` on staging, 0640 root:www-data (php-fpm reads it), `db_user` / `db_password` / `db_name` / `db_host` / `db_port` |
| App schema | `cw_staging` |
| Test schemas | `cw_test_<slot>` (+ `cw_test_<slot>_mig` briefly, MigratorTest) |

Both files are **parsed** by `CW\Config` (never `source` them: sourcing executes each line).
Never print passwords or keys; say "present".

```bash
scripts/remote.sh base php bin/setup_staging.php          # idempotent: schema, cw_app, migrations, grants, checks
scripts/remote.sh base php bin/migrate.php --db=cw_staging          # apply pending migrations (+ refresh cw_app grants)
scripts/remote.sh base php bin/migrate.php --db=cw_staging --status
```

Server facts that matter: MySQL 8.4.8; the server default `sql_mode` is `ANSI` (ANSI_QUOTES,
PIPES_AS_CONCAT) — `CW\Db` pins its own session mode, so always use backticks for identifiers
and single quotes for strings; `sql_require_primary_key = 1` (every table needs a PK);
`innodb_autoinc_lock_mode = 2`; `lower_case_table_names = 0`; system time zone UTC.

## Configuration (`CW\Config`)

| Source | Keys |
|---|---|
| `/etc/cw/db.env` | username, password, host, port, database (ignored for CW), sslmode, optional ssl_ca; `KEY=value` and `DB_*` spellings are accepted too |
| `/etc/cw/app.env` | db_user, db_password, db_name, any other app key (`$config->get('key')`) |
| Environment | `CW_DB_ENV`, `CW_APP_ENV` (paths); `CW_DB_HOST`, `CW_DB_PORT`, `CW_DB_NAME`, `CW_DB_SSLMODE`, `CW_DB_SSL_CA` (both logins); `CW_DB_USER`/`CW_DB_PASSWORD` (app); `CW_DB_ADMIN_USER`/`CW_DB_ADMIN_PASSWORD` (admin); `CW_<KEY>` overrides app key; `CW_SLOT` |

`$config->dbAdmin()` = doadmin (migrations, setup, tests); `$config->dbApp()` = cw_app (the service).
`CW\Db::connect($settings)` gives TLS-only, UTC, READ COMMITTED, strict, native-typed connections.

## Writing a migration

1. Add `migrations/NNNN_short_name.sql` (next number; plain statements separated by `;`, `--`/`#`/block
   comments fine, no `DELIMITER`). Never edit an applied file — the migrator refuses a changed
   checksum; add a new file instead.
2. Run the suite (`bootstrap.php` re-creates the test schema from all files).
3. Apply to staging: `scripts/remote.sh <slot> php bin/migrate.php --db=cw_staging`. This also grants
   `cw_app` its rights on new tables. A new append-only table must be added to
   `CW\Schema\Grants::APPEND_ONLY` in the same change.
4. A migration that rewrites or backfills existing rows gets a test on a scratch schema:
   `[$db, $dir] = MigrationFixture::upTo('m6', '0005_listing_barcodes_index.sql')`, insert the rows as they were,
   `MigrationFixture::migrateRest($db, $dir, '0006_value_core.sql')`, assert, `MigrationFixture::drop('m6', $dir)` in tearDown
   (`tests/Integration/Migration0006Test.php`).
   **Say how a table is altered, and do not trust `ALGORITHM = INSTANT` on staging's database server** (MySQL 8.4.8, a managed
   build; measured 12 Oct 2026, `tests/Integration/Migration0027Test.php`): it accepts the word for ADD COLUMN and rebuilds the
   table all the same. On `listing_profile`, which has the multi-valued barcode index of 0005, no column can be added in place at
   all (MySQL refuses `INPLACE`), and "INSTANT" there is silently a table copy. So: an index is added `ALGORITHM = INPLACE,
   LOCK = NONE` (not a rebuild: 0020, 0021, 0024, 0026, 0027, 0029); a column on `listing_profile` is `ALGORITHM = COPY, LOCK = SHARED`,
   every column and index of the change in ONE statement (one copy: about 9 seconds for its 111 MB, reads go on, a listing push
   waits), written first in the file, and the test holds the file to it (0027, and 0028 for the website state:
   `Migration0028Test` also runs the statements of the code of before the migration on the new schema).
5. A migration that adds a configuration row (a setting, a reason, a document type, a warehouse) also inserts its version 1 into
   `config_change` (`action = 'baseline'`, `actor = 'system:migrate'`, the row's tracked fields as `ConfigHistory::TRACKED` lists
   them; see 0019): the nightly K1–K4 then hold (K4 reports a live row with no history at all), and `TestDb::clean` keeps the row (a
   reason without a baseline is removed as a test's leftover). A migration that UPDATEs a configuration row that has a history writes
   its next version N+1 in the same file (`action = 'change'`, `actor = 'system:migrate'`, a `reason` of 3 or more characters, the
   tracked row before it as `before_state` and after it as `state`; 0019's last statements do it for the reasons of the order screens),
   so K2 holds; `TestDb::clean` keeps every `system:migrate` version.

## The HTTP API on staging (slot `api`)

`GET|POST|PUT http://127.0.0.1:8080/v1/...` **on the staging box only**. Apache listens on
127.0.0.1:8080 and on nothing else for this site. Requests go to the php-fpm pool `cw-api`
(www-data), which serves `/opt/cw-api/public` as `cw_app` against **`cw_test_api`**, the api
slot's test schema (plan §3, §11; decisions A1–A12).

```bash
scripts/remote.sh api bash deploy/staging/install_api.sh     # (re)install pool + vhost; idempotent, self-checks
scripts/remote.sh api vendor/bin/phpunit --filter 'Integration\\Api'   # HTTP tests only
scripts/remote.sh api vendor/bin/phpunit                       # everything (API tests included)
# on the staging box, against the api slot's schema:
KEY=$(php bin/create_channel.php --code=demo --name=Demo --ips=127.0.0.1 --mode=live --db=cw_test_api)
curl -s -H "Authorization: Bearer $KEY" http://127.0.0.1:8080/v1/health
curl -s -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -H 'Idempotency-Key: demo-1' \
     -d '{"order_ref":"1","lines":[{"variant_id":"V1","qty":1,"unit_ids":["u1"]}]}' http://127.0.0.1:8080/v1/reservations
```

- `deploy/staging/install_api.sh` does the following:
  - sets `/etc/cw` to 0750 root:www-data, `app.env` to 0640 root:www-data and `db.env` to 0600 root;
  - adds `db_host`/`db_port` to `app.env`;
  - converges `cw_app`'s grants on `cw_test_api`;
  - installs `deploy/staging/php-fpm-cw-api.conf` and `apache-cw-api.conf`;
  - enables `proxy`, `proxy_fcgi`, `rewrite` and `setenvif`;
  - checks that :8080 is bound to 127.0.0.1 only and that a call without a key gets 401.
- Logs: `/var/log/cw-api/php-error.log` (request ids and failure details) and
  `/var/log/apache2/cw-api.{access,error}.log`.
- `tests/Integration/Api*Test.php` (base `tests/Support/ApiTestCase`) call the real vhost with
  curl. Event times sent over HTTP must be plausible against the server's real clock (R5), so
  these tests build them with `ApiTestCase::ago()`; in-process stock tests pin CW's clock to
  `StockTestCase::NOW` instead. They write fixtures with the admin connection and assert the invariants after every
  test. They are **skipped in every other slot**, because the vhost serves `cw_test_api` only
  (`CW_API_URL` and `CW_API_SCHEMA` override this).
- Channel keys: `bin/create_channel.php` / `bin/rotate_key.php` print a new key once on stdout
  (sha256 stored, never the key). `bin/channel_set.php` changes a channel's mode and/or allowlist
  (dry run unless `--apply`, audited; A14).
- `tests/Integration/ApiKernel/` (base `tests/Support/ApiKernelTestCase`) drive the same kernel
  in-process against the slot's own schema, so the API's rules are also tested in **every** slot
  (A13–A17).

## The staff UI on staging (slot `ui`)

`http://127.0.0.1:8080/ui/...` **on the staging box only**, with `Host: cw-ui.staging.invalid`. It is a
second, name-based vhost on the loopback listener the API vhost opened (every other `Host` still gets the
api slot). Requests go to the php-fpm pool `cw-ui` (www-data, `cw_app`), which serves `/opt/cw-ui/public`
against **`cw_test_ui`**, the ui slot's test schema (`CW_DB_NAME` in the pool). The same front controller
(`public/index.php`) answers `/v1/*` (API kernel) and `/ui/*` (UI kernel).

```bash
scripts/remote.sh ui bash deploy/staging/install_ui.sh                              # (re)install pool + vhost; idempotent, self-checks
scripts/remote.sh ui vendor/bin/phpunit --filter 'UiAuthTest|UiSecurityTest|UiReviewFlowTest'   # the HTTP tests
scripts/remote.sh ui vendor/bin/phpunit                                               # everything (API tests skip here)
scripts/remote.sh ui 'curl -s -i -H "Host: cw-ui.staging.invalid" http://127.0.0.1:8080/ui/login | head -20'
```

- `install_ui.sh` needs the api slot's vhost first (`install_api.sh`): it adds a name to that listener and
  never a second `Listen`. It fixes the `/etc/cw` modes, checks `ui_secret_key` in `app.env`, converges
  `cw_app`'s grants on `cw_test_ui`, installs the pool, the vhost and the hourly log rotation, then checks
  `/ui/assets/app.css` (200), `/ui/login` (200) and `/ui/` without a session (303).
- `tests/Integration/Ui*Test.php` (base `tests/Support/UiTestCase`, client `UiClient`, parser `UiResponse`)
  log in over real HTTP: TOTP codes come from `Totp::code`, staff rows are written with the admin connection,
  the web process runs as `cw_app`. They are **skipped in every other slot** (the vhost serves `cw_test_ui`
  only). A run takes about a minute; `tests/bootstrap.php` re-creates the schema every time.
- Logs: `/var/log/cw-ui/php-error.log` (one line per failure, with the request id shown on the error page) and
  `/var/log/apache2/cw-ui.{access,error}.log`.
- The HTTPS vhost for `warehouse-staging.floverfy.com` is **written but not installed or enabled**
  (`deploy/staging/apache-cw-https.conf`, `apache-cw-acme.conf`, `enable_https.sh`); see `docs/ops.md`.
- In-process screen tests run in **every** slot: `tests/Integration/UiKernel/`, `tests/Integration/Auth/`,
  `tests/Integration/Staff/` extend `tests/Support/KernelUiTestCase`, whose `KernelBrowser` drives the real `CW\Ui\Kernel`
  (routing, sessions, CSRF, roles, controllers, templates) as `cw_app` against the slot's schema, with the same cookie rules
  as `UiClient`. Use them for what the screens show and for auth logic; keep `Ui*Test` for what only Apache + php-fpm prove
  (headers on the wire, the vhost, assets). `LoginLimiterRaceTest` starts parallel sign-ins with `tests/Support/login_race_worker.php`
  (one `cw_app` connection each, at most 10).
- `tests/Unit/UiTemplatesTest` fails the build when a template prints anything that did not go through one of the
  helpers of `View::render` (`$e $n $dec $dt $u $pct $partial` and the plain-words helpers `$word $say $money $day $when $jobs
  $chip $stateChip $intro $explain $cards $empty`; main's `$uk` went with the delivery screens' plain-words pass, U85: `$when` is the
  one UK time), or uses an inline script, style or event handler, or a POST form lacks the
  CSRF field, or (on the pages it lists) a word is typed in the template instead of taken from `Ui\Words`, a list table is
  neither a `table.stack` with `data-label` cells nor inside a `.scroll`, or a date is printed as UTC. Add a helper in
  `View::render` and to that test together; a template variable may not be named like a helper (`View` refuses it).

## Writing for the staff screens (plain words; `docs/decisions.md` U25-U79)

The readers are warehouse and office staff and the owner, whose second language is English, often on a phone. Every word on
a screen comes from **`src/Ui/Words.php`** (constants keyed by the internal code, plus pure helpers such as `say()`,
`saleUses()`, `whoCan()`, `noteRequired()`); templates print them with `$word` / `$say`, controllers use the constants.
`tests/Unit/WordsTest.php` fails on a code of the system without a word and on a word that breaks rules 2, 10 and 12 below.
The rules (plan `/root/cw_work/ui_clarity/plan.md` §7):

1. Short sentences: about 15 words or fewer, one idea each.
2. Glossary words only. Never show a code: no table, column, enum or role code, file path, server command, decision number
   or phase code. Machine detail goes in a folded "Technical details".
3. A code staff must see (CW-000123, PO-000123, a VAT letter) is explained the first time it appears on the page.
4. Every page starts with one sentence saying what it is for and what to do (`Words::PAGE_INTRO`, `$intro`); a page where the
   person can only look says so ("You can look; … change this.").
5. Buttons are verbs that name the result ("Confirm order", "Save and open the next one"); never "Submit" or "OK". A button
   that cannot be undone, or that has a big effect, says the effect ("Yes, it is not a match: stop the bulk link").
6. After every click, say what happened and what comes next, naming the thing. A notice shown on the next item says so.
7. Errors say what went wrong, whether anything was saved, and what to do; a full sentence next to the field, with what the
   person typed kept.
8. Empty states say why the page is empty and what to do ("your filter hides everything" with Clear, versus "nothing is
   waiting" with the next list).
9. Numbers carry a unit or a meaning; money is £ with 2 decimals and thousands separators; never ∞, a bare "-" or "0.0%".
10. Dates in UK time ("7 Oct 2026, 10:26", `$when` / `$day`), never "UTC"; people by name, "set up by CW" for system rows.
11. Jobs, not role codes ("Reviewers can."); never "Your role (buyer) cannot …".
12. Name who to ask (`Words::ASK`, "Fazil"); never tell staff to run a command or read a docs file.
13. One name for one thing across the menu, title, crumbs, buttons, notices and errors. "Count" means a shelf count only
    (owner's correction b, 7 Oct 2026).
14. Phone first: no sideways scroll at 375 px; a list table is a `table.stack` with `data-label` (one card per row at 640 px of
    page or less) inside a `.table-wrap` (it scrolls in its own box on a wider screen), any other table sits in a `.scroll`;
    inputs 16 px or more; tap targets 44 px or more; the main answer reachable without scrolling past all the evidence.
15. Badges count only what this person can act on.
16. Fold rare or technical detail into "Technical details".
17. Keep the CSP: one stylesheet and `app.js` only, no inline script or style, no `data:` URIs, no SVG, no external asset. Help
    is a `<details class="help">` (`$explain`), a confirmation is a second step (`<details>`), a tick-box or a second button.
    Words `app.js` shows come from the page (`data-` attributes filled from `Words`).
18. Never rewrite a service (`CwException`) message for the screen: the JSON API returns them. Translate by error code (and
    its `detail`) in the UI layer: `Words::ERROR`, a controller's `plain()`; a code without words shows the service's message
    as a sentence followed by "Nothing was saved.". `Document::label()` stays (file names, service messages).
19. Tests assert words through the `Words` constants, not copied strings, so a wording change edits one place.
20. No hard-coding (the owner's rule of 8 Oct 2026, `docs/decisions.md` Y1-Y38): a number, limit, list or rule the owner may
    want to change is a setting (`Settings::RULES` gives its allowed values), a reason, a document rule or an approval switch
    (`Admin\ApprovalRules`), read where it is used, never a constant; it is changed on its page with a reason (the
    `config_history` partial shows its versions) and a form carries the version it was drawn with (`seen`). The words never
    repeat the number ("a spot check of the size on the Approval rules page", not "20").

Words that are provisional until the owner confirms them (band names, "website product" / "warehouse product", "match",
"Matching lead", "second OK", the staging strip, "Coming later" without dates, the behaviour items) are listed in
`docs/decisions.md` U70. Change them in `Words` only.

## Staff accounts, signing in, the public HTTPS vhost

- **Create a person** (on the staging box, in `/opt/cw-staging`, as root; `--db=cw_test_ui --admin` for the test copy):
  `php bin/create_staff.php --email=<address> --roles=<role>[,<role>...] --name="Name"` (I15; `--role=<one>` is an alias,
  never both). Roles: viewer, mapper, mapping_lead, warehouse, manager, admin, buyer, purchasing_manager, goods_in,
  purchasing_desk, stock_controller, reviewer, accountant, auditor, people_manager (`CW\Auth\Permissions`); admin only with viewer,
  accountant, auditor (I12); people_manager (manages people and nothing else, 0069) with any role but admin (PM1-PM7).
  It prints `password=` (one-time) and `otpauth=` (the TOTP seed as a URI) ONCE on stdout; hand them over on different
  channels. Stored: argon2id hash, `password_must_change = 1`, the seed sealed with `ui_secret_key` (app.env).
- **Give one job to an existing person** (the People manager on production, PM6):
  `php bin/grant_role.php --email=<address> --role=<role> [--revoke] [--apply]` (a dry run unless `--apply`; audited `staff.roles` as
  `system:grant_role`; prints no secret; never takes the power to manage people from the last active person who has it, PM5).
- **Recover a person**: `php bin/reset_staff.php --email=<address> [--new-password] [--new-totp] [--deactivate | --activate] [--roles=<list>]`
  (never re-create or delete an account; decisions name it). New secrets are printed once; every reset ends the person's sessions.
  `--roles=a,b` replaces the person's roles (stderr `roles: x -> a,b`, audited `staff.roles`; the break-glass when no admin can
  sign in); on its own it keeps their sessions, the new roles apply on their next request. Day to day an admin or a People manager
  changes roles and switches accounts off on `/ui/people` (I13, PM4).
- **On the screens (Y20-Y22, Y40-Y44)**: an admin adds a person (a sign-up sheet: QR code + one-time set-up code), makes a new sign-up
  sheet, a new sign-in code or lets someone choose a new password on Staff → Staff and access. A sheet's secret works once (at /ui/enrol
  with the set-up code, or at /ui/login with the person's own password for a new sign-in code) and leads to `/ui/new-code`, the person's
  own page with a fresh secret confirmed before any session (`Staff\Enrolment`, cookie `cw_setup`); `staff_user.totp_state` says whose
  the secret is. The two resets refuse each other while the other is open (`ck_staff_user_one_factor`), so an admin never holds both
  factors of anybody. The server's tools above stay the break-glass (their secrets are the person's own: `own`).
- **Sign in**: `/ui/login` takes e-mail, password and the current 6-digit code together; the first sign-in forces
  `/ui/password`. Test copy (slot `ui`, schema `cw_test_ui`): `http://127.0.0.1:8080/ui/login` with
  `Host: cw-ui.staging.invalid`, on the staging box only (e.g. through an SSH tunnel: `ssh -L 8080:127.0.0.1:8080 ...` and a
  browser extension or `curl -H 'Host: cw-ui.staging.invalid'`). Real staging data (`cw_staging`) is served only by the public vhost.
- **Enable the public HTTPS vhost once the DNS record exists** (`docs/ops.md`, "Switching on the public HTTPS vhost"):
  1. DNS: `warehouse-staging.floverfy.com A 46.101.55.135`, DNS only (not proxied).
  2. `scripts/remote.sh <slot> bash deploy/staging/install_cron.sh` (code into `/opt/cw-staging`) and `install_ui.sh` once.
  3. Shred `/etc/cw/initial_staff.txt` after handing the credentials over, and deactivate the placeholder mapping_lead
     (`bin/reset_staff.php --deactivate`); create real staff (at least two who can approve).
  4. `scripts/remote.sh <slot> bash deploy/staging/enable_https.sh --check`, then `... enable_https.sh --email <address>`.
     It refuses, changing nothing, until the name resolves only to this box, the code and `cw-ui` are there, `app.env` names
     `cw_staging`, the credentials file is gone and no `.invalid` account is active.
  5. Open TCP 80/443 in the cloud firewall if one is attached; staff then sign in at `https://warehouse-staging.floverfy.com/ui/login`.

## Profiling the staff screens (`tests/perf/profile_pages.php`)

A dev-only tool, run on a COPY of `cw_staging` (it refuses any schema but `cw_test_*`, and writes to the copy: the app login's
grants, one session per profile, the profile accounts it lacks, the purchasing fixtures and what the actions do). It drives
`CW\Ui\Kernel` in-process with a session written straight into the copy (no web sign-in), times every GET page each profile may
open (realistic ids: the first row of each list) and the common actions (POST, then the page its 303 leads to; inside a rolled-back
transaction, except the creating forms, which own theirs), with every SQL statement's time and rows (a PDO statement class).

```bash
# on the staging box: the copy (mysqldump | mysql, ~2 min; wait until no phpunit runs: the cluster is small), then 0019+ on it
mysqldump --defaults-extra-file=<a 0600 file written from db.env> --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF \
    --hex-blob cw_staging | mysql --defaults-extra-file=<same> cw_test_perf          # after CREATE DATABASE cw_test_perf
scripts/remote.sh perf php bin/migrate.php --db=cw_test_perf
scripts/remote.sh perf php -d opcache.enable_cli=1 tests/perf/profile_pages.php --db=cw_test_perf --repeat=5 --fixed --explain=25
#   --pages / --actions (default both), --profiles=owner,admin,buyer,lead,goods_in, --only=REGEX, --json=FILE, --queries (every statement)
# drop the copy afterwards (DROP DATABASE cw_test_perf), and never name a slot "perf" for a PHPUnit run while the copy exists
# (tests/bootstrap.php would drop and re-create cw_test_perf)
```

Each request runs once to warm up, then `--repeat` times: the table gives the median and the worst, the queries, their time and the
page size; then, per row, the 3 slowest statements and any statement repeated 3 or more times (an N+1), and with `--explain=N` the
EXPLAIN ANALYZE of the N slowest SELECTs. `--fixed` times what every request pays before the page: the TCP connect, the TLS + login
handshake, `Db::connect`, one round trip. Numbers move with the cluster's load (its buffer pool is 32 MB: a page's first read after
another big page comes from disk), so compare runs made back to back, with no PHPUnit suite running.

<!-- ==== Pack E ==== -->
## Who can do what, and the reports (pack E; `docs/decisions.md` PE1-PE14)

- **The permission map lives in `role_permission`** (0034), one row per permission. `Permissions::MAP` is what 0034 seeded and the
  default of a permission with no row; `Permissions::map()` / `can()` read the map in force, which `Auth\RoleMap::load()` puts there
  on every /ui request and inside `StaffRoles::active()`. To **add a permission**: add it to `MAP` (and `Words::PERMISSION`) as before;
  it works at once with those holders, and `RoleMapTest` checks it obeys the rules (a key that only lets people look ends in `.view`;
  admin and viewer/accountant/auditor never hold one that changes anything). To **change who holds an existing permission**: on the
  screen (Settings › Users › Roles and permissions), or a migration that updates the row and writes its next `config_change` version
  (rule 5 above); editing `MAP` alone no longer changes a permission that has a row. `Permissions::LOCKED` are never changed on the
  screen; `Permissions::REQUIRED` always stay with their guarded job. Only `Admin\RolePermissions` writes the table.
- A test that changes the map puts the rows back itself (`role_permission` is a seed table `TestDb::clean` keeps) and calls
  `Permissions::useStored(null)` in its tear-down (the map in force is a static of the process).
- **The reports** read `stock_balance` as it is (like Stock › Overview) and the report job's own tables (`report_item`,
  `report_sales_day`, `report_refresh`), never the ledger. The job: `php bin/refresh_reports.php [--force] [--rebuild] [--status]`
  (every 15 minutes on staging; `--rebuild` empties its tables and the next runs read everything again, bounded by the settings
  `reports.refresh_max_rows` and `reports.refresh_max_days`).
- **EXPLAIN on a filled schema:** `CW_RUN_SLOT=<slot> scripts/remote.sh <slot> php tests/perf/report_explain.php` re-creates the slot's
  own test schema (it refuses any other), fills it (about 20,000 items, 335,000 ledger rows, 100,000 paid orders), runs the job to the
  end, then prints every report page's statements with their EXPLAIN ANALYZE. Run it only when no PHPUnit runs on the staging box.
<!-- ==== end Pack E ==== -->

## Where things are

| Path | What |
|---|---|
| `src/Config.php`, `src/DbSettings.php` | settings, env-file parser |
| `src/Db.php` | PDO factory, fetch helpers, `transaction()` with deadlock retry |
| `src/Schema/` | `Migrator`, `SqlSplitter`, `Grants` |
| `migrations/0001_core.sql` | every Part 1 table of plan §2.2 (matching tables come from the matching workstream) |
| `migrations/0002_stock_core.sql` | idempotency scope (channel or source), ledger/feed indexes, `feed_clock` (D29, D38, D39) |
| `migrations/0003_review_fixes.sql` | `channel_opening` (T0 watermarks + opening marker, off the channel row), `channel.movement_types` (R1, R12, R17) |
| `src/Stock.php` | the only writer of `stock_balance` / `stock_ledger` / `stock_change`: `lock()` → `apply()` → `flush()`; policy + warehouse assignment |
| `src/Reservations.php` | reserve / commit / release / cancel / uncancel (D46) / ship / unship / return / opening orders / `expireDue()` |
| `src/Movements.php` | goods_in, supplier_return, erp_sale, adjustment, count, write_off, transfer_out/in, return (a store's return of an order CW never held, AR1) |
| `src/Availability.php` | per-listing views, `changes()` feed, `snapshot()` paging |
| `src/Idempotency.php`, `Caller.php`, `OpResult.php`, `CwException.php` | one effect per key (D27–D29) |
| `src/Invariants.php` | the nightly bucket check (D44; 10–11: the units' moves through VERIFY, D46), asserted after every stock test |
| `tests/Integration/Stock/` | stock-core tests (§14 CW automated, minus HTTP; `UncancelTest` / `UncancelInvariantsTest`: D46); `HammerTest` uses `tests/Support/WorkerPool` (≤ 12 connections); `LockOrderTest` / `LinkAdoptionTest` force interleavings with `tests/Support/OpWorkers` + `op_worker.php` (waits on `performance_schema.data_locks`) |
| `bin/migrate.php`, `bin/setup_staging.php` | CLI |
| `public/index.php`, `src/Api/` | the /v1 HTTP API: `Kernel` (pipeline + error mapping), `Router`, `Auth` + `IpAllowlist` + `ApiKey`, `Request`/`Response` (envelope), `Context`, `Input`, `Controller/*` (one per resource) |
| `src/Heartbeat.php`, `src/Purchasing.php`, `src/ChannelAdmin.php` | `POST /v1/heartbeat`, `GET /v1/purchasing`, channel creation / key rotation / mode and allowlist |
| `migrations/0004_matching.sql` | matching runs/proposals/decisions, link history, rejects, aliases, staff roles, sessions, login attempts (M1, M2) |
| `src/Mapping/DecisionService.php` | the only writer of a listing's link: link / unlink / new_item / ignore / reject / suggest / merge_skus (with the merged item's stock, M31-M32) / split (the undo of a merge, M33), a duplicate group's decisions in one transaction (`decideGroup`, M34), two-person approve / withdraw, the seed `mintAndLink`, the listing-row insert helper (M3–M10) |
| `src/Mapping/ListingIngestService.php`, `src/Mapping/Proposals.php` | `PUT /v1/listings` + the import tool (M11); match runs and proposals (M13) |
| `src/Staff/` | `StaffAdmin` (create, reset), `Totp`, `SecretBox` (TOTP secret at rest, `ui_secret_key`), `AppEnvFile` (M2, M15, U23) |
| `src/Mapping/BarcodeSeeder.php`, `bin/seed_barcodes.php` | `sku_barcode` from the listings the items were minted from (M25) |
| `migrations/0005_listing_barcodes_index.sql` | multi-valued index on `listing_profile.barcodes` (where else a barcode is, M25) |
| `bin/import_listings.php`, `bin/mint_vpg.php`, `bin/import_proposals.php`, `bin/create_staff.php`, `bin/reset_staff.php` | first-match load and staff accounts (`docs/ops.md`, M14, M15, U23) |
| `bin/reband_proposals.php`, `bin/sample_proposals.php`, `bin/key_bulk_hold.php`, `bin/bulk_confirm_key.php`, `bin/bulk_unlink.php` | Key spot-check, the hold of screened listings, and the bulk confirm (`docs/ops.md`, M26-M28, M30) |
| `src/Matching/`, `tools/first_match/`, `tests/matching/run.php`, `tests/fixtures/matching/golden_listings.json` | the matching engine (Normalizer, TitlePattern, Flavour, Veto, Candidates, Band, JudgeCard; `Form` = the one form enum, `JudgeScratch` = one scratch directory per judge chunk, M29) and the first-match tools; the plain golden runner (`php tests/matching/run.php`, no Composer) also runs inside the suite as `tests/Unit/MatchingGoldenTest.php`; regenerate the fixture with `tools/first_match/extract_fixture.php` |
| `migrations/0012_key_bulk.sql`, `migrations/0014_key_bulk_hold.sql`, `src/Matching/StoredBand.php`, `src/Mapping/{ProposalBasis,KeyEligibility,Reband,KeySample,KeyHold,KeyBulk}.php`, `src/Ui/Controller/SamplesController.php` | proposal bases, the replay of a stored band, the re-banding, the spot-check sample and its screen, the hold of a listing from every bulk confirm (by the listing, M30), the bulk confirm and its undo (M26-M28) |
| `tests/Integration/Mapping/`, `tests/Support/MappingTestCase.php`, `tests/fixtures/mapping/` | DecisionService rules, listing intake, the tools end to end on small fixtures |
| `migrations/0015_duplicates.sql`, `src/Ui/Duplicates.php`, `src/Ui/Controller/DuplicatesController.php`, `src/Ui/views/{duplicates,duplicate_group}.php` | Vape and Go's duplicate listings (M31-M36, M39-M44): the `split` action (a split back undoes the whole merge, M40), the Duplicates screen's read side (groups, side-by-side listings, what the rules say against each page, `verdicts()`, the field comparison, the suggested keeper, decided groups, a listing's groups) and its controller; the rebase's handling of merged stock is in `src/Ops/OpeningRebase.php` (M35, M42) |
| `tools/vpg_duplicates/{export,sweep}.php`, `src/Matching/{DuplicateSweep,DuplicateSweepRun}.php`, `bin/import_vpg_duplicates.php` | the wider duplicate sweep (M37): the read-only export of a site's mapped listings, the rules (`DuplicateSweep::judge`: vetoes both ways plus the same-site rules), one run (candidates, exclusions, clique groups, keeper), the importer of its groups as `vpg_duplicate` suggestions (dry run unless `--apply`). Tests: `tests/Unit/DuplicateSweep{,Run}Test.php`, `tests/Integration/Mapping/ImportVpgDuplicatesTest.php` |
| `tests/Integration/Mapping/DuplicateMergeTest.php`, `tests/Integration/UiKernel/DuplicatesScreenTest.php` | merges and their stock (in-flight units, value seqs, feed, reorder demand), the two-person cases, a group in one transaction, keep separate, the split; the screen (list, group, merge, keep separate, a choice per listing, stale form, counted item, roles, undo). The rebase after a merge: `OpeningRebaseTest::testAMergeBetweenTheEstimateAndT0RebasesTheKeptItemOnBothListings`; hostile text on both screens: `UiSecurityTest` (slot `ui`) |
| `bin/create_channel.php`, `bin/rotate_key.php`, `bin/channel_set.php` | channel, key, mode and allowlist tools (connect as `cw_app`; A11, A14) |
| `src/Auth/` | staff sign-in for the UI: `Login` (password + TOTP), `LoginLimiter`, `Sessions` (`staff_session`, hashed ids; `limits()` = the settings `session.idle_minutes` / `session.absolute_hours` of 0047, read once per request through `Ui\Context::sessions()`, `liveSql()` = the one condition of a live session; SL1-SL8), `SecondStep` (the setting `auth.totp_off_until` of 0048: until when the sign-in asks for no 6-digit code, a UK time, fail closed; TF1-TF6), `Csrf`, `StaffIdentity` (M2, U1-U4) |
| `src/Ui/` | the staff screens: `Kernel` (route, session, role, same-origin + CSRF, hardened headers), `Router`/`Route`, `Context`, `UiRequest`, `HtmlResponse`, `Html` (escaping, chips, help, money and UK time), `View` (templates and their helpers), `Words` (every word on a screen, U25), `Sections` (THE navigation map: seven sidebar sections, their tabs and segments, each page with its route's permission; `locate()` finds a request's section, tab and page; `frame()` gives the layout the sidebar, page bar, segments, create button and phone bar; U95-U99), `FlowCounts` (Purchasing's flow strip), `StockViews` + `Controller/StockController` (Stock › Overview and Movements, U101), `HomeTasks` + `HomeCounts` (Home's "What needs doing" cards and their counts), `PoWarnings`, `ReorderWhy`, `Queries` (read side), `QueueContext`, `Compare`, `Assets`; `Controller/*Controller`; templates in `src/Ui/views/`; the three static files in `public/ui/assets/` (`app.css`, `app.js`, the icon sprite `icons.svg`: one `<view>` per icon, drawn by `app.css` as a mask, named there by its version) and the four self-hosted Poppins files in `public/ui/assets/fonts/` (SIL OFL, licence text beside them; served by `Assets` with `font/woff2`, kept a year: U103, V5.3). The look is design v5 (V5.1-V5.9): every colour, size and radius is a token at the top of `app.css`; every page template opens with `$head(...)` (`View::head`, `Html::statement`, `views/page_frame.php`) |
| `tests/Integration/Ui*Test.php`, `tests/Support/Ui{TestCase,Client,Response}.php` | the UI over HTTP (slot `ui` only); `tests/Unit/Ui{Unit,Templates}Test.php` need no server |
| `tests/Integration/{UiKernel,Auth,Staff}/`, `tests/Support/{KernelUiTestCase,KernelBrowser}.php`, `login_race_worker.php` | the UI and sign-in in-process as `cw_app` (every slot): approval screens, review evidence, password change, limiter race, staff reset |
| `deploy/staging/*-ui.conf`, `install_ui.sh` | the loopback UI vhost + pool for slot `ui` |
| `deploy/staging/apache-cw-https.conf`, `apache-cw-acme.conf`, `apache-cw-hardening.conf`, `php-fpm-cw-web.conf`, `logrotate-cw-web.conf`, `enable_https.sh` | the public HTTPS vhost (UI + API) for `warehouse-staging.floverfy.com`: NOT enabled (`docs/ops.md`) |
| `deploy/staging/` | php-fpm pool, Apache vhost, `install_api.sh` |
| `tests/Integration/Api*Test.php`, `tests/Support/ApiTestCase.php` | HTTP tests (slot `api` only) |
| `tests/Integration/ApiKernel/`, `tests/Support/ApiKernelTestCase.php` | the /v1 kernel in-process (every slot): mode header, feed head, heartbeat key, extended holds, the uncancel route |
| `tests/concurrency/hammer.php` | the §14 concurrency hammer: forked workers (≤ 30 connections), 4 scenarios, PASS/FAIL table (`docs/ops.md`) |
| `tests/Integration/Stock/IdempotencyRaceTest.php` | same-key races (H1); `tests/Integration/Ops/` — pruner, the bin/ jobs end to end |
| `src/Ops/` | `Cli` (shared job frame, H3), `Snapshot` (consistent read, H5), `ChangePruner` (H2), `ChannelHealth` (H8), `OpeningEstimate` + `OpeningRebase` (a site's opening and its rebase at T0, D40a, D40b), `TestRefPurge` (staging test leftovers, D47) |
| `bin/import_opening_estimate.php`, `bin/purge_test_refs.php` | the opening estimate and, with `--rebase`, its rebase at T0 (D40a, D40b); removing a test's reservations from a staging channel (D47; refuses unless app.env says `environment=staging`, and on a `live` channel) |
| `tests/Integration/Stock/Opening{Estimate,Rebase}Test.php`, `tests/Integration/Ops/PurgeTestRefsTest.php` | the estimate; the rebase proof (estimate → opening_orders → ships → rebase), its skips and the connector's T0 file through the CLI; the purge in-process, as `cw_app` and through the CLI |
| `bin/expire_reservations.php`, `bin/prune_changes.php`, `bin/invariants.php`, `bin/health_alert.php` | scheduled jobs (cron on staging: `docs/ops.md`) |
| `deploy/staging/install_cron.sh`, `cw-staging.cron`, `logrotate-cw.conf` | staging cron install (`/opt/cw-staging`, `/etc/cron.d/cw-staging`) |
| `scripts/remote.sh` | sync + run on staging |
| `docs/decisions.md` | choices made where the plan is silent |
| `docs/ops.md` | runbook: scheduled jobs, staging cron, the hammer |
| `migrations/0006_value_core.sql` | C0: cost (`unit_cost`, `cost_currency`, `cost_source`) and document link (`document_id`, `document_line`) on `stock_ledger`; `stock_value_clock`, `stock_value_seq` (backfilled), `stock_value_ledger` (empty, IM8's) (I1–I5) |
| `src/Stock.php` `assignValueSeq()` | the per-item value sequence: the first step of `flush()` numbers every on_hand row of the operation under the item clocks (sku_id order, before the feed clock); `lock()` refuses while rows wait for their seq (I3, I7), and once the transaction took value clocks or the feed clock through any `Stock` on the connection (I29: one balance-lock phase per transaction) |
| `src/Movements.php` `bookForDocument()`, `reverseDocument()` | a document posting's stock movements inside the posting's transaction (one `lock()`, one `flush()`), and their exact negation; `normaliseCost()` (I1, I2, I7) |
| `tests/Support/MigrationFixture.php` | a scratch schema `cw_test_<slot>_<suffix>` migrated up to a given file, to test what a later migration does to existing rows (`Migration0006Test`) |
| `migrations/0007_staff_roles.sql` | `staff_role` (several roles per person, revoked never deleted, one live grant per role), backfilled from `staff_user.role`, which is dropped (I10) |
| `src/Auth/Permissions.php` | THE permission map: the 14 roles, `MAP` (permission → roles), `can()`, `checkRoleSet()` (admin only with viewer/accountant/auditor), `COMING_LATER`; routes name a permission (I11, I12, I14, I16); the navigation built on it is `Ui\Sections` (U95) |
| `src/Staff/StaffRoles.php`, `StaffAdmin::setRoles`/`setActive` | read side of `staff_role` (live roles, history, counts) and the role/account changes of the People screen and `reset_staff --roles` (I13) |
| `src/Ui/Controller/PeopleController.php`, `views/{people,person,home}.php` | `/ui/people` (list, person page, role form, switch on/off) and the home page of roles without the linking screens (I13, I14) |
| `tests/Unit/PermissionsTest.php`, `tests/Integration/UiKernel/{Menus,PeopleScreen}Test.php`, `tests/Integration/Staff/StaffRolesTest.php`, `Migration0007Test` | the map, the owner's menu acceptance test (`tests/Unit/SectionsTest.php` on the map, `MenusTest` on the pages), the People screen, `StaffAdmin` + CLI, the 0007 backfill; `KernelUiTestCase::nav()` reads a page's sidebar (name => link and count), `sectionTabs()` / `tabLabels()` / `currentTab()` its tab bar, `segments()` its segmented filter, `currentSection()` the marked section, `tabs()` the phone bar; `uiUser()`/`staffUser()` take one role or a list |
| `migrations/0008_documents.sql` | the document base: `reason_code` (22, read-only), `document_type` (8, read-only; review and approval rules), `number_series` (one per prefix, gapless), `document` (header, status, version, `posted_hash`, `reverses_id`), `document_line`, `review_task` (reviews and blocking approvals, no FKs), `stored_file` + `document_file` (append-only) (I17–I23) |
| `src/Documents/` | `Documents` (drafts, post, reverse, approve, reject, withdraw; the lock order of I21), `Document` (a row), `DocumentHandler` (one per type) + `DocumentHandlers` (the registry: empty in I-1, I27), `NumberSeries` (I20), `DocumentInvariants` (D1–D7, called by `Invariants::check`) |
| `src/Files/` | `FileStorage` (no delete/overwrite), `LocalFileStorage` (content-addressed, write-once, staging), `FileStore` (MIME sniffing, 25 MiB, dedupe, 7-year retention, verify on read, attach), configured by app.env `file_store_dir` / env `CW_FILE_STORE_DIR` (I23) |
| `src/Output/` | `PdfWriter` on `Fpdf` (setasign/fpdf 1.8.2, core fonts, Windows-1252: I24), `CsvWriter` (BOM, CRLF, formula-injection safe: I25) |
| `src/Ui/Controller/{Documents,Reviews,Reference,Files}Controller.php`, `views/{documents,document,reviews,reasons,series}.php` | `/ui/documents` (list, page, PDF, reverse), `/ui/documents/reviews` (queue, approve, reject), `/ui/reference/{reasons,reasons.csv,series}`, `/ui/files/{id}`, `/ui/people.csv`; `FilesController::download` is the one way a download leaves the screens (attachment + CSP sandbox) |
| `bin/store_file.php`, `bin/verify_files.php`, `deploy/staging/install_file_store.sh`, `deploy/staging/seal_file_store.sh` | the file store's CLI (the only way files arrive in I-1), its staging install and the root sweep that makes stored files immutable (cron every minute, I36; neither run yet: `docs/ops.md`); `tests/Integration/Files/SealFileStoreTest.php` runs the sweep on a scratch directory under `/var/tmp` (root + chattr, else skipped) |
| `document_posting` (0008) | the write-once record of every posting (hash, poster, time, the canonical content): DocumentInvariants D7 checks every posted document against it; tests that write posted documents by SQL must add one (`FixtureDocuments::posted` does, I33) |
| `tests/Support/Documents/FixtureAdjustmentHandler.php` | a TEST-ONLY ADJ type (one signed adjustment per line): `KernelUiTestCase::kernel()` and the document tests register it; production registers none (I27) |
| `tests/Support/Documents/{FixtureDocuments,DocWorkerPool}.php`, `tests/Support/doc_worker.php` | posted document rows for tests that book with fixed document ids; parallel workers (≤ 12) for the number-series and posting races |
| `tests/Integration/Documents/`, `tests/Integration/Files/`, `tests/Integration/UiKernel/{ReviewScreens,ReferenceScreens,Downloads}Test.php`, `Migration0008Test` | the document base (lifecycle, review rules, invariants, races), the file store and its tools (temp directories via `CW_FILE_STORE_DIR`), the screens and downloads |
| `migrations/0009_suppliers.sql` | Phase I-2 suppliers task: `app_setting` (12 typed settings, read-only for cw_app), `vat_code` (6, read-only), `supplier` (no bank columns), `supplier_item` (pack, MOQ, preferred: generated `preferred_sku_id` + UNIQUE, last price), `supplier_item_price` (append-only history), `import_run` (ERPNext seed files) (I38–I47) |
| `src/Settings.php`, `bin/settings.php` | typed settings (`get`, `company` (from `company_profile` since 0013), `all`, `parse`, `RULES`, `set`); the CLI lists them (app login) and changes one with `--admin` only (audit `setting.change`; a `company.*` key is refused: I91) (I38) |
| `src/Suppliers/Suppliers.php` | the supplier record, its state machine (draft → pending_approval → active → inactive), the blocking activation / import-route approvals and the non-blocking change review (`review_task` subject `supplier`), `refusal()` (who may decide), `decidableCount()` (badge), `missing()` (completeness), `checkOverseas()` (a non-GB supplier is overseas); every route / overseas change of an active supplier is a blocking approval (I40, I42, I72) |
| `src/Suppliers/SupplierItems.php` | supplier items (pack → central units, MOQ, multiple, lead, preferred; `is_preferred = 'auto'` on create: I75), manual and import prices, the last-price rule (per pack size: I74), integer half-up unit prices (I43, I44) |
| `src/Suppliers/SupplierInvariants.php` | S1–S5, called by `Invariants::check` (I42) |
| `src/Suppliers/ErpSeedImport.php`, `bin/import_erp_suppliers.php` | the ERPNext supplier / supplier-item seed from CSV exports of the BACKUP copy: one `import_run` per file, savepoint per row, dry run, report CSV (I45; formats in `docs/ops.md`) |
| `src/Output/CsvReader.php` | reading people's CSV: gzip, BOM, Windows-1252 fallback, delimiter detection, normalised headers, row/byte caps (I45) |
| `src/Ui/FormOnce.php` | one effect per creating form: `form_key` → `Idempotency::run` under `ui:<staff id>:<form_key>` (I46) |
| `src/Ui/Controller/{Suppliers,SupplierItems}Controller.php`, `views/{suppliers,supplier,supplier_form,supplier_items,supplier_item,supplier_item_form,settings}.php` | `/ui/purchasing/suppliers…`, `/ui/purchasing/supplier-items/{id}…`, `/ui/reference/settings`; supplier tasks in `/ui/documents/reviews`; the Suppliers panel of `/ui/items/{id}` (I40, I46) |
| `tests/Integration/Suppliers/`, `tests/Integration/UiKernel/SupplierScreensTest.php`, `Migration0009Test`, `SettingsTest`, `tests/Unit/{CsvReader,SettingsParse}Test.php` | suppliers (lifecycle, items, invariants, ERP import end to end through the CLI, races with `supplier_worker.php`: two processes, one connection each), the screens, the schema, settings and the CSV reader |
| `migrations/0010_purchase_orders.sql` | Phase I-2 pos task: the PO `document_type` row (review `all` due 7, approval `over_value` 10000 whole GBP, `reject_action` `record`), `document_type.reject_action`, 3 PO reversal reasons, `po.*` settings, `purchase_order` (header extension: supplier, state after approval, totals, company + supplier snapshots, sent / closed), `po_line` (line extension, cascades with its draft line), `po_posting` (write-once anchor of the approved content) (I48–I59) |
| `src/PurchaseOrders/PurchaseOrderHandler.php` | the PO `DocumentHandler` (registered in `DocumentHandlers::all`): validate (active supplier FOR SHARE, approved import route and no open route approval (I72), sellable warehouse, the line formulas, VAT codes), approvalUnits = ceil(net), post (totals, snapshots, `po_posting`, `po` price history, `last_po_*`), reverse (refused with receipts; puts `last_po_*` back to the newest standing PO: I81); no stock (I50) |
| `src/PurchaseOrders/PurchaseOrders.php` | the PO service: createDraft, saveDraft, addLine (scan resolution), addSupplierItem, importLines, approve, markSent (PDF archived when a file store is given; `sendWarnings` need acknowledging: I86), cancel, withdraw, amend, copy, close, openLines / applyReceipt / reverseReceipt (for I-3), onOrder / inDrafts (for the reorder list), warnings, pdfData, exportRows (I52) |
| `src/PurchaseOrders/{PoMath,PurchaseInvariants,PoLinesFile,PurchaseOrderPdf,ErpOpenPoImport}.php` | integer money (half-up line amount, 6-decimal unit cost, per-line VAT, ceil approval units: I51); P1–P6 (called by `Invariants::check`); the lines file (CSV / XLSX export, all-or-nothing import rules: I58); the PO PDF on `Fpdf` (letterhead, banners, repeated table header: I52); the ERPNext open-PO import (I56) |
| `src/Output/{XlsxWriter,XlsxReader}.php` | XLSX through openspout ^4.32 (MIT): text cells always `StringCell` (never a formula), the reader's zip-bomb guard (16 MiB a part), the streaming 1,000-cells-a-row pre-scan and row / column caps (I58, I83); `Fpdf` takes an optional footer text |
| `bin/document_rules.php`, `bin/import_erp_open_pos.php` | document_type rule changes (`--admin`, audited `document_type.change`: I57); the ERPNext open-PO import (I56); both in `docs/ops.md` |
| `src/Ui/Controller/PurchaseOrdersController.php`, `views/{purchase_orders,purchase_order,purchase_order_edit}.php` | `/ui/purchasing/orders…`: list + CSV + new-order form, the one-form editor (version / line_count / lines_editable first; editable while `editorFields()` < max_input_vars; "Save and approve" in the same form: I73, I87), the order's view with its actions and the decide box, lines CSV / XLSX, the PDF; `UiRequest::fieldsMatching` reads the editor's rows (I53) |
| `tests/Integration/PurchaseOrders/`, `tests/Integration/UiKernel/PurchaseOrderScreensTest.php`, `Migration0010Test`, `DocumentRulesCliTest`, `tests/Unit/{PoMath,PoLinesFile,XlsxRoundTrip,PurchaseOrderPdf}Test.php` | POs: lifecycle, the receipt API, invariants P1–P6, races (`po_worker.php`: two processes), the ERPNext open-PO import end to end through the CLI (synthetic files), the screens, the schema, the rules CLI, money, the lines file, XLSX and the PDF |
| `migrations/0011_reorder.sql` | Phase I-2 reorder task: `sales_import_batch` (one per loaded export: files, sha256, range, unknown / unlinked counts; never deleted), `sales_history_day` (daily sales per site variant, mapped to items at read time), `channel_snapshot_day`, `listing_stock_day` (unsellable days), `listing_stock_latest` (the site's last snapshot), `item_reorder`, `reorder_brand`, `demand_anomaly` (seeded 14–22 Sep 2026; never deleted), `reorder_demand`, the 14 `reorder.*` settings (I60–I71) |
| `tools/sales_history/export.php` | the read-only sales export from the live sites, run on the Vape and Go box (standalone `mysqli`, no CW code): V1/O1/O2/S1–S3, READ ONLY per 7-day slice, the EXPLAIN gate (exit 3), the Threads_running guard, files only under `CW_SALES_EXPORT_ROOT`; stock days of every variant sold in the 365 days to `--to` (a lookback pass for shorter windows, tool 1.1) (I60, I76; `docs/ops.md`) |
| `src/Reorder/SalesHistoryImport.php`, `bin/import_sales_history.php` | loads an export: manifest and sha256 checks, the coverage rules (overlap replaces, gap refused), one transaction per 7-day slice, the mapping report (not `mapped` = unlinked), the latest site stock only when newer, the month and anomaly-uplift report (I61, I77) |
| `src/Reorder/{DemandMath,PromoDetector}.php` | pure: one listing's demand (exclusions, spike cap, 28/91-day blend, fallbacks; e4 integers) and the promotion days of a brand from revenue per unit (bcmath) (I62, I63) |
| `src/Reorder/DemandBuilder.php`, `bin/reorder_demand.php` | rebuilds `reorder_demand` (GET_LOCK, chunks of 1,000 items, one write transaction) and an item's day-by-day view; no cron (I62) |
| `src/Reorder/{ReorderMath,ReorderList,Explain,ReorderSettings,DraftPos}.php` | the reorder line (target, ROP, need, packs), the list (filters, CW or usable site stock with the `site_stock_unreliable` flag, on order / in drafts from `PurchaseOrders`; ROP capped by max stock), the "Why", item / brand settings and anomaly windows, "create draft PO" (one per preferred supplier) (I64–I67) |
| `src/Purchasing.php` `stockOf()` | CW's sellable stock of an arbitrary set of items (the reorder list) |
| `src/Ui/Controller/{Reorder,SalesHistory}Controller.php`, `views/{reorder,reorder_item,reorder_brands,reorder_anomalies,sales_history}.php` | `/ui/purchasing/reorder…` (list, CSV, draft — lines already in drafts not pre-ticked —, recalculate up to `UI_REBUILD_MAX_ITEMS` linked items, item, brands, anomalies; I79, I84) and `/ui/purchasing/sales-history` (+ `unlinked.csv`); live menu items (I68) |
| `tests/Integration/Reorder/`, `tests/Integration/UiKernel/{ReorderScreens,SalesHistoryScreen}Test.php`, `Migration0011Test`, `tests/Unit/{DemandMath,PromoDetector,ReorderMath,Explain}Test.php` | the export against a fake site schema (`cw_test_<slot>_site`), the import through the CLI, the demand build, the list against real POs, the drafts, the screens; `ReorderFixtures` (trait) / `ReorderTestCase`; opt-in: `RealDataRehearsalTest` (`CW_REHEARSAL_DIR`), `DemandBuilderTest::testTheBuildAtScale` (`CW_REORDER_PERF=1`) |
| `migrations/0013_company_profile.sql` | the company details printed on POs: `company_profile` (one row per version, append-only for cw_app; `baseline_version` on a confirmation), version 1 copied (tidied) from the nine `company.*` settings, which are then deleted from `app_setting`; `review_task.subject_type` + `company` (I90–I99) |
| `src/Company/CompanyDetails.php` | the company details: `current()`, `company()` (what a PO prints; `Settings::company()` returns it), `check()` / `tidy()` / `unsaved()` (validation and normalisation), `missing()`, `problems()`, `save()` / `confirm()` (version-checked, the PRIMARY KEY as the lock; the check of a person's confirmation of their own watched change against the baseline: `involved()`, I94), `decideReview()`, `refusal()`, `decidableCount()`, `reviews()`, rejected changes (`rejectedIn()`, `ordersWithRejectedDetails()`, I98), `history()`, `changesSince()`, `watched()`, `formatVat()`, `vatChecksumOk()`, `unprintable()` (Windows-1252) |
| `src/Company/CompanyInvariants.php` | C1–C4, called by `Invariants::check`: versions 1..n, a confirmation changes nothing, one audit row per version, the right roles at the time, checks decided by nobody involved (I91) |
| `src/Ui/Controller/CompanyController.php`, `views/{company,company_form}.php` | `/ui/reference/company` (details, status, problems, checks, orders carrying a rejected change, history), `/edit` (the one form, drawn tidied), POST save and `/confirm` (FormOnce + version; a form sent again comes back ready to save), `/reviews/{id}/{approve,reject}`, `/sample.pdf` (`PurchaseOrderPdf::sampleData`); the Settings page's company card; the PO pages' "do not send" note (I90–I99) |
| `tests/Unit/CompanyDetailsCheckTest.php`, `tests/Integration/Company/CompanyDetailsTest.php`, `Migration0013Test`, `tests/Integration/UiKernel/CompanyScreensTest.php` | the form's rules; the service (versions, stale and racing saves, confirm, the check at confirmation however many saves it took, rejected changes and their orders, roles, PO snapshots, the app login's grants and a made-up version found by C1–C4); the seed copy, its tidying and re-runs; the screens (roles, admin 403 on every POST, CSRF, stale and re-sent forms, required fields, an untidy seed, the review queue, the lone owner's check, flagged orders, phone-width markup) |
| `migrations/0016_item_cards.sql` | IM3: `item_card` (the legal and buying fields, one row per item, NO_DELETE; `first_confirmed_at` never cleared; `confirmed_breaches` = the rules the last confirmation blocked, kept until the next; 0 ml for a kit only), `item_card_change` (append-only history with the whole card after each write), `barcode_review` (the barcode review queue; append-only but for its decision columns; `open_key`; `moved_away`), `import_run.kind` + `item_cards` (I100–I124) |
| `src/Catalogue/ItemRules.php` | pure: the TRPR limits (refill 10 ml, tank / pod 2 ml, 20 mg/ml) and the single-use rule (`breaches`), blocked vs warnings (`status`: the last confirmation's rules block until the next one; `level`, `enforced`), what a confirmation needs (`missing`, `neededLabel`; a kit's capacity), `advice` (never blocks), the same rules in SQL (`sqlBreach`, `sqlBlocked`, `sqlFlagged`), integer comparisons (`scaled`, refuses floats) (I102, I103, I113, I115) |
| `src/Catalogue/ItemCards.php` | the only writer of `item_card` / `item_card_change`: `card`, `check` (the field parsers), `plan` (pure: what a write would do, the cross-field rules, the flavour status; the CSV check runs it too), `save` (kinds change / accept / import), `accept` (a proposal still offered), `confirm` (missing fields, the acknowledgement of a block, `lifted`), `history`, `editor` (catalogue.edit, never admin), `snapshot`, `BLOCK_EFFECT` (what a block stops today) (I101, I103, I113, I114, I121) |
| `src/Catalogue/CardProposals.php` | read-only suggestions from the matcher's identity card (`sku`) and the linked listings' features (or the Normalizer on their titles): nicotine, ml, product type (never from "disposable"), flavour, brand, and duty from the type; never single-use (I104) |
| `src/Catalogue/ItemCompliance.php` | what the other modules ask: `statusOf`, `blocked`, `assertAllowed($skus, order|receive|sell, $lock)` (422 item_blocked; a write path passes `$lock` = true: FOR SHARE), `receiving` (for IM6: blocked, warnings, stamp_required with an unknown duty answer treated as duty-liable unless the card names a dry type) (I103, I119, I122) |
| `src/Catalogue/{ItemBarcodes,BarcodeReviews,BarcodeSync}.php`, `bin/sync_barcodes.php` | a person's barcodes (add with units per scan, remove recorded as a decided review, change units; `parse` with the check digit); the review queue and its decisions (`KEEPS_AWAY`, stale refusals, `moved_away` for the item a move leaves, usability restored only when the last open review is decided and nobody ruled the barcode shared, `ruledShared`); the sync from linked listings (dry run by default, chunks of 1,000, idempotent, audited; `keys`: junk and restricted codes skipped; the pair's decision re-read under the lock; `unlinkedSources`) (I106–I108, I116–I118) |
| `src/Catalogue/{ItemCardList,ItemCardCsv,ImportRolledBack}.php`, `bin/import_item_cards.php` | the item cards list (filters incl. blocked, stock order, summary) and its CSV; the import in two steps (a lock-free check of every row, then the changing rows saved in one transaction; dry run by default, all or nothing, the cap on CHANGED rows, `card_version` guard, unknown columns refused, the export's formula apostrophe read past; a savepoint inside FormOnce's transaction that lets a deadlock through; `recordRefused`; the origin) (I109, I110, I120) |
| `src/Catalogue/ItemNames.php`, `src/Ui/Controller/ItemNameController.php` (`POST /ui/items/{id}/name`, catalogue.edit), `views/item.php` (Details' Name part) | an item's own name (IR1-IR6): `clean` (trimmed, single spaces, 1-255 characters, no control or hidden characters), `rename` (one transaction: the person again, the item FOR UPDATE, a merged item refused, the same name writes nothing, 409 `name_changed` against the name the page showed, the name and audit `sku.rename` {code, before, after}), `history` and `formerMatches` (both from those audit rows: the page's history, Find by a former name); nothing is sent to a website (`tests/Unit/ItemNameRulesTest.php`, `tests/Integration/Catalogue/ItemNamesTest.php`, `tests/Integration/UiKernel/ItemNameScreensTest.php`) |
| `src/Catalogue/CatalogueInvariants.php` | IC1–IC3, called by `Invariants::check`: history versions 1..n per card, each card equal to its latest snapshot, a barcode with an open review unusable (I111) |
| `src/Ui/Controller/{ItemController,ItemCardsController,BarcodesController}.php`, `views/{item,item_card_form,item_cards,item_cards_import,barcode_reviews}.php` | the item page's Item card section (state, rules, suggestions with "Use this", confirm with the acknowledgement box, history) and Barcodes (add / units / remove); `/ui/items/{id}/card` (form), `/ui/items/cards` (+ `.csv`, `/import`), `/ui/items/barcodes` (queue, `/{id}/decide`) (I109) |
| `tests/Unit/{ItemRules,Gtin,ItemCardCheck}Test.php`, `tests/Integration/Catalogue/`, `Migration0016Test`, `tests/Integration/Reorder/ReorderItemCardTest.php`, `tests/Integration/UiKernel/ItemCardScreensTest.php` | the rules at their edges, GTIN check digits, the parsers; the service (warn → block, who, versions, flavour status, suggestions, receiving, SQL = PHP, the invariants), the sync (dry run = real run, idempotent, decisions, removals, the CLI), the CSV (round trip, all or nothing, the CLI), races with two real connections (`CatalogueRaceTest` + `catalogue_worker.php`: two first saves, two saves, the sync against a person adding the barcode); the reorder list, draft POs and PO approval honouring the cards; the screens (roles, 403 on every POST, CSRF, stale and invalid forms, one effect per form, the queue, the list and CSV, the import, phone width, hostile text) |
| `migrations/0017_receiving.sql` | IM6 Receive (+ invoice): `goods_receipt` (the GRN header extension: supplier, PO, `invoice_key` UNIQUE with the supplier while live, received at, the paper-sheet reason, the bench's checklist), `grn_line` (the line extension: pack, packs, provisional pack price, PO line, mode choice, the bench's stamp check and exceptions, the posting's split and mode; cascades with its draft line), `grn_posting` (write-once anchor), `incident` (the register; append-only but its resolution), `item_selling_mode` + `item_selling_mode_log`, four `receiving.*` settings (I125–I147) |
| `src/Receiving/GoodsReceipts.php` | the receipt service: createDraft (FormOnce on the screen; a PO copied down), saveDraft (anyone holding `doc.GRN.post`, DA1; the bench findings carried with the lines), addLine (scan / supplier code / CW code / search: `PurchaseOrders::resolve`, a case barcode = a pack of its units), addChoice, copyFromPo ("receive all as ordered"), importLines (the supplier's sheet), bench (anyone holding doc.GRN.post), attach (FileStore; the invoice copy a PDF or a photo), post, cancel, the readers (lines, plan, receivableOrders, stockNow) (I125–I131, I138, I140, I145) |
| `src/Receiving/GoodsReceiptHandler.php` | the GRN `DocumentHandler` (registered in `DocumentHandlers::all`) and `ReviewInvolvement`: validate (formulas, the plan's problems), post (the PO's rows after the series, the plan again under locks, PO receipts, the lines' posting fields, incidents, selling modes, the anchor, audit, then ONE `bookForDocument` into MAIN / VERIFY / UNSTAMPED at the line cost), reverse (PO receipts back, incidents dismissed, the invoice key freed), `content()` (G3) (I128, I133, I143) |
| `src/Receiving/{ReceiptPlan,ReceiptMath,ReceiptLinesFile,SellingModes,Incidents,ReceivingInvariants}.php`, `src/Documents/ReviewInvolvement.php` | what posting would do and what stops it (one computation for the screens, validate and post); the pure arithmetic (invoice key, the split, the expected duty, the tolerance cap); the supplier sheet reader; the selling mode on receipt; the incident register; G1–G8; the document-base hook that keeps a bench checker out of the review (I129–I137, I140, I142) |
| `src/Ui/Controller/{Receiving,Incidents}Controller.php`, `views/{receipts,receipt,receipt_edit,receipt_bench,receipt_files,bench_list,incidents}.php` | `/ui/receiving…` (list + new delivery, the one-form editor and the read-only page, copy, import, files, post, cancel, reverse, the bench list and the bench check, `template.csv`), `/ui/receiving/incidents` (+ resolve); reviews of a GRN come back to its page (`ReviewsController`), the document page links it (I141). Plain words (U85-U90): every word from `Ui\Words` (`RECEIVING`, `RECEIPT`, `BENCH`, `INCIDENTS`, `RECEIPT_*`, …), refusals by code (`ReceivingController::plain`), the goods-in plan's sentences said again by `src/Ui/ReceiptWords.php` (pure; `tests/Unit/ReceivingWordsTest.php`) |
| `tests/Integration/Receiving/` (`ReceivingTestCase`, `grn_worker.php`), `tests/Integration/UiKernel/ReceivingScreensTest.php`, `Migration0017Test`, `tests/Unit/ReceiptMathTest.php` | the receipt's life (the box of 5, a PO copy-down, exceptions, a reversal), its rules (invoice number and copy, supplier, blocked items, the relay route, the paper sheet, the tolerance, the selling modes, the bench's figures, who may do what, the bench checker kept out of the review), the duty stamp and its date, the supplier sheet (CSV with a letterhead, all or nothing, XLSX), G1–G8, races with two real processes (one posting, the tolerance, one invoice, one form, the PO's close), the screens, the schema's CHECKs, the arithmetic; `GrantsTest::testTheReceivingFlowAsTheAppLogin` |
| `migrations/0018_site_writer.sql` | IM10: `channel.site_writer` (the per-site switch, off), `item_channel_mode` + `item_channel_mode_log` (a legacy item's selling mode and low-stock threshold per site; NO_DELETE / APPEND_ONLY), the setting `site_writer.receipt_mode_sites` (I148–I166) |
| `src/SiteWriter/{SiteView,SiteModes,SiteWriterInvariants}.php` | the `site` block of every feed view (rules, the movements behind a change); the per-site modes (the switch, a receipt's modes, the stamp); W1–W2 (I150–I163) |
| `src/Availability.php`, `src/ChannelAdmin.php`, `bin/channel_set.php` | the views carry `site`; `/v1/changes` adds `site.moves`; `--writer=on|off` (I149, I154) |
| `src/Ui/Controller/SellingModeController.php`, `views/item.php` (section `#selling-mode`) | the selling-mode switch on the item page, `POST /ui/items/{id}/selling-mode` (`modes.set`) (I158) |
| `tests/Unit/SiteViewTest.php`, `tests/Integration/SiteWriter/`, `Migration0018Test`, `tests/Integration/UiKernel/SellingModeScreenTest.php` | the rules; the feed (switch, blocks, per-site modes, blocks of the item card, moves, invariants); a receipt's modes on the feed; the schema; the screen |
| Vape and Go connector 0.4.0 (`App_proto/src/central_warehouse`: `lib/writer.php`, `bin/cw_notify.php`, `sql/cw_connector_v3.sql`, `tests/writer_*_test.php`) | the site's half (SC6–SC14): the worker's `writer` step, the guards H11–H14, the read-only admin fields, EMAIL SAFETY; not committed |
| `migrations/0019_set_it_yourself.sql` | the set-it-yourself pack (Y1–Y38): `config_change` (every configuration change as a version, baselines of every seeded row), `integrity_run`, `warehouse_location`, `staff_role_request`; warehouse owner/active/system columns; `staff_user.setup_until`; the supplier's approved-alone evidence; the `approvals.*` and `staff.*` settings |
| `src/Admin/{ConfigHistory,ConfigInvariants}.php` | the history of settings, reasons, document rules, warehouses and places (`record()` inside the change's transaction, `checkSeen()` for the form's version, `authorise()` = `settings.manage`) and its nightly checks K1–K4 (`Invariants::nightly()`); loosening an approval rule needs `staff.approve` (`ApprovalRules::loosens/authoriseLoosening`, `DocumentRules::loosens`, Y45) |
| `src/Admin/{DocumentRules,ReasonCodes,Warehouses,ApprovalRules}.php`, `src/Settings.php` `change()` | the services behind the screens and the CLI: a kind of record's rules, reasons, warehouses and places, the approval switches (`ApprovalRules::on/number`, read live); a setting changed with a reason and a version |
| `src/Admin/{Sites,AuditSearch}.php`, `src/Ops/IntegrityRuns.php` | read side of the Websites page, the audit log search and CSV, the safety check's runs (written by `bin/invariants.php`) |
| `src/Staff/{Enrolment,RoleRequests,StaffSessions,SetupCode}.php`, `StaffAdmin::enrol/newSheet/resetAuthenticator/resetPassword/setupInfo/signOut`, `src/Output/QrCode.php` | adding a person with a sign-up sheet (QR code + one-time set-up code), /ui/enrol and /ui/new-code (the person's own fresh secret, confirmed before any session; an admin never holds both factors: Y40-Y44), the resets, signed-in devices, the staff-grant and staff-reset requests; the QR matrix (`bacon/bacon-qr-code`) |
| `src/Ui/Controller/{Settings,Approvals,Reasons,Warehouses,System,Access,StaffRequests}Controller.php`, `src/Ui/ConfigWords.php`, views `setting`, `config_history`, `approvals`, `reason(s)`, `warehouse(s)`, `sites`, `integrity`, `audit`, `access`, `staff_sheet`, `enrol`, `staff_requests` | the set-it-yourself screens; `ConfigWords` says a version's who/what in words |
| `tests/Unit/SetItYourselfUnitTest.php`, `tests/Integration/Admin/`, `tests/Integration/Staff/StaffSetUpTest.php`, `Migration0019Test`, `tests/Integration/UiKernel/SetItYourselfScreensTest.php` | the services, the switches' effects (and S2/S3), the audit search, the staff set-up, the baselines, the screens end to end |
| `migrations/0021_mapping_bulk.sql`, `src/Mapping/BulkDecisions.php`, `src/Ui/Controller/{Bulk,StoreProducts}Controller.php`, views `mapping_overview`, `store_products`, `bulk_bar`, `bulk_confirm`, `bulk_result` | store-wise review and bulk action on the matching screens (M46-M53, U106-U112): the store selector (`ReviewController::storeItems`, the `channel` value kept by `Sections::MAP` `keep`), the "By store" overview (`Queries::storeBands`), Store Products (`Queries::storeStateCounts`, `storeProducts`), the tick boxes and the action bar (app.js, section 21 of app.css), row-by-row decisions with skips and a batch (`mapping_batch`, `mapping_batch_row`, `screen:<id>` on every decision), the result/batch page, DecisionService's `unignore` and `send_back`, the settings `mapping.bulk_confirm_bands` (a `list_in` setting drawn as tick boxes), `mapping.bulk_max_rows` and the switch `approvals.mapping_bulk_second_ok` |
| `tests/Integration/Mapping/BulkDecisionsTest.php`, `tests/Integration/UiKernel/BulkScreensTest.php` | the service (skips with why, Second approval, the settings, order and batch, the two new decisions, who may) and the screens (the bar per list and person, the second steps, the refusals, the result page, CSRF and permissions, the store everywhere, Store Products' states, undo one match, the settings page) |
| `migrations/0022_stock_ops.sql` | pack A1: the kinds SIN, SOUT, TRF, REL (+ their series) and ADJ's sizes; `document_type.size_approval/size_units/size_value` (the OK first for a big record, off); `reason_code.needs_given_to/below_zero` and the uses `stock_in`, `stock_out`; new reasons with baselines, found/sample/other's next versions; `stock_op` (a stock record's header), `other_account_entry` (the balance owed, append-only) (SO1-SO16) |
| `src/StockOps/` | `StockOps` (the stock records' service: drafts, lines, add by barcode / CW number / words, post, stop, cancel, take back, files, read side), `StockOpHandler` (one handler for the five kinds: validate, approval units, size, post, reverse; never below zero), `OtherAccounts` (another account's room and the balance owed: payments and their reversal), `CostHints` (average cost so far, last supplier price), `StockOpsInvariants` (O1-O6), `StockOpPdf` (transfer note, release invoice); `src/Documents/SizeApproval.php` (the OK first for a big record) |
| `src/Ui/Controller/{StockOps,OtherAccounts}Controller.php`, views `stock_ops`, `stock_op`, `stock_op_fields`, `stock_accounts`, `decide_box` | Stock › Stock In / Stock Out / Adjustments / Transfers (Releases, Balance owed): the boards, the record page, the create and details form, the balance owed; the decide box shared with the generic record page |
| `tests/Integration/StockOps/`, `tests/Integration/UiKernel/StockOpsScreensTest.php` | each kind drafted, posted and reversed with its ledger and balances; the rules (given to, below zero, approvals, ownership, places); the release and the balance owed; the screens, roles and CSRF |
| `migrations/0023_reservations_screen.sql` | Stock › Reservations (RS1–RS12): the one index the screen needs, `reservation (channel_id, status, id)` (a store's reservations of one state, newest first), online; no data and no column changes |
| `src/Ui/ReservationViews.php`, `src/Ui/Controller/ReservationsController.php`, views `stock_reservations`, `stock_reservation` | Stock › Reservations, read only (GET routes only; `CW\Reservations` stays the only writer): the list by id (`before`), one index range per (store, state) pair merged (`ids()`), the search (an order reference whole, else the orders that hold a product now: `find()`), the figures (`totals()`, `heldByStore()`), one reservation (`one()`, `lines()`, `history()` = the stock ledger's rows of the order), the CSV (`export()`, 500 at a time by id); the controller turns the rows into the board's groups and words (`outcome()`). Every statement was checked with EXPLAIN on 60,000 orders (RS11): check a new one the same way before adding it |
| `tests/Integration/UiKernel/ReservationsScreenTest.php` | the screen through the real kernel, every reservation made by the engine itself: the tab and its place, each state and group, the store selector, the state filter, the search, the figures, one reservation with its lines and history, the CSV (type, header, formula-safe), the older pages by id and the export in batches, 404, 403, 405, nonsense in the address, the product page's links |
| `migrations/0024_by_product.sql`, `src/Ui/Controller/ByProductController.php`, `src/Ui/ByProductContext.php`, views `by_product`, `by_product_map` | Products › By Item (M54, U113-U122; the paths and keys still say `products` / `by_product`): one row per warehouse item (a `sku` row), one column per row of `channel` (`Queries::everyStore`), a cell's state and the item's parent product ("Product: …", the best-selling matched variant's `product_title`) from three reads (`Queries::productCells`), the coverage filters and their counts (`productCoverage`, `productIds`, `productsBefore`), the search (`productText`: a text with no usable word finds nothing), the CSV (each variant with its own note), and the picker of a store's variant for one item (`suggestedFor`, `waitingListings`, `pickerRows`; a plain opening runs its pre-filled search only when nothing is suggested). It only reads: "Choose" opens the variant's page (the website product's page) with `?pick=`, and `ByProductContext` (`via=product`, an item's number, a store code, the list's filter and search, and the picker's own search and page `pq` / `pp`) carries "came from By Item" there and back (`ReviewController::show` / `decide`): Back is `pickerUrl()`, the redirect after a decision `listUrl()` (never `pq` / `pp`); 0024 is two indexes (`channel_listing (sku_id, channel_id)`, `match_proposal (status, proposed_sku_id, listing_id, band)`); section 22 of app.css. **The quick match** (the owner's request of 20 Oct 2026): a "Not on this store" cell of someone who may decide has "Match…" as a `<details data-quick-pick>` with the picker's search box; its box and button name (`form=`) a GET form of the picker drawn after the list (the list sits inside the bulk form; a form inside a form is no form), so without app.js Search opens the picker. With app.js the fold shows `GET /ui/review/products/{id}/map/options` (`ByProductController::options`, Route::DECIDE, read only, `Context::fragment`: no layout; view `by_product_options`, root `data-qp-fragment`, rows and buttons with `data-listing-id`, `data-sku-id`, `data-channel`): the picker's two lists (`choices()`, shared with `map()`), each variant with its details and a "Match to …" POST of the variant's own decide route carrying `expected_map_version`, the open `proposal_id`, the units and `ByProductContext::query()` (with `pq`), so success returns to the list at the row and a refusal lands on the variant's page with its words; no "Match to …" for a row `OneAtATime` names or a Conflict for a non-lead ("Choose" and the lists' line instead; the fragment asks `OneAtATime::ofWaiting()`, of()'s answer for variants that still wait in a fixed number of reads: no spot check's verdict is needed, since a waiting variant is never a confirmed match). The decide route refuses such a row itself (`DecisionService`, docs/decisions.md DG1, DG2): another lead's spot check's match (403 `spot_check_other`), and any variant decided one at a time sent without its own page's `seen` (409 `one_at_a_time`), so a fold drawn before the variant became one lands on the variant's page with the refusal in words. app.js's one `fetch` (`fragment()`) serves this fragment and the lists' Check & match fold (same origin, parsed by DOMParser, shown only with the root of the route it was asked of: `UiUnitTest::testTheAssetsNeedNothingFromOutsideAndNoEval`). **Check & match** (docs/decisions.md CM1-CM4): on To review's Likely list and Store Products a row found by the check on arrival with a Likely suggestion has `check_fold` (a `<details data-check-fold>`); app.js shows `GET /ui/review/listing/{id}/check` (`ReviewController::check` / `foldFacts`, view `listing_check`, root `data-lc-fragment`), which alone decides whether the row is clean (`FOLD_BLOCKS`, from the variant page's own `whyOf()` / `unitsOf()` / `Compare::rows`) and then draws Yes / No POST forms of the decide route with `seen`, `from=check`, the list's way back (QueueContext or `StoreContext`, `lp`, `nx`); `decide()` passes `foldRecheck()` to `DecisionService::decide(..., $recheck)`, asked under the listing's lock (409 `check_changed`). The search of the store's waiting variants (`Queries::waitingListings`, picker and fold) asks every word (up to 6, AND; the longest first) of `WAITING_WORD`, an OR cheapest first: option number, names, brand, `site_product_id`, `perma_link` (LIKE), any part of a barcode, any attribute value and the features' flavour and range words (JSON_SEARCH with the word in utf8mb4_0900_ai_ci: case and accents ignored, JSON keys are no words); a word with a digit also of `WAITING_NUMBER` (an attribute's numeric `$**.value`, the features' product id, strength, size and range numbers, as text); one LIKE scan of the store's waiting profiles, no query per row (on 10,000 profiles about twice the names-only search of before: 0.2-0.35 s on cw-test). `UiResponse::form()` honours `form=` |
| `migrations/0026_new_variants.sql`, `src/Ui/Controller/NewVariantsController.php`, view `new_variants` | Products › New Variants (M60-M62, U131-U138): one store's variants (`channel_listing` rows) first seen in a period (`created_at`), newest first, each with what it is (`Queries::NEW_KINDS`: New = an open "new product" suggestion, Suggested match, No suggestion (`not_checked`) = no open suggestion, Matched, …) and what the website said of it where the profile's features hold it (`variant_status`, `is_placeholder`); the filter (`NEW_FILTERS`), Store Products' search, the pager and the CSV (`Queries::seenRange`, `seenSinceByStore`, `newVariantCounts`, `newVariants`, `newVariantRows`, all on the index `channel_listing (channel_id, created_at, id)` named in a hint; the open suggestion joined after the listing, `JOIN_ORDER`); whether the store sends, from its mode and its latest heartbeat (`Queries::storeLink`, `NewVariantsController::sending`); the period the page opens with is the setting `mapping.new_variants_days` (`Settings::RULES` 1 to 365; baseline in 0026). It only reads. The "seed" is the existing bulk route with `source=new`: `BulkDecisions::NEW_ACTIONS` (create as new items, confirm match, ignore) and `seedCheck()` + `nameChecks()`, ONE rule for every bulk "create as new" (New Variants and the New products list, M61): ONLY a variant with an open "new product" suggestion becomes an item; skipped with why, in this order: `made_before` (`sku.origin_listing_id`, `madeFrom()`), `suggested_match` (New Variants only), `page_heading`, `not_published` (the features' state, else the open suggestion's evidence: `siteState()`), `not_checked` / `no_suggestion`, `match_no_item` (New Variants: a Strong or Likely match that names no item, `matchNoItem()`) or `not_new` / `band_not_allowed`, `changed_since_check` (`match_proposal_basis.identity_hash` against the profile's, or the title in the suggestion's evidence against the title now, `KeyEligibility::sameTitle`: `changedSinceCheck()`), `barcode_elsewhere`, `name_elsewhere` (the name `DecisionService::cardFrom` gives, one look-up per name on `sku (name)` of 0026: `namesTaken()`), `name_twice` (two ticked rows of one name), and the existing skips; each "create as new" reads its name again just before its decision (`one()`: a read, not a lock); the list's rows say the same before ticking by asking the same static functions (`NewVariantsController::row`), and a store with no "New product" suggestion in any state is told so (`Queries::everFoundNew`, `never_new`); the CSV asks for one id more than it may hold and writes its last line only when that one came back (`csvText`); `mapping_batch.source` `new` (0026, the column's whole list: review, store, item, new); `BulkController` (the way back, the result page's words `NEW_VARIANT_ACTION` / `NEW_VARIANT_DONE`). For every list of the route: `Gtin::forms()` (a barcode is looked up as stored, as its key and zero-padded up to 14 digits, every barcode of the listing), a ticked number above INT UNSIGNED and a note that is not UTF-8 are refused whole before anything is written (`BulkController`, `BulkDecisions::run`; `DecisionService::reason` checks the note's text for the single page). No decision, role or two-person rule of `DecisionService` changed. Every statement was checked with EXPLAIN on 38,000 variants (U136): check a new one the same way |
| `tests/Integration/UiKernel/NewVariantsScreenTest.php`, `tests/Integration/Mapping/BulkDecisionsTest.php`, `tests/Integration/UiKernel/BulkScreensTest.php`, `tests/Unit/GtinTest.php` (and `UiReviewFlowTest`, `UiSecurityTest` in slot `ui`) | three stores made by the test: the tab and its place, a store's variants newest first with their facts and what each is in words, the sentence about the store from its mode and heartbeat (off, in contact, quiet), the empty states, the period filter and its setting changed on the Settings page, the filter with counts (both ways of counting agree, each list as long as its count), search, pager, CSV, the bar per person and its line, "Create as new items" (an item only for a New row; each skip with its reason: not checked incl. a sent-back variant, an item made from it before incl. after a later check says "new" again (both orders), page heading, not published incl. from the check's record after a rename, changed since the check, a name an item has or two ticked rows share, one the computer could not decide, suggested match, barcode elsewhere incl. the zero-padded twin, matched, waiting, ignored; each row saying so before it is ticked; the result page's words; the one-at-a-time way still open), the same guards on the New products list (`BulkDecisionsTest`, every test over both lists), the seed on whichever store has a variant marked New and the sentence for a store that has none, the CSV's last line on both sides of the limit and with counts that are wrong either way (`csvText`'s last parameter), a variant judged under another title, a match that names no item, the name read again at a row's turn (two rows that differ by an accent; and `prechecks()` then `one()` driven by reflection around an item made in between, as `BarcodeSync::writeLocked` is), the second-OK switch and the most rows, Confirm match and Ignore… from this list, CSRF and jobs, numbers out of range and a note that is not text (New Variants, the strength lists, Store Products, the single page), odd values in the address, the indexes and the plans of the list, the name look-up, the item-made-before read and `everFoundNew` (EXPLAIN); what counts as a suggestion to make on the existing lists unchanged; the owner's naming is pinned in `WordsTest` |
| `tests/Integration/UiKernel/ByProductScreenTest.php`, `tests/Unit/ByProductContextTest.php` (and `UiReviewFlowTest`, `UiSecurityTest` in slot `ui`) | the tab, a cell's states over three stores and a fourth row of `channel`, the parent product, who sees "Match…", filters with counts, search (also with no usable word), pager, CSV (two variants of one store, each with its own note), the picker (when its search runs, its pager with an emptied search), Choose and the decision made on the variant's page leading back with its notice, Back to the picker as it was left, the context's crafted values, odd addresses in words; the owner's naming is pinned in `WordsTest` |
| `src/Mapping/OneAtATime.php`, `KeyHold::IN_FORCE`, `Queries::SHOWS` / `queue()` / `nextInQueue()`, `QueueContext::$show`, view `one_at_a_time` | the rows no bulk action takes (M63, U139-U143): `OneAtATime::of()` is the ONE read of them (`held`: a hold in force; `in_spot_check`: a match of a spot check that is not complete), asked by `BulkDecisions::prechecks()` and `one()` and by the three lists whose rows are variants (`ReviewController::queue`, `StoreProductsController`, `NewVariantsController`; `ReviewController::oneAtATime()` words the row's line: for a held-back row the day and the name only, never the hold's note, which is a long rule text and stays on the variant's page; `noBoxNotice()` words the notice, on the match-strength lists only). Products › By Item ticks ITEMS, not variants, and does not ask it itself: its preview and its apply go through `BulkDecisions::preview()` / `run()`, which do, so a held variant reads "Will be skipped" there (M56). A new list whose rows are variants asks it the same way and draws no box for the rows it names; a new rule of "never in bulk" belongs in `OneAtATime`, not in a screen. The "Show" filter of the match-strength lists is `QueueContext::$show` (a value of `Queries::SHOWS`; `showValue()` is null for All, so old addresses are unchanged): anything that builds a link or a form for a list takes it from `query()` / `pageQuery()`; `BulkController` keeps it by name (`show`) on its second step, its way back and the redirect to the batch page. `QueueContext::filtered()` says whether anything narrows the list (Show, found by, units, a search): `ReviewController::decide()` then ends on the notice `shown_done` instead of `queue_done`, because the last row shown is not the list's last. Its SQL is `OneAtATime::heldSql()` and `spotSql()` (the ids of `spotMatchesToDecide()`); its counts come from the small side (`Queries::queueShows()`), never from a second count of the list. To see the plans: `/root/cw_work/runs/ready_explain_script.php` (copy it to `tests/perf/` in a worktree, run it in a free slot; it fills and then resets that slot's test schema) |
| `tests/Integration/UiKernel/OneAtATimeScreenTest.php`, `tests/Unit/QueueContextTest.php`, `BulkDecisionsTest::testTheOneReadOfWhatNoBulkActionTakesAgreesWithThePreChecksRowByRow`, `WordsTest::testTheListsSayWhichRowsNoBulkActionTakesAndWhatAListShows`, `UiReviewFlowTest::testAHeldRowHasNoTickBoxAndTheReadyListIsConfirmedTogether` (slot `ui`) | a held-back row and a spot check's row on the three screens (no box, the line, `all=1`, the notice and its numbers); each choice of "Show" lists exactly its rows, with its count, and All is their sum (a search, units, another store, a hold released, a match answered); the choice through the pager, a variant's page and back, "the next one", the bulk form, its second step, the result page and a refusal; the notice after the last row of a choice or a search, and of a list nothing narrows; Ready + tick all + Confirm takes a full page and skips none of them as held or in a spot check; a hand-made form naming such a row is skipped as before on every list; the one read against the pre-checks, row by row, for every list and action, while a spot check waits and after it failed |
| `migrations/0025_by_item_bulk.sql`, `src/Ui/Controller/ByItemBulkController.php`, view `by_item_preview`, `BulkDecisions::preview()` / `checked()` / `itemChecks()` / `confirmScope()` / `rejectedBefore()` / `predict()` | Products › By Item, more rows and the bulk action with its preview (M55-M59, U123-U130): 50 / 100 / 200 items a page (`n`, the setting `mapping.by_item_page_size`, `ByProductController::pageSize`, `ByProductContext::PAGE_SIZES` and its `ln`); a tick on every item with a suggested variant and the bar with the store choice (`bulk_bar` takes optional `words` and `choice`; `app.js`: a box marked `data-bulk-manual` is left out of "select all"; a row sends `cells_<item>` = "variant.suggestion.version …" with EVERY suggestion it showed, and has no tick box above `ByItemBulkController::MAX_PER_ITEM` = the most `mapping.bulk_max_rows` can be); `POST /ui/review/products/bulk` is the preview (it saves nothing: `BulkDecisions::preview()` = the request checks `checked()` moved out of `run()`, `prechecks()`, `itemChecks()` and `predict()`, which states DecisionService's answers for a waiting variant and is held to them by tests); `POST /ui/review/products/bulk/apply` sends the preview's rows (`row_<variant>` = item.suggestion.version.1|0) through `BulkDecisions::run()` with the list context `item` (`mapping_batch.source`, 0025) and ends on the batch page (`BulkController::show`: By Item's words, tab `from=item` and way back); the limit `mapping.bulk_max_rows` counts variants; a matched variant is never changed in bulk (M53); a confirm leaves to a person a pair marked not a match before, an item that already has a variant or a waiting match on the store, and several suggestions on one store (`confirmScope()`, M59), and the list's cell says "Marked not a match" (`rejectedBefore()`: `match_reject` by its unique index); `checked()` refuses, for every list, a row whose variant number or version is beyond INT UNSIGNED (400, before anything is written). **`mapping_batch.source`:** 0025 adds `item`; a later migration that adds a value restates every existing value; an applied migration is never edited |
| `tests/Integration/UiKernel/ByItemBulkTest.php`, `BulkDecisionsTest` (the four `…Preview…` / `…ByItem…` / `…BeyondItsColumn…` tests), `BulkScreensTest` (the same bound on `/ui/review/bulk`), `UiReviewFlowTest::testByItemsBulkAction…` and `UiSecurityTest` (slot `ui`) | the rows choice and its setting; ticks and the bar per person; each action's preview (counts, every skip reason, the reasons for a second OK) and the proof that it writes nothing (every table's rows, checksum and next id); the apply and the result page; a change between the preview and the apply; rows the preview skipped; what a confirm leaves to a person and the "Marked not a match" cell with "tick all"; a row of more than 50 and of more than 500 suggestions; numbers beyond their column; a refusal's number filled in; the limit in variants; the store choice; Back with filter, page, rows and ticks; CSRF, permissions, odd and crafted values; over HTTP a page of 200 ticked items previewed and applied |
| `src/Ui/Controller/StoreNewItemsController.php`, view `store_new_preview`, `BulkDecisions::STORE_NEW` / `newChecks()` / `newApplyChecks()` / `openBatch()` / `nameWords()` / `cardHash()`, the bar's `formaction` (`bulk_bar`), the batch page's new items (`BulkController::show`, `bulk_result`) | Store Products' "Create new warehouse products for these" (NF1-NF8): a matching lead ticks a family that has no warehouse product (filter "Not matched" and the search), `POST /ui/review/store/new-items` previews the new product each row gets (the single page's card, 1 sale = 1; WILL CREATE / WAIT / SKIP with why; writes nothing), `POST /ui/review/store/new-items/apply` makes them row by row through `DecisionService` `new_item` (batch `screen:<id>`, source `store`, action `new_item`); a form key (`Idempotency`, key `bulk:<staff>:<key>`) makes one batch however often it is sent |
| `tests/Integration/UiKernel/StoreNewItemsScreenTest.php`, `tests/Integration/Mapping/StoreNewItemsTest.php` | the filter, the preview's cards and every skip, the apply and the batch page, sending again, the two-person rule, who may, the single create unchanged; held / spot check / on arrival, card changed, a name waiting, the form key |
| `src/Ui/Controller/SimpleMatchController.php`, views `simple_match`, `simple_match_options`, `ReviewController::decisionRequest()`, `Queries::productTotal()` / `listingByOption()`, the `simple-matching` blocks of `app.js` and `app.css` | Products › Simple matching (SM1-SM11; the owner's requests of 25 and 26 Oct 2026), the first matching tab: `GET /ui/match` (linking.view) is By Item's list and search with one column per store in the owner's order (`STORE_ORDER`: vapeandgo, vapebig, electrofag, then any other store), 50 rows a page, each row `#m-<sku>`; a cell lists the products matched there (name on the store, ID) and those waiting for a second OK; for `mapping.decide` ONE box (a text box with the list `app.js` draws at the page's top level: two lines per choice, the full name then "ID · status on the store · strength", opening to the left near the right edge, SM11) and Apply, at once in an empty cell, behind "+" in a full one. `GET /ui/match/options?sku=&channel=&q=` is the cell's choices (a fragment, `data-sm-fragment`: the item's suggestions for an empty box, else `Queries::waitingListings`, at most 20, each with its listing id, map_version and open suggestion); `POST /ui/match/apply` checks the product is the store's and still waiting at the version the form names (without the script a typed ID comes back chosen in the box, `confirm`, for a second Apply), then sends the decide route's own request (`ReviewController::decisionRequest`, shared with `decide()`) to `DecisionService::decide` with `addOnly()` as its recheck under the lock, and goes back to the row with the matching notice or a refusal said in the cell (`SAID`, `saidOf()`). It never changes or undoes a match (the product's page) |
| `tests/Integration/UiKernel/SimpleMatchScreenTest.php`, `tests/Integration/UiKernel/StoreProductsPagerTest.php`, `WordsTest::testSimpleMatchingSaysEveryRefusalInWords` | the tab and the four columns in order (a fourth store after them), a cell's matches and the waiting label, search, pager, who sees the box, the choices (words, ID; never matched, landing, ignored, waiting or another store's; the suggestions of an empty box), Apply through DecisionService (audit, the way back, the notice), a duplicate, every refusal in words, no token, the typed ID without the script (confirmed, then decided against that page), a match made while Apply waits (a second session), the exact ID first, the second OK, the units of the item's own suggestion; Store Products' Previous and Next carry the page (SM8) |
| `migrations/0051_hide_unsold.sql`, the HU block of `Queries` (`UNSOLD_SETTING`, `UNSOLD_HIDDEN_SQL`, `STOPPED_SQL`, `unsoldBefore()`, `unsoldShown()`, `exactIds()`, `unsoldHidden()`, `unsoldOfState()`), `StoreProductsController::unsoldLine()`, tests `HideUnsoldScreenTest`, `Migration0051Test` | The matching lists leave out what does not matter (HU1-HU9; the owner's yes of 26 Oct 2026): a website product not matched yet, with nothing sold in a year (`units_365d` 0 or NULL) and first seen (`channel_listing.created_at`) more than a year ago or at or before its store's first load (`channel.first_load_at`: set by 0051 from the stores' rows, by `bin/import_listings.php` for a new store, `ListingIngestService::recordFirstLoad`; read once per request, `unsoldBefore($store)`), is left out of Store Products (Not matched, Suggested, All, and their counts), To review (lists, counts, `bandCounts()`, `listLeft()`), New Variants ("Any time") and Simple matching's choices (`waitingListings`/`suggestedFor` with `hideUnsold`; By Item's picker keeps every one); its exact store ID or barcode still finds it (`exactIds()`); Store Products ends with ONE quiet line, "N products not sold in a year are hidden. Show them" (`unsold=1`, kept by its links). The setting `mapping.hide_unsold_days` is 365 (on) or 0 (off). Simple matching and the website product's "Pick a different product" (`productIds`/`productTotal` with `matchable`, `searchSkus(…, matching: true)`) leave out a warehouse product not sold any more (`item_card.discontinued`) or joined; its exact CW number shows it with no box and no "Use" (SAID `stopped`). To hide on another list: add `unsoldShown()` to its WHERE (with `exactIds()` for its search) and take `unsoldHidden()` off its counts. HU9 (answered "b"): the products already there at a store's first load count as old, so the about 12,900 are hidden now; the toolbar keeps `unsold=1` |
| `migrations/0027_arrival_check.sql`, `src/Matching/ArrivalRules.php`, `src/Mapping/ArrivalCheck.php`, `bin/check_arrivals.php`, the mark in `ListingIngestService`, `OneAtATime::ARRIVAL` / `arrivalRuns()` / `arrivalSql()`, `Queries::SHOWS` `arrival`, `Queries::arrivalCheck()`, `NewVariantsController::left()` / `arrivalLines()` | the check on arrival, build 1 (M64, M65, U144, U145): a rules-only suggestion for a never-touched variant whose barcode or copied web address points at an item. `ArrivalRules::decide(facts)` is pure (no database): the table of its docblock, `BANDS` (Check, Can't tell, Conflict: never Key, Manual or New item), `REASONS` (each an exact key of `Words::BAND_REASON`), `REFUSALS`, `permaKey()` (= `tools/first_match/run.php`'s). `ArrivalCheck::look(id)` reads the facts without a lock (the refusals of `state()`, the barcode look-ups on `sku_barcode` and the 0005 index, the address look-up on `perma_key`, the item's representative variant normalised afresh, "is the item taken"); `write(look)` is ONE transaction: the listing's row lock, `state()` again, the snapshot (identity, address, `arrival_seq`, its own open suggestion) still the same, the run row made on first use, `Proposals::add()`, the basis's identity compared, a `CwException arrival_moved` to roll everything back; then `mark()`, a compare-and-set on `arrival_seq` outside the transaction. `run(opts)` is what the tool calls (dry by default; `apply`, `channel`, `backfill`, `limit`, `max_seconds`, `after_id`, `each`); `score(store, run)` is read only. A run writes two `match_run` rows under one run id: source `arrival` (clean matches) and `arrival_warned` (the rest), so the lists tell the kinds by run (`OneAtATime::arrivalRuns()`, on the index `match_proposal (match_run_id, status, band, lane, listing_id)` of 0027). The mark: `listing_profile.arrival_state` (NULL = was there before the check, `queued`, `done`; `names` is kept for build 2), `arrival_seq`, `arrival_channel_id`, `arrival_checked_at`, `arrival_outcome`; `perma_key` is a VIRTUAL generated column. To add an outcome: a line in `ArrivalRules::decide()`, its key in `REASONS` and in `Words::BAND_REASON`, a case in `ArrivalRulesTest` and in `ArrivalCheckTest::testEveryOutcome…`. To add a refusal: `ArrivalCheck::state()` (it is asked twice by construction), `ArrivalRules::REFUSALS`, `Words::ARRIVAL_LEFT`, and ONE test of its own in `ArrivalCheckTest` that makes the refusal the only thing the variant has. Build 2 (not started): the website's state, the name search, New |
| `tests/Unit/ArrivalRulesTest.php`, `tests/Integration/Mapping/ArrivalCheckTest.php`, `tests/Integration/Migration0027Test.php`, `tests/Support/ArrivalFixtures.php` (and additions to `ListingIngestTest`, `BulkDecisionsTest`, `KeyBulkTest`, `OneAtATimeScreenTest`, `NewVariantsScreenTest`, `WordsTest`, `QueueContextTest`, `DeployTest`) | the rules line by line and their order, never Key / Manual / New, `permaKey` run against the batch tool's own function body; every outcome end to end; one test per refusal (nothing in `match_run`, `match_proposal`, `match_decision`, no audit row but the run's own record); the refusals again under the lock; a variant that moved between the look and the write; a dry run that changes no table (`CHECKSUM TABLE` of every table); the timer's form, the alarm, the backfill; its own suggestion kept, replaced, and replaced by "no longer"; `Reband` and `KeyEligibility` leave it alone; the score; the tool through `proc_open`; the locks against a listing push (workers, the feed clock held: `op_worker.php` op `check_arrivals`); the migration on a scratch schema with profiles and the 0005 index, and why it says COPY; the intake's mark and both hashes pinned to main's values; the third one-at-a-time kind on the engine and on the three lists, with the setting off and on. `ArrivalFixtures`: `arrivalSetup(main, …stores)`, `mainItem()` (an item made from a main-store variant, the seed's way), `arrives()`, `arrivesAgain()`, `gtin(n)` (a real GTIN-13), `arrivalMark()`, `arrivalOpen()`; a test class that uses it puts the settings back (`arrivalTearDown()`, or its own restore) |
| `migrations/0028_arrival_site_state.sql`, `src/Mapping/SiteState.php`, the state in `ListingIngestService` (`ingest()`, `stateOnly()`), `bin/import_listings.php --state-only`, `BulkDecisions::seedCheck()`, the evidence and the snapshot of `ArrivalCheck`, `Queries::newVariantRows()` | the check on arrival, build 2a: the website state (M66, U146). Whether a variant is on sale on its website and whether it is a page heading: eight columns of `listing_profile` (the raw inputs and ONE date), in neither hash and not in the identity. `SiteState` is the one reader and is pure but for two reads: `fromExport()` / `parse()` (what a caller of the intake supplies; lenient: a wrong type is ignored and counted), `read()` (the stored columns, then the features, then a suggestion's evidence; none: not known), `against()` (the one thing asked of the features and the evidence BESIDE a stored state: what they say against the variant, a heading or a status that is not Published; the seed and New Variants ask it, so a stored state never makes them less strict than they were: the review of build 2a, F1), `notOnSale()`, `tooOld()` / `doubt()` (why a state cannot be relied on: `not_known`, `too_old` by the setting `mapping.arrival_state_max_days`), `heading()` (asks `Normalizer::normalize()` with the stored inputs and `publishedSiblings()`; null when an input is missing). "Not known" is never read as "on sale" or as "not a heading": write new readers through `SiteState`, never `features.variant_status` by hand. The intake writes a supplied state in the statement of whichever branch a profile takes (the listing's optional `website`, attached after both hashes); `stateOnly()` writes the eight columns and nothing else where the line's `profile_hash` is the stored one, and nothing at all without `--apply`. `bin/import_listings.php` reads its command line whole (`Cli::main(..., strict: true)`): write values with `=`. The seed skips `state_not_known` (a rule reversed on purpose: before, a state known from nowhere skipped nothing) |
| `tests/Unit/SiteStateTest.php`, `tests/Integration/Migration0028Test.php` (and additions to `ListingIngestTest`, `ImportToolsTest`, `BulkDecisionsTest`, `ArrivalCheckTest`, `NewVariantsScreenTest`, `BulkScreensTest`, `WordsTest`, `UiReviewFlowTest`; `MappingTestCase::siteState()`) | the lenient parse, the readers' order, the age, the heading against the Normalizer over every combination of its inputs and "not known" for each missing one; the migration (one copy, the columns exactly, the old code's statements on the new schema); the state in the three branches of the intake with its date, both hashes pinned with and without `website`, the queue rules; the state-only load through the tool (every table's checksum after a dry run; nothing but the state after an apply; lines that differ, unknown variants; unreadable command lines); the seed's new skips and the reversed rule; the evidence and the moved state of the check; the rows of New Variants. **A test profile has NO state unless the test gives it one**: `self::siteState($listingId, [column => value])` stores one as the state-only load does (on sale, a product of its own, as of now, unless told otherwise); `BulkDecisionsTest::withProfile()` and `NewVariantsScreenTest::found()` do it for an ordinary variant, and take `false` / `'site' => false` for "nothing is known". A bulk "create as new" of a row with no state is skipped (`state_not_known`) |
| `migrations/0029_stock_counts.sql` | Stock › Counts (pack A2a, CT1–CT18): `count_sheet` (a CNT record's header: sheet, reversal, line_reversal; the optional place) and `count_sheet_line` (an item once a sheet: what was held, the quantity counted or NULL, when, by whom, how; what the posting booked; the check of its difference), never deleted; the indexes `stock_balance (warehouse_id, counted_at, sku_id)` and `count_review (status, source, id)` online; the settings `counts.*` with baselines; the CNT rule switched off, its Not OK only recording, as its next version (review of 14 Oct 2026: changed in place, never applied to staging) |
| `src/Counts/` | `CountSheets` (open, add an item, enter quantities, recount, keep a count, post, stop, cancel; the scan box `find()`, the CSV and the upload with its preview; the read side), `CountSheetHandler` (CNT: books a sheet's counted lines through the engine's `count` movements, a line put back as an adjustment, the whole-sheet cancellation's header), `CountPosting::plan()` (what posting would do now: one answer for the page, validate() and post()), `CountTimes` (which lines share a count time; pure), `CountTolerance` (which differences are checked, the second person; pure), `CountReviews` (the differences to check: the list, the badge, accept, reject), `CountPlan` (the figures and "Next to count"), `CountInvariants` (C1–C5). The engine (`Movements`, `Stock`) is not changed by this pack: a count books only through `Movements::bookForDocument` |
| `src/Ui/Controller/CountsController.php`, views `stock_counts`, `stock_count_sheets`, `stock_count_reviews`, `stock_count`, `stock_count_before` | Stock › Counts: three segments (Next to count, Count sheets, Differences), a sheet's page and "Before you make it final". A quantity is saved by Enter in its box: the page's form, of which only the boxes changed on it (each carries `was_<line>`) are kept; no script talks to the network. Every statement of the lists was checked with EXPLAIN on a filled schema (CT13, `runs/a2_explain.txt`): check a new one the same way |
| `tests/Unit/{CountRulesTest,CountWordsTest}.php`, `tests/Integration/Migration0029Test.php`, `tests/Integration/Counts/`, `tests/Integration/UiKernel/CountsScreensTest.php` (and `UiSecurityTest` in slot `ui`) | the rules, the words, the migration, the service against the real engine (`CountsTestCase` pins the clock and puts settings and the CNT rule back), the nightly checks damaged one by one, the screens through the real kernel |
| `migrations/0033_sales_dispatch_views.sql` (pack D; the integrator may renumber it) | Stock › Sales (PD1-PD14): five settings (`sales.page_size`, `sales.default_days`, `sales.late_hours`, `sales.csv_max_rows`, `sales.scan_max_rows`) with their baselines, and four online indexes: `reservation (channel_id, status, origin, created_at, id)`, `reservation_unit (channel_id, state, reservation_id, unit_id)` and `(channel_id, state, dispatched_at, reservation_id)`, `stock_ledger (channel_id, movement_type, id)`; no data or column changes |
| `src/Ui/SalesViews.php`, `src/Ui/Controller/{SalesController,DispatchController,SalesReturnsController}.php`, views `sales_orders`, `sales_order` (+ `sales_order_bar`), `sales_dispatch`, `sales_returns` (their layout: W10, below) | Stock › Sales, read only (GET routes only, `sales.view`; `CW\Reservations` stays the only writer): Store orders by store, days (placed, UK days), state and way in, paged by key (`orderIds()`: one range of the placed index per (store, state, way in), merged; the unit states through the unit index with a scan limit, `byUnit()`), its CSV (`exportOrders()`); one order's sold units and each unit's ledger steps (`units()`, `steps()`); Dispatch (`waiting()`, `waitingCounts()`, `late()`, `sent()`, `sentFigures()`, `undone()`, `undoneSince()`, `undoneOrders()`; `since()` = UK midnight and Monday); Returns (`returns()`, `restock()`, `verifyOpen()`) and its CSV. The five settings are read in one statement (`settings()`), a bad stored value reads as the migration's. Check every new statement with EXPLAIN on a filled schema (PD12) before adding it |
| `tests/Integration/UiKernel/SalesScreensTest.php` (and `SectionsTest`, `WordsTest`, `UiTemplatesTest`, the Stock tab lists of `StockScreensTest`, `ReservationsScreenTest`, `StockOpsScreensTest`, `MenusTest`, the GETs of `UiSecurityTest` in slot `ui`) | the screens through the real kernel, every order made by the engine itself: the tab, its segments and who may open them (403 for the matching jobs and admin, 405 for a POST), each state, way in and days, the default days, page size and late hours read from their settings, paging by key and the scan limit, the CSVs, one order's units and steps with their Movements links, Dispatch's figures and four lists, Returns' outcomes (back in stock, back on sale, VERIFY with its recount, not paid, not linked), hostile text, nonsense in the address, the settings' baselines and rules, the indexes and the plan of every statement shape |
| `migrations/0032_supplier_invoices.sql` | pack C (IM7, `docs/decisions.md` PC1-PC17): the credit note kind (SCN), the invoice and return rules (no check after posting, the OK firsts off), the `over_difference` approval, `supplier_invoice` + `sinv_line`, `supplier_return` + `dn_line`, `purchase_doc_posting` (anchor), `invoice_value_event` (value-only changes waiting for IM8), seven settings |
| `migrations/0040_invoice_price_wins.sql` | pack C follow-up (`docs/decisions.md` PC19, the owner's decision of 15 Oct 2026): the switch `invoices.check_price` (off: the invoice's price is the right price, a price difference is information only; the units are checked either way). `InvoiceMath::line()` reads it from the rules; `Settings::UNUSED_WHEN_OFF` greys the two price tolerances on the Settings list while it is off |
| `src/Invoices/` | `SupplierInvoices` (invoices and credit notes: drafts, the quick way from a delivery, deliveries / orders / items / charges / credits, post, accept, the read side: lists, "To match", "Not invoiced yet"), `SupplierInvoiceHandler` (SINV, SCN: problems, posting, value events), `InvoiceMatch` (the 3-way match, stored and refreshed; `lockReceipts`; what each delivery has left to invoice, `storeReceipts`), `InvoiceMath` (pure: tolerances, a line's match, spreading to the penny), `SupplierReturns` + `SupplierReturnHandler` (DN: the return that is our debit note), `InvoiceInvariants` (V1-V7) |
| `src/Ui/Controller/{Invoices,SupplierReturns}Controller.php`, `views/{invoices,invoices_to_match,invoices_not_invoiced,supplier_invoice,supplier_returns,supplier_return}.php` | Purchasing › Invoices (Invoices, To match, Not invoiced yet, Credit notes) and Purchasing › Returns |
| `tests/Integration/Invoices/`, `tests/Integration/UiKernel/InvoiceScreensTest.php`, `Migration0032Test`, `tests/Unit/{InvoiceMath,InvoiceTemplates}Test.php` | the papers on the services (`InvoicesTestCase` extends the receipt test base: `orderedAndDelivered()`, `delivered()`, `invoiceDelivery()`, `postWithTotals()`, `rule()`), the screens, the schema, the arithmetic, the templates |
| **Pack F (go-live, CW side; `docs/decisions.md` PF1-PF14)** | |
| `migrations/0036_golive_queues_alerts.sql` | `relay_line` (one row per relayed ERPNext document line: booked or queued once, PF1), `queue_note` (append-only notes on the queues' rows, PF9), `alert_state` (what was alerted and when, PF10), the settings `alerts.*`, `housekeeping.*`, `relay.*` with their baselines |
| `src/Relay/RelayLines.php`, `src/Relay/RelayIntake.php`, `src/Api/Controller/RelayController.php` | the per-line claim of a store's relayed lines (used by `Movements::record` for goods_in / supplier_return / erp_sale), and `POST /v1/relay/reconciliations` (to the count-review queue) and `POST /v1/relay/modes` (to the policy-review queue, filtered) (PF1-PF3) |
| `src/Queues/{QueueRules,Suspense,Corrections,ModeChanges,Oversells}.php`, `src/Ui/Controller/StoreQueuesController.php`, views `queue_suspense`, `queue_corrections`, `queue_modes`, `queue_oversold`, `queue_filter` | Approvals › From the stores: the four queues and their answers (pick the item and book through `Movements::bookInTransaction`; confirm a correction as an adjustment at its moment; accept a mode change; handle an oversold order, notes) (PF5-PF9) |
| `src/Ops/{Alerts,AlertDispatch,AlertTransport,AlertSender,Housekeeping}.php`, `bin/health_alert.php`, `bin/housekeeping.php` | the alerts to a person (checks, once per window, webhook and e-mail, both empty by default; tests inject a transport and an answer-time probe) and the nightly clean-up (chunked, retention settings; the app login keeps the audit log) (PF10-PF12) |
| `bin/channel_set.php --relay=on\|off\|<grants>` | give or end a store's ERPNext relay (`ChannelAdmin::RELAY_GRANTS`; audited `channel.relay`, PF4) |
| `tests/Integration/{Relay,Queues}/`, `tests/Integration/Ops/{Alerts,Housekeeping}Test.php`, `tests/Integration/ApiKernel/RelayRoutesTest.php`, `tests/Integration/UiKernel/StoreQueuesScreensTest.php`, `tests/Unit/GoLiveQueuesUnitTest.php` | pack F's tests; `QueueListPlansTest` fills a schema and checks every new read's plan (PF13) |
| `migrations/0037_reorder_engine.sql` | Pack G, the reorder engine (PG1-PG16): `reorder_sales_day` (CW's own record of each store's sales by variant and UK day) and `reorder_fold_day`, `reorder_supplier` (spare days), `item_reorder.low_stock_level`, `reorder_line` (the stored list's compact columns, indexes in list order) and `reorder_line_detail` (each whole line as JSON), `reorder_job` (each step's last run), nine settings with their baselines |
| `src/Reorder/{SalesFold,ReorderRefresh,ReorderLines,ReorderJobs,LowStockLevels}.php`, `bin/reorder_refresh.php` | the fold of the stock ledger into the own record by UK day; the list worked out in chunks into the stored list (changed lines only, `read_at` keeps the later read, never deletes); the reader of the list's pages and download; the schedule (fold daily, demand once a UK day from `reorder.demand_hour`, list every `reorder.refresh_minutes`; cron every 5 minutes); the low-stock click (safety stock or each website's own, skip-and-list, feed rows last) |
| `src/Ui/Controller/ReorderEngineController.php`, views `reorder_suppliers`, `reorder_low_stock` | Purchasing › Reorder › Suppliers (spare days) and Low-stock warnings, and "Work out the list again now" |
| `tests/Unit/ReorderEngineUnitTest.php`, `tests/Integration/Migration0037Test.php`, `tests/Integration/Reorder/{ReorderEngine,SalesFold,LowStockLevels,ReorderJobs,ReorderToReceipt}Test.php`, `tests/Integration/UiKernel/ReorderEngineScreensTest.php` | worked examples and the safety stock, the own record by UK day and the demand's split, the stored list and its refresh, the low-stock figure on each variant, the schedule, packs to single items on the shelf, the screens, roles and CSRF |
| <!-- Pack H (0038) --> `src/Handovers/` | `Handovers` (hand-overs, TRD: drafts, lines with a price defaulting to the customer's last, add by barcode / CW number / words, post, stop, cancel, copy, read side, `invoice()` with the company-details gate), `HandoverHandler` (TRD: validate, size, post: the sums, snapshots, remembered prices, the customer's entry, then `trade_sale` through `Movements::bookForDocument`; reverse), `HandoverMath` (the invoice's sums; pure), `Counterparties` (the customers, their remembered prices, the CSV of old trade-invoice prices with skipped rows), `CounterpartyAccounts` (what each customer owes: payments received and their reversal), `HandoverPdf` (the invoice), `HandoverInvariants` (H1-H5). `docs/decisions.md` PH1-PH20 |
| `src/Duty/DutyRegister.php`, `src/Ui/Controller/{Handovers,Duty}Controller.php`, views `handovers`, `handover`, `handover_fields`, `handover_customers`, `handover_customer`, `handover_customer_fields`, `handover_balances`, `duty_register` | the duty register read from the receipts (no table) with the unstamped stock and its alarm; Stock > Hand-overs (Hand-overs, Customers, Balances) and Purchasing > Goods In > Duty register |
| `tests/Unit/HandoverUnitTest.php`, `tests/Integration/Handovers/`, `tests/Integration/Duty/DutyRegisterTest.php`, `tests/Integration/UiKernel/HandoverScreensTest.php` | pack H's tests: `HandoversTestCase` (on `StockOpsTestCase`) adds the services, settings put back in tearDown, `customer()`, `draftTo()`, `postedTo()` and `company()` (saved by a reviewer, confirmed or not: TestDb::clean empties `company_profile`, so a hand-over needs a VAT code on itself, its customer or the company); the duty register test builds real receipts on `ReceivingTestCase`; `tests/Support/HookedStatement` puts another session's write or a deadlock between a service's read and its write (on an extra `TestDb::connect()` connection only) <!-- end of pack H --> |
| <!-- Pack J (0041) --> `migrations/0041_incoming_stock.sql` | pack J (`docs/decisions.md` PJ1-PJ16): `stock_balance.incoming` and the ledger bucket `incoming` (both tables copied ONCE, ALGORITHM=COPY, LOCK=SHARED: about 40 microseconds a ledger row, PJ1), the invoice's way (`receive_mode`) and time (`submit_*`), `sinv_line.stamp_answer`, `invoice_arrival`, `goods_receipt_invoice`, `supplier_arrival_pref`, three settings (`arrivals.*`) with their baselines |
| `src/Arrivals/`, `bin/submit_invoices.php` | `ArrivalBooking` (what the invoice's and the receipt's postings and reversals write: the arrival rows and the `incoming` / `arrive` lines, inside those postings), `Arrivals` (a supplier's choices, Goods In › Arriving, "Receive", what a receipt did not bring and its claim, "book as received"), `InvoiceSchedule` (the timed postings; cron every minute), `ArrivalInvariants` (J1-J4, in `Invariants::check`), `UkTime` (a UK time typed: one moment, two in the hour the clocks go back, none in the hour they go forward) |
| `src/Ui/Controller/ArrivalsController.php`, views `arrivals`, `invoices_timed` (and boxes on `supplier_invoice`, `receipt`, `supplier`, `item`) | Purchasing › Goods In › Arriving, Purchasing › Invoices › Timed, the claim POST, the supplier's "Goods on their way" |
| `tests/Integration/Arrivals/` (`ArrivalsTestCase` on `InvoicesTestCase`: `invoiceOfOrder()`, `incoming()`, `arrivalRows()`, `job()`; `ArrivalsRaceTest` with `arrival_worker.php`, `ArrivalsReviewTest`: the Codex review's findings, with `HookedStatement`), `tests/Integration/Stock/IncomingStockTest.php`, `tests/Integration/UiKernel/ArrivalScreensTest.php`, `Migration0041Test` (and additions to `SectionsTest`, `MenusTest`, `ReceivingScreensTest`, `InvoiceScreensTest`, `SupplierInvoicesTest`, `WordsTest`, `DeployTest`) | pack J's tests <!-- end of pack J --> |

Document and file tests notes:
- `TestDb::clean()` keeps the seeded `reason_code` and `document_type` rows (a test that changes one restores it) and sets
  every `number_series` back to 0 (pad 6) instead of deleting it.
- Since 0019 `TestDb::clean()` also keeps 0019's `config_change` baselines (and deletes every other version), and deletes any
  `reason_code` without a baseline (one a test added, even if it died before its tearDown). A test that changes a setting, a
  document rule or a seeded warehouse through a service restores the row in tearDown (the history goes with `clean()`).
  `ConfigInvariants` is not in `Invariants::check()` (asserted after every stock test): a test that wants K1–K4 calls
  `ConfigInvariants::check()` itself. `TestDb::clean()` keeps every version a migration wrote (`actor = 'system:migrate'`: 0019's
  baselines and the version 2 of the order screens' reasons), not only the baselines.
- Staff set-up tests (`tests/Integration/Staff/StaffSetUpTest.php`): a sheet's code works once and the replay guard (`totp_last_step`)
  refuses the same 30 seconds twice, so a test clears `totp_last_step` before the next step (`next()`, as `signIn()` does). The
  throttle (10 failures per account in 15 minutes) is moved out of the way by dating the account's `login_attempt` rows a day back
  when a test tries many wrong answers on purpose. Loosening an approval rule needs a Reviewer: a test switches a rule off as a
  reviewer (`staffUser('reviewer')`) or as a server tool (`Caller::system(...)`), never as an admin.
- Composer: `bacon/bacon-qr-code` ^3.1 (with `dasprid/enum`; BSD-2-Clause) draws the sign-up QR code; only its encoder is used
  (no gd, no imagick: the page draws the matrix as HTML, Y21).
- A test that books stock with `Movements::bookForDocument` / `reverseDocument` directly must give its document ids real
  posted rows (`FixtureDocuments::posted($db, $id, 'ADJ', $no[, $reversesId])`, numbers 1, 2, ... per type): every
  `StockTestCase` asserts `Invariants::check`, which now includes the document checks D1–D7.
- Staff created for tests that go through `StaffAdmin` with a staff caller use `@test.example` addresses
  (`KernelUiTestCase::uiUser`): an address under `.invalid` is a placeholder account, which a screen never switches on or
  gives a role (I35).
- File store tests use a temporary root (`sys_get_temp_dir()`), never a directory inside the repo (refused) and never
  `/srv/cw-docs`; the screens find it through `CW_FILE_STORE_DIR` (`putenv` in the test), the CLI tools through the
  process environment.
- `*.csv` is git-ignored (`.gitignore`): tests write their CSV (and gzip, jsonl.gz) fixtures to temporary files
  (`sys_get_temp_dir()`), never into the repo (`CsvReaderTest`, `ErpSupplierImportTest`).
- `TestDb::SEED_TABLES` also keeps `app_setting` and `vat_code` (0009): a test that changes a setting does it with the admin
  connection and restores it (`SettingsTest` saves and restores every row; the app login cannot write them).
- Item cards (0016): write them through `ItemCards::save()` / `confirm()` as a person holding catalogue.edit
  (`CatalogueTestCase::editor()`; mapping_lead, stock_controller, purchasing_manager), never with SQL: the invariants after every
  stock-derived test include IC1–IC3, and a card written by hand has no history row (IC1). A test that forges one on purpose puts it
  back before it ends (`ItemCardsTest::testTheInvariantsFindACardChangedOutsideCw`). A `sku_barcode` row may still be inserted by
  hand, but a barcode with an open `barcode_review` must then be unusable (IC3).
- `UiResponse::form()` reads a checked radio whose value is `""` as `on` (a browser sends `""`): the item card form's "not known yet"
  answers; `ItemCardScreensTest::cardForm()` sets them back to `""`.
- A confirmed card keeps blocking after an edit (I113): a test that corrects a blocked card must confirm it again before it expects
  the item to be suggested, ordered or approved (`ReorderItemCardTest`). Two private steps are driven by reflection on purpose, to make
  a race deterministic without a hook in the code: `BarcodeSync::writeLocked` with a stale chunk state, `ItemCardCsv::write` with a card
  changed between the check and the save.
- Listing barcodes stored through `listing_profile.barcodes` (a JSON column) come back as integers or strings: MySQL keeps no float for
  `5012345678900.0`, so a "decimal number" code is tested on `BarcodeSync::keys()` directly.
- `company_profile` (0013) is **not** a seed table: `TestDb::clean` empties it, so every test starts with no company details
  (`Settings::company()` = empty placeholders, `confirmed` false, `version` 0: the "do not send" banner, as before 0013). A test that
  needs details saves them through `CompanyDetails::save()` / `confirm()` as a reviewer (staff callers only), or inserts a row with the
  admin connection (a `seed` row needs no `saved_by`). The `company.*` settings no longer exist: `Settings::get('company.x')` throws.
- The invariants after every stock-derived test include C1–C4 (`CompanyInvariants`): a row inserted by hand needs what the service
  would have written, or the test ends red: a `seed` needs its `company.change` audit row by `system:migrate` (entity_id `'1'`), a
  `change` its `company.change` row by its `saved_actor`, saved by someone holding reviewer; a test that forges a row on purpose
  deletes it before it ends (`CompanyDetailsTest::testTheAppLoginAddsVersionsButNeverRewritesThemAndAMadeUpOneIsFound`).
- `UiResponse::form($action, true)` also returns the form's textareas (the company form's addresses), as a browser would send them.
- Uploads in screen tests: `KernelBrowser::postMultipart($path, $form, ['file' => ['path' => <local file>, 'name' => <client
  name>]])` builds the `UiRequest` PHP would hand the kernel (optional `size`, `error`: `UPLOAD_ERR_INI_SIZE` with path `''`
  is a file over `upload_max_filesize`); a body over `post_max_size` arrives with no fields at all: `send('POST', $path, [],
  [], ['content-length' => '3145728'])` (413). The evidence upload stores through `CW_FILE_STORE_DIR` (a temp directory); a
  missing directory gives the 503 the staging UI shows until `install_file_store.sh` runs.
- A creating form carries `form_key` (`FormOnce::newKey()`): screen tests post the same form twice and assert one effect.
- `Kernel` refuses any POST that arrives with `UiRequest::maxInputVars()` (PHP's `max_input_vars`, 1,000) fields: 400
  `form_truncated` (PHP silently drops the rest; I73). A big form sizes itself below it (`PurchaseOrdersController::editorFields`);
  `KernelBrowser` builds the request directly, so a test simulates truncation by posting that many fields.
- `markSent` refuses while `sendWarnings()` lists anything (a test schema has no confirmed company details): service tests pass
  `$acknowledged = true`, screen tests post `send_anyway=1` (I86). The PO editor approves through its own form
  (`action=approve` posted to `/lines`), not `/approve` (I87).
- `KernelUiTestCase::kernel()` registers the production handlers (`DocumentHandlers::all`: PO since the I-2 pos task; GRN; the stock
  records SIN, SOUT, ADJ, TRF, REL since pack A1) with the test-only ADJ fixture in place of the real ADJ (`handlers()`; a test of the stock
  records overrides it to return `DocumentHandlers::all($db)`); `DocumentTestCase` still registers ADJ only (so `type_not_built` is tested with GRN there). A test that
  needs another type's row changed (`reject_action = 'record'` on ADJ in `ReviewRulesTest`) changes it with the admin
  connection and restores it (`document_type` is a seed table).
- **The staging box has a file store now** (`/srv/cw-docs`, named by app.env `file_store_dir`; observed 2 Oct 2026): a screen
  test that stores files (the PO "Mark as sent", evidence uploads) MUST point `CW_FILE_STORE_DIR` at a temporary directory
  (`putenv` in setUp, restored in tearDown), or it writes into the real store, whose shards are append-only. Service tests
  build `PurchaseOrders` without a file store (`$files` null: the PDF is not archived).
- PO tests (`tests/Integration/PurchaseOrders/PurchaseOrderTestCase`): suppliers made active by a second person through
  `SupplierTestCase`, `approvedPo()`, `draftPo()`; receipts are applied inside `self::$db->transaction(...)` (they refuse to run
  outside one). Lines files and open-PO CSVs are written to temporary directories (`*.csv` is git-ignored).
- Pack G: the list's pages and download read the STORED list (`reorder_line`), so a test that changes stock, orders or settings
  behind the services' back calls `ReorderFixtures::refreshLines()` before it looks (`listScenario()` ends with one); the services
  that change a line (drafts, item / brand / supplier settings, the low-stock click) refresh their own items. `SalesFold` and
  `ReorderJobs` take a clock: the own-record tests move ledger rows to chosen UK days with an UPDATE of `created_at` (admin login).
- Reorder tests (`tests/Integration/Reorder/ReorderFixtures`, used by `ReorderTestCase` and the screen tests): sales history is
  written straight into the tables (`history()`: one loaded batch and its rows) or as export files in a temporary directory
  (`exportFiles()`: gzip CSV + manifest, as the export tool writes them); `demand_anomaly` is NOT a seed table (the
  migration's 14–22 Sep row is gone after `TestDb::clean`): a test that needs it calls `stockpiling()`; settings changed with
  `setting()` are restored in tearDown. MySQL returns JSON objects in its own key order: compare decoded `detail` objects
  with `assertEquals`, not `assertSame`.
- `SalesExportToolTest` creates `cw_test_<slot>_site` (the live tables' columns and index names, filler rows outside the
  window and `ANALYZE TABLE` so that the optimizer reads by index as on live) and runs the tool as a subprocess with
  `CW_EXPORT_DB_*` and `CW_SALES_EXPORT_ROOT` set to a temporary directory; it never connects to a real site.
- Stock record tests (`tests/Integration/StockOps/StockOpsTestCase`): warehouses and places are inserted for the test (TestDb::clean removes
  them), a kind's rules (`rule()`) and a reason's rules (`reasonRule()`) are changed with the admin connection and put back in tearDown (call it
  BEFORE a service changes the row: it keeps the row as it was); the file store is a temporary directory. ADJ keeps its "stock put back without a
  supplier document" OK first (10 units a person a day), so a test that adds more on one day gets a record waiting for an OK.
- Composer: `openspout/openspout` ^4.32 (v4.32.0; needs ext-dom, fileinfo, filter, libxml, xmlreader, zip — all on staging —
  and no gd) is in `require` (I58).
- Composer: `setasign/fpdf` is in `require` (install_cron.sh runs `composer --no-dev`). It is pinned to 1.8.2 because
  every later release declares `ext-gd`, which staging lacks (I24): `composer require setasign/fpdf:^1.9` once
  `php8.3-gd` is installed. Change dependencies with `composer require` in a slot (`scripts/remote.sh <slot> 'COMPOSER_ALLOW_SUPERUSER=1
  composer require ...'`) and copy `composer.json` and `composer.lock` back with rsync: a hand-edited `composer.json`
  makes remote.sh's `composer install` refuse ("not present in the lock file").
- Receiving tests (`tests/Integration/Receiving/ReceivingTestCase`): the file store is a temporary directory (never `/srv/cw-docs`);
  `receiving.unstamped_refusal_from` is set a year ahead in setUp and restored in tearDown, so the duty tests do not change meaning
  when 1 Jan 2027 passes (a test of the refusal sets it to yesterday with `setting()`, which also rebuilds the services: `Settings`
  reads its rows once per instance). Posting needs the invoice copy and the bench check: `ready()` attaches a PDF and checks every
  line (stamped, digital); `bench()` merges a test's findings over that default. Duty-liable lines need a stamp check, so a test that
  is not about duty gives its items a coil card (`dry()`). The screen test pins the date and the file store the same way
  (`CW_FILE_STORE_DIR`). The race worker `grn_worker.php` runs one operation per process (post, create, create_once, close_po).
- A test that books a receipt's PO receipts directly (`PurchaseOrders::applyReceipt`) is fine on a PO line no receipt line names:
  G7 checks only the PO lines that receipts receive.
- Supplier invoice and return tests (`tests/Integration/Invoices/InvoicesTestCase`, pack C): built on the receipt test base, so a
  delivery is posted in one call (`orderedAndDelivered()`: an approved order and its delivery; `delivered()`: a delivery of given lines).
  After every test the invariants run, V4 among them: every posted invoice's stored match is worked out again, so a code path that
  changes what a match reads and forgets `InvoiceMatch::refresh` fails the test that takes it. A test that changes a tolerance uses
  `setting()` (the services are rebuilt; the match reads the settings on every call). Reversing a return of more than 10 units waits for
  a reviewer's OK (I32): the tests reverse small ones.


### Pack B: Item Management (items by hand, families, multipacks, repack; `docs/decisions.md` PB1-PB17)

| Path | What |
|---|---|
| `migrations/0031_items_families_repack.sql` | `item_family`, `item_family_member`, `item_pack`, `item_by_hand`, `item_name_guard`, `repack`; document type RPK and its series; four settings with baselines; `ix_channel_listing_units` (online) |
| `src/Items/HandMade.php` | an item made by hand (one transaction: checks, `DecisionService::mintByHand`, barcode, family, card), the check afterwards |
| `src/Items/Families.php` | families: create, rename, switch, one item in / out / moved, a pasted list in and ticked items out with the skip list |
| `src/Items/Packs.php` | pack items (N x a single), their flags beside the pack links, the owner's Q3 rule (`items.pack_suggest_single_sold`) |
| `src/Items/Repacks.php`, `RepackHandler.php` | Repack records: book in one step, the RPK handler (two lines, `adjustment` rows, the carried cost, never below zero for a protected item) |
| `src/Items/ItemsInvariants.php` | B1-B3, run by `Invariants::check` |
| `src/Ui/Controller/{HandMade,Families,Packs,Repack}Controller.php` | Products › Add Item, Families, Multipacks (Pack items, Pack links); Stock › Repack |

- Tests: `tests/Integration/Items/` (services against the real document base; `RepackTest` and `PackLinksUnchangedTest` extend
  `StockOpsTestCase`; `ItemsRaceTest` races two `items_worker.php` processes), `tests/Integration/UiKernel/ItemManagementScreensTest.php` (the screens as `cw_app`, who may, the CSRF token on
  every POST), `tests/Unit/ItemManagementUnitTest.php` (templates, words, permissions, tabs, settings). A test that changes one of the four
  settings puts its VALUE back (never `updated_actor`).


### Pack PO: "select or add new" on the purchase order, and the PO review fixes (`docs/decisions.md` PO1-PO12)

| Path | What |
|---|---|
| `migrations/0042_po_select_or_add.sql` | `purchase_order.terms_snapshot` (the terms as approved), `goods_receipt.invoice_part` and the UNIQUE key (supplier, invoice key, part) of a live invoice number |
| `src/Ui/Controller/PoAddNew.php` (was `PoSelectOrAddController`), view `po_supplier_needs` | "+ Add new supplier" / "+ Add new item" on the order's one page since PX (the step page and its routes are gone); a supplier not usable yet, in one line |
| `src/PurchaseOrders/PurchaseOrders.php` | + `createWithNewSupplier`, `setNewSupplier`, `addNewItem` (one transaction each), `reopen`; `reverseReceipt` on a closed order; `pdfData` prints the terms as approved |
| `src/PurchaseOrders/PoLinesFile.php` | `PRECEDENCE`: a row's most precise identifier names its line, the others are resolved within it |
| `src/Reorder/DraftPos.php`, `ReorderController` | a pick carries the supplier item and pack the list showed; a changed one is skipped (`why` changed, `?changed=` on the redirect) |
| `src/Receiving/GoodsReceipts.php` (`invoicePart`), `ReceiptPlan`, view `receipt_split` | one supplier invoice for several deliveries of one order (`setInvoice` `invoice_split`) |

- Tests: `tests/Integration/PurchaseOrders/{PoSelectOrAddTest,PurchaseOrderReviewFixesTest}.php`, `tests/Integration/Receiving/
  ClosedOrderAndSplitInvoiceTest.php`, `tests/Integration/Reorder/ReorderDraftAsShownTest.php`, `tests/Integration/UiKernel/
  PurchaseOrderFixesScreensTest.php` (every new POST: its CSRF token and its route's permission), `Migration0042Test`.
  A screen test that changes the PO rule (`document_type`, a seed table) puts its row back in tearDown. (`PoSelectOrAddScreensTest` and the
  supplier list's search box went with PO on one page, below.)


### PO on one page: the order's single view (`docs/decisions.md` PX1-PX10)

| Path | What |
|---|---|
| `src/Ui/Controller/PurchaseOrdersController.php` | `newPage` (`GET /ui/purchasing/orders/new`, no draft), `create` (`POST /ui/purchasing/orders`: FormOnce; the draft and the form applied in one transaction, rolled back when nothing is kept), `lines` (a draft's one form; `new_supplier` / `new_item` also FormOnce), `apply`, `asked`, `oneData`, `products` (`GET /ui/purchasing/orders/products`, the product box's choices) |
| `src/Ui/Controller/PoAddNew.php` | the "+ Add new" small forms' fields (`new_supplier_*`, `item_*`) and their refusals in words |
| `src/PurchaseOrders/PurchaseOrders.php` | `newSupplier` (the supplier alone, before the order exists), `setNewSupplier` (+ the details and the charge typed with it) |
| views `purchase_order_edit` (the one page: the board of products, "+ Add product" as its last row, the summary card), `po_products` (fragment) | |
| `public/ui/assets/app.js` | `combo(input, list, cfg)`: SM11's dropdown as one engine for Simple matching's cells, the supplier box and the product box; the "+ Add new" last line, `openPanel`, the folds `details[data-po-panel]` |
| `src/Ui/Words.php` | `PO_ONE`, `PO_ADD`, `askToAdd()` |

- Tests: `tests/Integration/UiKernel/PoOnePageScreensTest.php` (the page, the draft rule, both "+ Add new", who sees what, CSRF on every POST,
  without the script, the choices fragment), `PoSelectOrAddTest` (the services), `UiSecurityTest::testThePurchaseOrdersOnePageOverHttp` (slot ui),
  `UiUnitTest::testOneDropdownForTheMatchingCellsTheSupplierAndTheProduct` (the JS and CSS pins), `WordsTest::testThePurchaseOrderPageSaysAddNewAndWhoToAsk`.
  The new page's form is `$r->form('/ui/purchasing/orders')` (`csrf`, `form_key` first); a draft's is still `$r->form('/lines')` (`csrf`, `version`,
  `line_count`, `lines_editable` first). The page draws no lines-file form while the order fits it: a test posts that route with the page's
  `csrf` and `version`. A draft's "Cancel draft" (PX11) is `$r->form('/cancel')`: its reason and note sit in the summary card with
  `form="po-cancel"`, its token and version in the form `po-cancel` after the order's form. The dropdowns' behaviour (a choice kept as itself, nothing marked after new words, the choice kept after a
  refusal) is pinned by strings in `UiUnitTest`; the repo has no JS runner, and the node harness of the Codex review (a minimal DOM, app.js's
  own code) lives outside it (`/root/cw_work/runs/poone_js_harness/`, run on the test machine).


### The supplier invoice on one page, and the shared document pieces (`docs/decisions.md` PV1-PV17)

| Path | What |
|---|---|
| `src/Ui/Controller/InvoiceOnePage.php` | `newPage` (`GET /ui/purchasing/invoices/new`, nothing written), `create` (`POST /ui/purchasing/invoices` for an invoice: FormOnce, the draft and the form applied in one transaction), `lines` (an invoice draft's `POST {id}/lines`: the one form), `makeFinal` ("Save and make final": after the save commits, `SupplierInvoices::submit` as pack C/J post, PV16), `products` (`GET /ui/purchasing/invoices/products`, the item box's choices: the order page's `po_products` fragment), `editPage`, `sources` ("From"), `linesFit` (the field budget from `max_input_vars`, PV17) |
| `src/Ui/Controller/InvoicesController.php` | the routes; an invoice draft goes to `InvoiceOnePage::editPage` for anyone allowed to post it (DA1); the saved document's `party`, `docFacts`, `totalRows`; the list's due date and balance |
| `src/Invoices/SupplierInvoices.php` | header `due_date` (0052), `addItem(..., $supplierItemId, $unitsPerPack)`, `creditedOn()` |
| `migrations/0052_invoice_due_date.sql` | `supplier_invoice.due_date` (DATE NULL, INSTANT) |
| views `invoice_edit` (the one page), `invoices`, `supplier_invoice`, `purchase_orders`, `purchase_order`, `purchase_order_edit` | the lists, the new/edit pages and the saved documents in the shared look |
| `public/ui/assets/app.js` | `ALSO` (the invoice's item box: the same fragment from its own route), `select[data-pi-from]` (keeps the chosen supplier's deliveries and orders), `input[data-pi-due]` (the due date from the terms); the supplier and item boxes are the order page's (no new `combo()`) |

**The shared document pieces** (for the order, the supplier invoice and, later, the sales invoice; CSS in `app.css`'s "pi-one-page" block):

| Piece | Class / partial | Notes |
|---|---|---|
| Header grid | `.doc-grid` (on a `fieldset`; in `form.po-editor` too) | two columns, one under 640 px; `.doc-wide` spans both; `.doc-field` + `.doc-pair` = a select and its button |
| Lines table | `table.stack.list.board.doc-lines` | headings in `thead`; numbers `.num`; `.o-sub` the line under a cell; the last row `tr.grp-add` adds a line |
| Under the lines | `.doc-foot` | notes/files left (`.doc-notes`), totals right |
| Totals block | partial `doc_totals` (`label`, `rows`: label + value, `grand`, or `input` name/id/value) → `section.doc-totals` | right-aligned, `max-width` 24rem; inside the order's summary it is a `div.doc-totals` |
| Action bar (bottom) | partial `doc_bar` (`back`, `buttons`: value, label, primary, optional `name`; optional `note` + `noteData`: a short line of what is left, GV2) → `div.doc-bar` | sticky at the bottom of its form; on a phone it replaces the tab bar; "Leave without saving" first, the primary button last |
| Status pill | `.chip` via `$chip` / `$stateChip` | the one status-to-colour mapping (`Ui\Html::chip`) |
| Clean list | `table.stack.list.doc-list` with `a.row-link` in the number's cell | the whole row opens the document; in a card the number and pill come first |
| Document view | `article.doc-view` + partial `doc_party` (`party`: label, name, href, lines; `facts`: label, value, href) → `.doc-meta` | the other party's block beside the facts |
| Document actions (top) | `div.doc-actions` with buttons, links, inline forms and `details.doc-act` (summary as a button, `.doc-act-panel` under the bar) | an open step takes its own row under the bar |
| Words | `Words::DOC`, `Words::DOC_LIST` | "Leave without saving", Sub total, Total, Balance; the list's columns and filter |

- Tests: `tests/Integration/UiKernel/InvoiceOnePageScreensTest.php`, `tests/Integration/Invoices/InvoiceOnePageServiceTest.php`,
  `tests/Integration/Invoices/Migration0052Test.php`, `UiUnitTest::testTheInvoicePageUsesTheOrdersDropdownsAndTheSharedLayout` (the JS and CSS
  pins), `WordsTest::testTheInvoicePageSaysWhatTheOrdersPageSays`. An invoice draft's form is `$r->form('/ui/purchasing/invoices/{id}/lines')`
  (`csrf`, `version`, `line_count`, `form_key` first; "make final" is `action=post`); the new page's is `$r->form('/ui/purchasing/invoices')`
  (`csrf`, `form_key` first). Pass `true` as `form()`'s second argument to get the note (a text area).
- The page's JavaScript was driven in node with a minimal DOM (`/root/cw_work/runs/pione_js_harness/`, outside the repo: copy it into the
  worktree for a run through the slot runner, `/root/poone_js/node` on cw-test, and remove it); the repo pins it by strings in `UiUnitTest`.

**The approved design's shared classes** (`docs/decisions.md` PV18-PV20; CSS in `app.css`'s "pi-design" block, CW tokens only; the sales
invoice reuses them):

| Piece | Class / partial | Notes |
|---|---|---|
| Board group | `div.grp-block.doc-group.<tone>` > `h3.grp-title` (`button.grp-toggle` + `span.grp-count`) | the tone class (`needs`, `waiting`, `done`, `info`, `review`, `off`) colours the heading; it folds by `aria-controls` (app.js) |
| Board card | `div.table-wrap.doc-board` (id = the toggle's `aria-controls`) > `table.stack.list.board.doc-list` | white card, 6 px left edge in the group's `--t-fill`; last row `tr.grp-add` with `a.add-item` ("+ New ...") |
| Status cell | `td.c-status.doc-st.<tone>` | filled with the status colour, white words, centred, about 160 px; a pill-like block on a phone |
| Received meter | `span.doc-meter` > `progress` + the "160 / 240" words (`DOC_LIST received_of`) | green bar |
| Soft tag | `span.tag.ok` or `span.tag.warn` (board) or `span.tag.band.<tone>` (beside a title) | the match, the reviewer check |
| Passed date | `td.late` | red, semi-bold: due passed with a balance left |
| Toolbar Show menu | `select[name=show]` in `.tb-state` | orders: '' / `all` / `closed`; invoices: '' / `all` / `cancelled` |
| Status block | `div.doc-head` around `$head`; the chip in the `h1` (invoice) or `.ph-meta` (order) | 8 px corners, 32 px high |
| Action bar | `div.doc-actions` > `details.more` (`summary` "More", `div.more-menu`: the one More, DS4) + the next step (`.primary`) | the order's `po_action`, the invoice's `si_action` partial draw one action in the bar or the menu; `PurchaseOrdersController::actions()` picks the order's next step |
| Progress strip | `section.doc-progress` > `div.doc-step` (`p.doc-step-label`, `p.doc-step-big`, `progress.done` / `progress.review`) | four columns, two on a phone |
| Differences panel | `section.doc-diff#match` > `div.doc-diff-head` (h2 + total) + `table.stack.doc-diff-lines` with `td.diff` | amber left edge; cells that differ tinted amber |
| Large balance | `doc_party`'s `big` (label, value) → `div.doc-big` and `div.doc-meta.with-big` | right of the supplier's block; under it on a phone |
| Links in the facts | `doc_party`'s fact `links` (list of label + href) | "For PO-12 · GRN-4" |
| Soft button | `.btn.soft` | accent-soft fill ("Fill the lines") |
| Drop area | `.doc-drop` on the attach form or field | dashed box; a plain file input |
| Due hint | `span.hint[data-pi-due-hint][data-words]` in the due date's label | app.js fills `%s` with the chosen supplier's terms; hidden without terms |
| Phone lines | `table.stack.doc-lines` under 640 px | Qty, Price, Amount side by side (3 columns); the bar's two buttons equal |

- Words: `Words::ORDERS` (`group_*`, `show_*`, `add_row`), `Words::INVOICES` (`group_*`, `tag_*`, `show_*`, `needs_look`), `Words::DOC`
  (the strip and the panel), `Words::DOC_LIST` (the board's columns), `INVOICE_KIND` (`group_one`, `group_many`, `col`), `PI_ONE terms_hint`.
- Migration `0053_po_board_recent_days.sql`: the setting `po.board_recent_days` (14).
- The differences panel takes every figure from `InvoiceMatch::compute()` (its lines carry `po_key`, the order line priced from) plus one
  batched read of the ordered units (PV24, PV25); the order's "still to come" is `PurchaseOrdersController::toCome($lines)`.
- "Save and make final" posts the version its save left (FormOnce's stored `version` on a new invoice; PV21).
- `$head(..., side: ...)` (PV27): the head's right holds a saved document's action bar (`po_bar`, `si_bar`) instead of the create button;
  `side: ''` shows nothing (the new invoice page). CSS: `.doc-head .page-head`, `.ph-actions > .doc-actions`.
- The order's strip words: `progress()`'s `received_line` / `invoiced_line` (PV28). "From": `InvoiceOnePage::sources($ctx, $supplier, $draftId)`
  (PV30). The item box's order: `PurchaseOrders::resolve()` and `Queries::searchSkus(..., beginsFirst: true)` (PV31).
- Tests: `UiUnitTest::testTheBoardsAndTheDocumentsFollowTheApprovedDesign` (CSS pins; the shared pieces close every tag), the three
  `InvoiceOnePageScreensTest` screen tests named in PV20, `Migration0053Test`.


### One tabs, buttons and status parts for every page (`docs/decisions.md` DS1-DS6)

The parts board (`TP_Parts`) as shared classes in `public/ui/assets/app.css` (sections 5, 7 and 9). A new page uses these and nothing else:

| Part | Markup | Notes |
|---|---|---|
| Button | `.btn` + at most one of `.primary` (main, ONE per page or per form), `.soft` (helper on a field), `.ghost` (Leave, Change, Clear), `.ok` (All fine), `.risky` (only in More or a confirm fold) + at most one of `.sm` / `.lg` | every `<button>` carries `.btn`; a two-line answer holds `span.btn-title` + `span.sub`; disabled = `disabled` / `aria-disabled="true"` with `span.btn-why` beside it |
| More | `details.more` > `summary.btn` + `div.more-menu` (rows: `a.menu-item`, a form's `.btn`, a `details.doc-act` fold) | the page's other "New …" (`views/split.php`), a saved order's or invoice's other steps (`po_bar`, `si_bar`); no script needed; in the flow on a phone |
| Tabs | `nav.tabs[aria-label]` > `a.tab[aria-current="page"]` (+ `span.count`; a `span.tab.soon` not built yet) | only inside a record a mockup draws with tabs (DC28, DC38): `item-tabs` (IT_Item), `record-tabs` (the supplier); no page draws a tab or segment row of its own (a list's choices are its Show row's); app.js fades the side with more |
| Status | `$chip($tone, $words)` / `$stateChip(...)` → `.chip <tone>`; `td.doc-st <tone>` in a board; `span.tag <tone>` for a small fact | tones: `Words::TONES` (grey waiting, blue info, purple review, amber needs, green done, red blocked, navy off) |

- Tests: `UiUnitTest::testTheOneTabsButtonsAndStatusPartsFollowThePartsBoard` (CSS), `UiTemplatesTest::testNoViewUsesARemovedClass` (the
  removed classes: `UiTemplatesTest::REMOVED`), `UiTemplatesTest::testEveryPageHasAtMostOneMainButtonPerForm` (templates) and
  `tests/Support/MainButtons` (every page a kernel test opens, run by `KernelBrowser`: a second main button in one form, or a second main
  link or fold button on a page, fails the test that opened it).

### Stock counts, one way in and one way out (`docs/decisions.md` CV1-CV12)

The approved design (`CT_Board`, `CT_Sheet`, `CT_Final`, `CT_Phone`) on the shared pieces above; only what counting adds is new (CSS: the
"Stock > Counts, one way in and one way out" block of `app.css`).

| Path | What |
|---|---|
| `src/Ui/Controller/CountsController.php` | `index` (the board's groups in `PLAN_GROUPS` order with the plan's figures, the Count menu's `modes`, the open sheets' figure; a refused `open` brings back the ticked items), `lines` (`then=review`, and `next` = "Save and next item"), `page` (the line to count now, the Saved mark by `Html::clock`, `metaLine`, `blind`, `paperOpen`), `before` (each line's state and tone, the `differ` / `same` groups, the strip's `steps`) |
| views `stock_counts` (the board, its `.doc-bar`), `stock_count` (the sheet: `div.doc-head`, `.count-progress`, `.count-scan`, the lines board, `tr.now` + `button.save-next`, the bar with More), `stock_count_before` (`section.doc-progress.count-steps`, the two boards, `form.doc-bar`) | |
| `public/ui/assets/app.js` | `button.grp-toggle[data-folded]` (a group that starts folded: the script folds it), `[data-ticked]` ("N ticked"), the Saved mark found in the box's row |
| `src/Ui/Words.php` | `COUNTS` (the board's bar, the sheet's head, lines and bar, the strip, the groups, the line states), `COUNT_GROUP` (the design's order) |

- Classes: `.count-bar` (a `.doc-bar` holding fields: `.count-field`, `.count-ticked`, More opening upwards: `.doc-bar details.more >
  .more-menu`), `table.count-next` (the board: `.doc-list.picks`), `table.count-sheet` (`input.count-box`, `.save-state.saved`, `tr.now`),
  `table.count-before`; the hidden first button of the quantity form is `button.po-default` (Enter saves).
- Tabs and unsaved values (CV13-CV14): a tab draws its href only when it is not the page shown (`page_frame` reads `Sections::frame`'s
  `here`; a page's own rows their `current`); `tests/Support/CurrentTabs` (run by `KernelBrowser` on every page) fails a current tab that
  links to its own page. A form that keeps typed values carries `data-unsaved` (+ `data-unsaved-text`): app.js then says so, in the page,
  before another form (`data-leaves`) or a link leaves (the link's note: `body[data-unsaved-link]`, a `p.toast.error`), and the same press
  again goes on; a download carries `download`, "Leave without saving" `data-leave` (neither stops).
- Tests: `tests/Integration/UiKernel/CountsScreensTest.php`, `OpFinalScreensTest::testTheCountReviewButtonSavesTheQuantitiesTypedFirst`,
  `UiUnitTest::testTheCountPagesFollowTheApprovedDesign`, `CountWordsTest`. The board's open form is `$r->form('/ui/stock/counts')` (`csrf`,
  `form_key`, `warehouse`, `q`, `n`, `mode`); the sheet's `$r->form('<sheet>/lines')`; "Save and next item" posts `next=<line>`.

### Goods in on one page (`docs/decisions.md` GV1-GV25)

| Path | What |
|---|---|
| `src/Ui/Controller/ReceivingController.php` | `index()` the board (`boardGroups()`, `arriving()`, `screenRow()`'s `board_state`; `SHOWS`, `BOARD`, `BOARD_STATES`); `page()` hands a draft to `onePage()` for every holder of `doc.GRN.post`; `lines()` the one form (`saveAll()` in one transaction: `saveDraft`, `setInvoice`, `bench`, `attach`, add; `bookIn()` after the commit; `stale()`; `answers()` / `drawnAnswers()` / `answersFp()`: a line written only when touched); `pageSize()` (`ONE_FIXED_FIELDS`, `ONE_DESK_FIELDS`, `ONE_BENCH_FIELDS`, from `max_input_vars`); `DUTY_ANSWERS`, `dutyAnswer()`, `lineCheck()` |
| views `receipts` (the board), `receipt_new` (the start page, `GET /ui/receiving/new`, GV13), `receipt_edit` (the one page), `gi_more` (its More), `doc_bar` (`note`, `noteData`), `bench_list` (opens the page) | `receipt_bench` is gone |
| `src/Ui/Words.php` | `GI` (the board and the page), `GI_STATE`, `GI_CHECK`, `GI_DUTY` (+ their `TONE`), `RECEIPT_ERROR` `saved_not_booked*`, `fine_needs_stamp`, `fine_no_stamp`; `NEW receiving` "New delivery" |
| `public/ui/assets/app.css` | block "gi-one-page": `.gi-details` (3 / 2 / 1 columns), `.gi-scan`, `table.gi-lines` (`td.gi-check`, `td.gi-duty` with its select, `.gi-acts`), `tr.gi-panel` (closed; `:target` / `.open`), `.gi-mini`, `.gi-panel-row`, `.gi-prices`, `.gi-foot`, `.gi-thumbs`, `.doc-meter progress.review`, `.doc-bar-note`; phone: `table.stack.gi-lines tr.gi-row` cards with the 6 px edge |
| `public/ui/assets/app.js` | the Goods in block: `a[data-gi-panel]`, `button[data-gi-fine]` (+ `b_<n>_fine`, its reason in `[data-gi-why]`), `select[data-gi-duty]`, `[data-gi-left]`, `#gi-scan`, `form.gi-form[data-max-total]`, `[data-unstamped-only]` in a panel |

- The one form's fields: `csrf`, `version`, `page=one`, `line_count`, `lines_editable`, `from`, `page_count`, `stamp` (desk stamp),
  `bench_was` (checklist stamp . drawn paperwork . note fingerprint), `inv_was` (someone else's invoice fingerprint), `header_present` (the
  keyer); per line `line_<n>_packs|upp|price|po|mode|note` (the keyer's; price, po and mode only with `invoices.view`) and
  `b_<n>_present|was|fine|ok|duty|code|short|over|overok|damaged|wrong|unstamped|action|evidence`; `fine=<n>` (the row's button), `next=1`,
  `action` (`add`, `save`, `post`), `file` + `file_role` (papers), `photo_<n>` (a line's photo, GV16). In a kernel test:
  `$page->form("/ui/receiving/{$id}/lines", true)`; a refused "Book in" lists `ReceivingController::fixes()` in `div.gi-refused ul.gi-fixes`.
- The script says things in the page, never in a browser dialog (GV11): `tell(box, text)` in app.js (a `span.inline-alert[role=alert]`);
  `UiUnitTest::testTheScriptNeverOpensABrowserDialog` fails on any `alert(`, `confirm(` or `prompt(`.
- One save's limits are PHP's own (GV19): `UiRequest::postMaxBytes()` (`post_max_size`), `UiRequest::maxFileUploads()`
  (`max_file_uploads`), `UiRequest::iniBytes()`; never a number in the code. The page's form carries `data-max-total` and `data-max-files`;
  a POST whose body PHP dropped comes back as the page (`ReceivingController::droppedBody()`, sent there by `Kernel::guarded()`), a save at
  `max_file_uploads` files is refused (`too_many_files`). A submit listener that refuses a send calls `ev.preventDefault()`: `sendOnce`
  then leaves the buttons alone.
- A file is a supplier's invoice copy by `FilesController::isInvoiceCopy()` (its kind or any `supplier_invoice` attachment, GV18): use it
  wherever a file is linked to someone without `invoices.view`.
- Everyone on the one page has the keyer's fields since DA1 (`onePage()`'s `$keyer` is true for every holder of `doc.GRN.post`: the
  details, the lines, Add, copy and import, and "they arrived now" when the arrival says an earlier day); the template's other branch is no
  longer drawn. Cancel stays the keyer's (GV17), or, once the keyer cannot receive goods, the holder of `doc.GRN.post` + `doc.PO.post`
  (`GoodsReceipts::mayCancel()`, GV22; the audit's `for_keyer`). A line not on this page is linked `?from=<n>#line-<n>` (GV21).
- A phone (GV23-GV25): the stacked list's `table.stack td { background: none }` wins over a solid status cell, so a card that shows a
  state says it itself (`td.gi-check` is a chip there; the duty select a white field with the answer's colour on its left edge). The
  delivery's "Leave without saving" is in the page head below 700 px (`.crumbs .gi-leave`) and hidden in the bar; `.flow` is hidden below
  700 px on every page.
- Tests: `tests/Integration/UiKernel/GoodsInOnePageScreensTest.php`, `ReceivingScreensTest`, `UiUnitTest::testTheGoodsInPagesFollowTheApprovedDesign`,
  `ReceivingWordsTest`. The script in node: `/root/cw_work/runs/gione_js_harness/` (outside the repo; copy into `tools/gione_js/` for a
  run through the slot runner with `/root/poone_js/node`, and remove it).

### Drafts anyone allowed may change (`docs/decisions.md` DA1-DA5; the owner, 18 Nov 2026)

- No draft is one person's: `Documents`, `PurchaseOrders`, `GoodsReceipts`, `CountSheets` (and the services on them) refuse a change
  only by the permission to start or post that kind (`doc.<TYPE>.post`, never admin), the status and the version; `not_creator` is gone.
  `created_by` is who started it. A screen's "may change it" is `draft && Documents::mayPost(roles, type)`, never `createdBy === me`
  (kept only where it means "who asked" or "who may review": `refusalFor`, an approval's withdrawal, the delivery's cancel, GV17).
- Who changed it: `CW\Documents\DraftChanges` reads `audit_log` (`STARTED`, `CHANGED`): a new action that changes a draft goes in
  `CHANGED`, or the History of changes and the conflict message miss it. Pages show it with the `doc_changes` partial and
  `DocumentsController::changes($db, $id)`. Count sheets audit `count.enter`, `count.add`, `count.as_counted`.
- 409 `version_conflict`: the services' detail carries `changed_by_id`, `changed_by`, `changed_at` (UTC); a page says it with
  `DocumentsController::conflictText($ctx, $id, $fallback, 'save' | 'kept' | 'final')` (Words `DRAFT`; the fallback once it is not a draft).
- Tests: `DraftAnyoneScreensTest` (two people on one stock record and one purchase order: the edit form, the history, the conflict's words).

### Approvals › Waiting for you (`docs/decisions.md` AV1-AV14)

The approved design (`AP_Inbox`, `AP_Phone`): one page of every record the person may answer, one record open, one decision. It has no
decision logic: each answer is a form of the kind's own route, which leads back here when the form says `inbox=1`.

| Path | What |
|---|---|
| `src/Ui/Controller/InboxController.php` | `KINDS` (order, who, colour, own page), `PERMS` (the tab's permissions, any of them), `kinds($roles)`, `GET /ui/approvals` (`Route::ANY`, 403 for who answers none), `group()` per kind, `record()` (facts, lines, the decision: `action`, `main`, fields, `more`), and for the kinds' actions `from()`, `answered()`, `refused()`, `countKey()` |
| views `approvals_inbox` (the list), `approvals_record` (the open record: `form#ap-answer`, the main button naming it, `details.more` with `formaction` buttons or `details.doc-act` folds), `lq_item_box` (Lines to place's item box, shared with `queue_suspense`) | |
| `src/Ui/Sections.php` | a page's `perm` may be a list (any of them: `Sections::may`; its route is `Route::ANY`); a section's `count` names the tab whose count is the section's |
| `src/Ui/Context.php` | badge `approvals_inbox` |
| `src/Ui/Words.php` | `INBOX` (the groups, the rows' lines, the record's head, the facts); `MENU inbox`; `MENU reviews` is "Documents to review" |

- A kind's action that may be answered from the inbox: on success `if (InboxController::from($ctx)) return InboxController::answered($ctx,
  '<notice words>', $notice, $arg)` (a new notice group goes in `InboxController::NOTICES`), on a `CwException` `InboxController::refused($ctx,
  '<kind>-<id>', <the page's words for it>, $e)`. A new kind: a `KINDS` row, its permission in `PERMS`, `group()` and `record()` cases, its words
  (`INBOX kind_*`, `one_*`), its count in `approvals_inbox`.
- Classes: `.ap-inbox` (the two columns), `.ap-list`, `.ap-group` (+ a tone), `.ap-gh`, `.ap-dot`, `.ap-row` (`.sel`), `.ap-record` (+ a tone) >
  `.card.ap-card` (`.ap-rhead`, `dl.ap-facts` > `.ap-fact`, `.ap-line`, `form.ap-answer`, `.ap-actions`, `.ap-next`).
- Tests: `tests/Integration/UiKernel/ApprovalsInboxScreensTest.php` (twin records answered on the kind's page and in the inbox: the same
  record, stock and audit rows), `tests/Unit/InboxUnitTest.php`. The inbox's answer form is `$r->form(<the kind's route>)` (`csrf`, `inbox`,
  `inbox_pos`, `inbox_next` first).
- The main-button checks (AV13): `tests/Support/MainButtons::ROW_ANSWERS` and `UiTemplatesTest::ROW_MAIN` list the routes whose forms may each
  hold a main button on one page; a GET form never holds one.
- AV15-AV19: a kind's rows are what its route lets the person send (`KINDS` perms, `TASK_ROUTE_PERMS`) and a page of rows they may answer
  (`CountReviews::open(..., $mayClear)`); the notice words of a record's check by its page (`NOTICES`, `notice()`); the open row has no href
  (`tests/Support/CurrentTabs` checks `.ap-row`), the answer forms carry `data-unsaved`.

### The item page, stock first (`docs/decisions.md` IV1-IV12)

Since the redesign of 30 Oct 2026 (RD-A4) the page has no tabs: its sections and folds are in "The Items and Inventory pages on the approved
redesign" below; what follows is the history of the stock-first page.

The approved design (`IT_Item`, `IT_Phone`) on the shared pieces: the head is `.doc-head` with the actions in `.doc-actions` + More, the
strip is `.doc-progress`, the movements a board with `td.doc-st`, the parts under the ONE tabs component (CSS: the "item-stock-first" block).

| Path | What |
|---|---|
| `src/Ui/Controller/ItemController.php` | `top()` (the status block, the identity line, the actions this person may use and the one main one, the strip, where it sells), `weekly()` (sells a week and how long the free stock lasts, from `reorder_demand.rate`), `mainSupply()`, `countWarehouse()`, `sells()` (By Item's cells and `SiteState`), `openTab()` + `TABS` + `NOTICE_TABS` (which tab opens), the ledger rows' `kind`, `tone`, `signed` |
| `src/Ui/Queries.php` | `comingIn()`: the open confirmed orders still to come for an item, the first due first |
| views `item` (the page), `item_bar` (its actions: Count it, Move stock, Order more, More) | every part of before in its tab panel (`div.it-panel#t-<key>`) |
| `src/Ui/Controller/StockOpsController.php`, view `stock_ops` | `?item=<id>` opens a kind's new form naming the item (hidden `item`); the draft's page puts `add=CW-…` in its add box |
| `src/Ui/Controller/PurchaseOrdersController.php` | `newPage` reads `pick_si` (the item page's Order more: the main supplier's box) |
| `src/Ui/Words.php` | `ITEM` (head, actions, strip, movements, where it sells, tabs), `ITEM_SELLS`, `MOVE_KIND` (+ `TONE`), `COUNTS item_*`, `STOCK_OPS for_item` |

- Classes: `.item-head` (`.item-id`), `.item-bar` (a fixed bar at the bottom of a phone in the tab bar's place), `.item-strip` (`.step-sub`,
  `.doc-step-big.free`), `.item-wh` (the per-warehouse fold), `.item-moves`, `.item-sells` (`.item-chips`), `.item-parts` > `nav.tabs.item-tabs`
  + `.it-panels` > `.it-panel` (`.open`; `:target` / `:has(:target)` open a part a #fragment points into).
- The open tab has no href (CV13, `tests/Support/CurrentTabs`); the others link `?tab=<key>#it-tabs`; each tab has `data-tab`; the open
  one has a hidden twin `a.tab.tab-back` (a link back to it, shown when a #fragment shows another part: IV16).
- Every form of the page that keeps typed values carries `data-unsaved="1"` (+ `data-unsaved-text`), every form that leaves it
  `data-leaves="1"` (IV13): a new form on the item page does the same.
- A tab opens from `?tab=`, else from the redirect's notice (`NOTICE_TABS`), else (a refused POST) from the form's address; a new notice of
  the page that belongs to another tab goes in `NOTICE_TABS`.
- Tests: `tests/Integration/UiKernel/ItemPageScreensTest.php`, `tests/Unit/ItemPageUnitTest.php`. In a kernel test the actions are
  `//div[contains(@class, "item-bar")]`, Count it's form is `$page->form('/ui/stock/counts')`, a tab's panel `//div[@id="t-<key>"]`.

### Home and a shorter menu (`docs/decisions.md` HV1-HV9; the sidebar part replaced by the redesign's, RD1-RD12, below)

The approved design (`HM_Home`, `HM_Phone`): Home is the person's jobs as rows and four figures; the sidebar is Home, "Every day", "More"; each
section's set-up, import and specialist pages are under its tab row's More.

| Path | What |
|---|---|
| `src/Ui/Sections.php` | `MAP` (sections `matching` and `sales` of their own; a tab's `'more' => true`; a section's `keep`), `DAILY` (entry => [section, tab or null]), `MORE`, `PHONE`, `ICON`; `frame()` returns the sidebar entries (`group`, `icon`, one `current`), the page bar's `tabs` and `more` (`moreCount`), the phone bar and `bell` |
| `src/Ui/Controller/DashboardController.php` | `greeting()` (by the London hour), `row()` (a card's big number and what a screen reader hears) |
| `src/Ui/DashboardTiles.php` | `ORDER`, `MAX`: the first four figures the person may see, nothing counted after them |
| views `layout` (the sidebar's groups, the bell), `bell`, `page_frame` (`div.tabs-row` > `nav.tabs` + `details.more.tabs-more`), `home`, `home_find`, `cards` (the rows), `matching_coverage` (on `mapping_overview`) | |
| `src/Ui/Words.php` | `SECTION` (Home, Matching, Sales), `NAV` (the groups and the daily names), `MENU_HELP` (the line under each page in the row's More), `HOME`, `TILE`, `UI bell`, `UI more_tabs` |

- A new page: put it in its section's tab (or a new tab: `'more' => true` when it is set-up, import or specialist; its `MENU_HELP` line). A new
  sidebar entry: `DAILY` or `MORE`, its word in `NAV` or `SECTION`, its icon in the sprite (and `ICON` when its name is not the section's).
- Classes: `.side-label` (a group's heading), `.tabs-row` (the More menu's positioned box, HV9: the menu is never wider than the row), `.tab-more`, `.menu-name`, `.menu-sub`; Home: `.hm-find`, `.hm-jobs`, `.hm-h`, `.hm-sub`,
  `.hm-list` (`.hm-notes`), `.hm-row` (+ a tone), `.hm-n`, `.hm-text`, `.hm-t`, `.hm-d`, `.hm-lines`, `.hm-figs`, `.hm-fig` (`.hm-fig-t`, `.hm-fig-n`).
- Tests: `tests/Unit/SectionsTest.php`, `tests/Integration/UiKernel/{Menus,HomeScreen}Test.php`. In a kernel test the sidebar is `self::nav()`
  (label => href, count), the current entry `self::currentSection()`, a row's More `self::moreTabs()`, a Home row `//*[@data-card="<key>"]` (its
  number `span.hm-n`, its count with the unit `span.hm-said`).

### Stock moves and hand-overs on the approved patterns (`docs/decisions.md` W8)

Every page keeps its address and its forms; only the layout follows the pattern (1 board, 2 record, 3 one-page form, 5 report).

| Page | Template | Pattern |
|---|---|---|
| `/ui/stock/in`, `/out`, `/adjustments`, `/transfers`, `/releases` | `stock_ops` (+ `stock_op_fields` in the `#new` drawer) | 1 board; its new form's fields in two columns |
| a stock record `/ui/stock/<kind>/{id}` | `stock_op` (+ `stock_op_bar`, `stock_op_files`) | 3 one-page form for a draft, for anyone allowed to post its type (DA1; OV's one form kept); 2 record page otherwise |
| `/ui/stock/repack` | `repacks` | 1 board; its booking form in two columns (a record opens on Approvals › History) |
| `/ui/stock/handovers` | `handovers` (+ `handover_fields`) | 1 board; new form in two columns |
| a hand-over `/ui/stock/handovers/{id}` | `handover` (+ `handover_bar`) | 3 for a draft, for anyone who keeps hand-overs (DA1; OV kept); 2 otherwise |
| `/ui/stock/handovers/customers` | `handover_customers` (+ `handover_customer_fields`) | 1 board (in use, switched off); add form in two columns |
| a customer `/ui/stock/handovers/customers/{id}` | `handover_customer` (+ `customer_bar`) | 2 record page (its prices and hand-overs as related boards) |
| `/ui/stock/handovers/balances` | `handover_balances` | 5 report (+ each customer's part at `#customer-<id>`) |
| `/ui/stock/reservations` | `stock_reservations` | 1 board (the store a choice of its Show row, DC33) |
| `/ui/stock/movements` | `stock_movements` | 5 report (a group a day) |
| `/ui/stock` | `stock` | 5 report (out of stock / in stock groups) |
| `/ui/stock/accounts` | `stock_accounts` | 5 report (+ each account's part at `#account-<id>`) |

The classes it added (CSS: the "w8" block of `app.css`); a new page of these patterns uses them:

| Piece | Class | Notes |
|---|---|---|
| Figures strip of a report or a record | `section.doc-progress.rp-figs` > `div.doc-step` (`p.doc-step-label`, `p.doc-step-big`, optional `p.step-sub`) | any number in one row, two a row on a phone; replaces `.kpis` tiles on these pages |
| Related part of a record or a report | `section.doc-related` (> `.board-head` with its link or button at the right, then a `.doc-board` card) | a customer's prices and hand-overs; each customer's or account's part of a report |
| OV's bar at the bottom of a lines form | `div.actions.sticky.doc-bar`: `a.btn.ghost[data-leave]`, `span.doc-bar-note`, Save, the final button | keeps OV's `.actions.sticky` pins; looks like `doc_bar` |
| A draft's details form | `form.doc-details` > `fieldset.doc-grid` | its own route, as before; `form.record fieldset.doc-grid` is two columns too |
| A field and its error in the grid | `div.field` > `label[for]` + control (+ `p.field-error`) | where a label does not hold its control |
| A draft's products, its files | `section.doc-lines-box`, `section.doc-files` | the add box over the board; the files after it |
| A row's own small forms on a board | `td.c-next` | above the row's `a.row-link` (`z-index: 2`) |

- Tests: `UiTemplatesTest::testTheStockPagesFollowTheApprovedPatterns` (the templates), `tests/Integration/UiKernel/StockPatternsScreensTest.php` (the
  pages as served). A record's bar is a partial (`stock_op_bar`, `handover_bar`, `customer_bar`) passed to `$head(..., side: $bar)` inside
  `div.doc-head`, as `po_bar`.

### Suppliers and buying on the approved patterns (`docs/decisions.md` W9)

Every page keeps its address, its routes and its forms; only the layout follows the pattern (1 board, 2 record, 3 one-page form, 5 report),
on main's shared parts above (`.doc-group`, `.doc-board`, `td.doc-st`, `.doc-head`, `.doc-actions` + `details.more`, `.doc-view` +
`doc_party`, `.doc-foot`, `doc_totals`, `.doc-bar` / `doc_bar`, `.doc-grid`) and W8's (`section.doc-progress.rp-figs` with `p.step-sub`,
`section.doc-related`, `form.doc-details`, `td.c-next` above the row's link). No new CSS class.

| Page | Template (+ partials) | Pattern |
|---|---|---|
| `/ui/purchasing/suppliers` | `suppliers` | 1 board: groups by status (`SuppliersController::board()`), Show = the status + the two ticks, "+ New supplier" at the end of Draft |
| a supplier `/ui/purchasing/suppliers/{id}` | `supplier` (+ `supplier_bar`, `supplier_items_board`) | 2 record: tabs Details / Items and packs / Orders / Invoices (`?tab=`, `#record-tabs`), the figures strip |
| `/ui/purchasing/suppliers/new`, `/{id}/edit` | `supplier_form` (+ `supplier_field`, `doc_bar`) | 3 one-page form: Details, Terms, Background check (`fieldset.doc-grid`), the country a picker (`Words::COUNTRY`), one Save |
| `/ui/purchasing/suppliers/{id}/items` | `supplier_items` (+ `supplier_items_bar`, `supplier_items_board`) | 1 board (the tab's board, whole) |
| `/ui/purchasing/returns` | `supplier_returns` | 1 board (draft, waiting, final: credit to come, credited, cancelled); the new return's drawer in two columns |
| a return `/ui/purchasing/returns/{id}` | `supplier_return` (+ `return_bar`, `return_files`) | 3 for a draft, for anyone who keeps returns (DA1; the details form, the lines form `#ret-lines`, the bar: Leave, Save the lines, Make final = `form="ret-post"`); 2 otherwise |
| `/ui/purchasing/credit-notes` | `invoices` (credit note) | 1 board (already PV18) + "+ New credit note" at the end of Draft (`#new`); the drawer in two columns |
| a credit note | `supplier_invoice` | 2 (PV19, unchanged) |
| `/ui/purchasing/invoices/to-match`, `/not-invoiced`, `/timed` | `invoices_to_match` (+ `recheck_bar`), `invoices_not_invoiced`, `invoices_timed` | 1 boards |
| `/ui/receiving/arriving`, `/ui/receiving/incidents` | `arrivals`, `incidents` | 1 boards (an open incident closes from its row's fold) |
| `/ui/receiving/duty` | `duty_register` (+ `export_bar`) | 5 report |
| `/ui/purchasing/reorder` | `reorder` (+ `reorder_bar`) | 5 report, the suggestion list first; ONE "Create draft orders" in the `.doc-bar` at the bottom of its form; the sales data and its upkeep under More |
| `/ui/purchasing/reorder/brands`, `/anomalies`, `/suppliers`, `/low-stock`, `/ui/purchasing/sales-history` | `reorder_brands`, `reorder_anomalies`, `reorder_suppliers`, `reorder_low_stock` (+ `low_stock_bar`), `sales_history` | 5 reports |

- A board's groups: `Html::groups($rows, [key => [tone, words]])` (each row's `group` key); a tab row of a record page is `nav.tabs.record-tabs`
  (the open tab without href, CV13). A record's bar is a partial passed to `$head(..., side: $bar)` inside `div.doc-head`, as `po_bar`.
- A row that holds its own form (Receive, Book its invoice) keeps it in `td.c-next` (raised above `a.row-link`); an incident has no page of its
  own, so its row has no row link (the delivery line is a plain link).
- Typed values (W9.15): on these pages every POST form with a field to type in or choose (an upload apart) carries `data-unsaved="1"` +
  `data-unsaved-text` (`DOC unsaved`), and on a page with such a form and another, every form (the toolbar's too) carries `data-leaves="1"`.
  A new form on these pages does the same (`UiTemplatesTest::testTheBuyingPagesGuardTypedValuesAndEveryFormThatLeavesAsksFirst` reads every
  branch of their templates).
- A supplier's Items and packs tab reads `SupplierItemsController::rowsOf(..., limit: SuppliersController::ITEM_TAB_ROWS)` (group by group;
  `supplier_items_board`'s `cut` gives the last group's count its "+"); the products page and the CSV read every record (W9.16). Sales history's
  loads stop at `SalesHistoryController::LOADS` ("100+", W9.17). `doc_bar` names a button only when it has a `value` (W9.18).
- Tests: `UiTemplatesTest::testTheBuyingPagesFollowTheApprovedPatterns` (the templates), `tests/Integration/UiKernel/BuyingPatternsScreensTest.php`
  (the pages as served), `ReorderScreensTest::testTheBuyerFiltersABrandReadsWhyAndCreatesADraft` (the one "Create draft orders").

### The Sales pages on the approved patterns (`docs/decisions.md` W10)

Every page keeps its address, its filters and its CSV; only the layout follows the pattern. None posts anything (`sales.view`, `reports.view`).

| Page | Template | Pattern |
|---|---|---|
| `/ui/stock/sales` | `sales_orders` | 1 board: the page's orders grouped by state (`ReservationViews::GROUPS`, `RESV_GROUP`), newest first in each; Show = `state`, with the way in and From / To in the same row |
| an order `/ui/stock/sales/{id}` | `sales_order` (+ `sales_order_bar`) | 2 record page: the strip is one figure per state its sold units are in (`by_state`, `RESV_UNIT`); the store is the card's party; the units are the card's lines; each unit's history a group under `section.doc-related` |
| `/ui/stock/sales/dispatch` | `sales_dispatch` | 1 board: Show = `show` (the four lists); waiting grouped Late / On time, a sent list a group a UK day, sending undone one group; the five figures a strip |
| `/ui/stock/sales/returns` | `sales_returns` | 1 board: Show = `kind`; grouped returned / cancelled; the status cell "Back on sale?"; a unit's order opens the order's record page (there is no return record) |
| `/ui/reports/sales-by-store` | `report_sales` | 5 report: Show row (days, From / To, store), Download at the right, the days' totals a strip, By store (total row `tr.grp-foot`) and Day by day as `section.doc-related` boards; what a unit is: the page's "?" (`HELP sales_by_store`) |

| Piece | Class | Notes |
|---|---|---|
| Days typed in a Show row | `div.tb-state` > `label.tb-day` (its word + `input[type=date]`) | as tall as the row's selects; on a phone each a share of the row, 44 px high (CSS: the "w10" block of `app.css`) |
| A card holding a line instead of a table | `div.table-wrap.doc-board > p` | padded like a row (an order's unit with no stock change) |
| A status cell on a phone | `table.stack td.doc-st` (not Goods in's `.gi-duty`) | keeps its fill: the stacked list's `td { background: none }` took it before (every board); its own column word (`td[data-label]::before`, Lines to place's "Status") is in the cell's white (W10.13) |
| An order's sold units on a phone | `table.stack.doc-lines.sales-units` | two columns, not the lines' three: the item the rest, the status its own width up to half the card, wrapping inside it (W10.12) |

- The controllers hand the groups over: `SalesController::index()` `groups` (+ the row's `group`), `show()` `party`, `docFacts`, `strip`;
  `DispatchController` each list's `groups` (`id`, `name`, `tone`, `rows`) and `shows` (`value`, `label`, `current`); `SalesReturnsController`
  `groups` (+ the row's `kind`). No query, setting or rule changed.
- Tests: `UiTemplatesTest::testTheSalesPagesFollowTheApprovedPatterns` (the templates), `SalesScreensTest::testTheSalesPagesFollowTheApprovedPatterns`
  and `ReportsScreenTest::testSalesByStoreOverAPeriod` (the pages as served), `UiUnitTest::testTheShowRowHoldsTheDaysTypedAtEveryWidth` (CSS). In
  `SalesScreensTest`, `onBoard()` turns a newest-first list into the board's order and `boardGroups()` reads the groups' headings.


### The Products pages on the approved patterns (`docs/decisions.md` W11)

Every page keeps its address, its routes and its forms; only the layout follows the pattern (1 board, 2 record, 3 one-page form, 4 inbox),
on main's shared parts and W8's / W9's (`Html::groups`, `td.c-next`, `form.doc-details`, `.rp-figs`). No new CSS class (the "w11" block of
`app.css` only drops the second box of a fold's grid and of the inbox's answers).

| Page | Template (+ partials) | Pattern |
|---|---|---|
| `/ui/items/cards` | `item_cards` | 1 board by card (`ItemCardsController::index()` `groups`: blocked, check, confirmed, none); the filters plain inputs in the Show row (`state`, `type`, four ticks), ONE Clear (`CARDS clear_filters`) |
| `/ui/items/new` | `item_new` (+ `doc_bar`) | 3 one-page form: what it is (name, brand, barcode first), the folds `details#new-legal` and `#new-buying` (`legalOpen`, `buyingOpen`), the bar |
| `/ui/items/new?show=all`, `?show=waiting` | `items_by_hand` | 1 board by check state (`HandMadeController::listPage()`); the check in `td.c-next`; a refused check comes back here |
| `/ui/items/families` | `families` | 1 board (In use, Switched off: Show = `off`); the new family's drawer in two columns |
| a family `/ui/items/families/{id}` | `family` (+ `family_bar`; the picker's fragment `family_find`) | 2 record page: status block, bar (Add items: the picker of `docs/decisions.md` FP1-FP11, `GET {id}/find` and `POST {id}/pick`, with the pasted list folded under it; More: Rename, Switch off), strip, the paper card with its items as the lines |
| `/ui/items/packs` | `packs` | 1 board (In use, Switched off); a row opens the pack item; the single, what to check and the actions in `td.c-next` |
| `/ui/items/packs/links` | `pack_links` | 1 board (To check, Nothing to check); a row opens the variant |
| `/ui/items/barcodes` | `barcode_reviews` | 4 inbox on the `.ap-*` classes of Approvals: groups by reason, `?open=<id>`, one decision (`form#ap-answer`, the button names it) |

- Add Item's bar adds no field: its `doc_bar` button has no `value`, so it is drawn without a name (W9.18). Every form of these pages follows
  W9.15's guard: a POST form with a field to type or choose carries `data-unsaved` + `data-unsaved-text`, and on a page with one every form
  carries `data-leaves` (`UiTemplatesTest::testTheBuyingPagesGuardTypedValuesAndEveryFormThatLeavesAsksFirst` lists them). Add Item's form is
  `$r->form('/ui/items/new', true)` as before; its list view `$r->get('/ui/items/new', ['show' => 'all'])`.
- Codex's review of d0f98d9 (W11.12-W11.16): a refused decision past the inbox's first `LIST_LIMIT` is read alone (`BarcodeReviews::rows(…, $id)`)
  and listed; "Next" is `BarcodesController::nextAfter()` over `BarcodeReviews::waiting()` (the first one the save's redirect opens); values a
  refused form brings back carry `data-dirty` (families, packs, `family_bar`, which also opens More + Rename or Add items); Add Item's folds
  count any typed text (`HandMadeController::ANSWERS`: only the yes / no radios need their yes or no).
- Tests: `UiTemplatesTest::testTheProductPagesFollowTheApprovedPatterns` (the templates), `tests/Integration/UiKernel/ProductPatternsScreensTest.php`
  (the pages as served), `ItemCardScreensTest` (All Products' board, filters and Clear; the barcode inbox), `ItemManagementScreensTest`.

### Design conformance across every page (`docs/decisions.md` DC1-DC28, DC33-DC38)

The shared code follows the approved mockups (section A of `runs/dsaudit_findings.txt`); a page adds nothing of its own to these.

| Piece | Where | Notes |
|---|---|---|
| The statement | `View::head` → `Html::statement` | no full stop, no sentence (only `View::INTRO_KEPT` draws its intro); `look:` / a look-only `more:` / `Words::INTRO_LOOK` is the "?" beside the heading (`Html::lookOnly`, `details.help.look-only`); with the page's own help (`aside: $explain(…)`) it is that "?"'s last line: ONE "?" (`Html::helpWithLook`, DC34) |
| A record's eyebrow | `$head(back: [href, label])` | the list as an accent link and "›" (`p.ph-eyebrow.ph-back`), a `tag` right after it ("Store products › Electrofag · 8,767 to match", DC37); no `p.crumbs` above the head |
| A list's store | `select[name=channel]` in the Show row (`form.toolbar .tb-state`; a pop-over's when the list has several filters) | options from `ReviewController::storeItems` ("All stores" and each store, "Name (N)", the one shown `selected`; the hover `BULK store_count_title` says what N counts); no hidden `channel` beside it; no store tab row (DC33) |
| The create button | the layout's `actions` (Sections `new`) | always in the header (no `OWN_TOOLBAR`); the page's own only, no second More |
| A section's pages | `Sections::frame` `nav[*]['subs']`, `segments`, `layout.php` | the open section's entries as `a.nav-sub-item` under it; an entry's pages are its Show (RD2), never a third level |
| The shell | `layout.php` | Sidebar.dc.html and Phone.dc.html (RD1, RD5): see "The redesign's shared parts" below |
| Initials | `Html::initials`, `.initials` | the PO board's By, the phone top bar |
| A recent time | `Html::near` | "Today 09:40", "Yesterday 15:10", else the date and time (UK) |
| The toolbar's More | `form.toolbar > .tb-end > details.more.tb-more` | what a board mockup does not show (download, show drafts, Clear, a list's size) |
| A toolbar's panel | `form.toolbar details.tb-pop > .pop` | placed against the toolbar, right-aligned, never wider than it (DC31); a board's several filters in ONE Show (`.tb-show`) |
| Sizes | `app.css` tokens `--gutter` 32 px, `--page-w` 1180 px, `--shadow-menu`, `--shadow-up` | heading 26 px (24 on `.item-head`, `.match-head`; 22 on a phone), fields 40 px (44 phone/touch), search/Show 40 px |

- Tests: `UiTemplatesTest::testTheSharedPartsFollowTheApprovedMockups` (markup), `UiUnitTest::testTheSharedCssFollowsTheApprovedMockups` (CSS),
  `tests/Integration/UiKernel/DesignConformanceScreensTest.php` (the pages as served), `UiUnitTest::testTheSidebarHoldsTheSectionsPagesAndNoPageHasATabRow`.
  `UiTemplatesTest::testNoPageDrawsATabOrSegmentRowOutsideARecordAMockupDraws` (DC33-DC38). `KernelUiTestCase::sectionTabs()`, `moreTabs()`,
  `segments()` read the sidebar's tree, `storeChoice()` a Show row's store. A new page: no `<p class="lede">` of its own, no
  create button in its toolbar, its rare controls under the toolbar's More, no tab row (add it to `Sections::MAP`: it shows in the sidebar).

### Reports, settings and system on the approved patterns (`docs/decisions.md` W13)

Every page keeps its address, its routes and its forms; only the layout follows the pattern (1 board, 2 record, 5 report, 6 settings).

| Page | Template (+ partials) | Pattern |
|---|---|---|
| `/ui/reports/stock-value`, `/stock-by-store`, `/low-stock`, `/slow-stock`, `/sales-by-store` | `report_value`, `report_store`, `report_low`, `report_slow`, `report_sales` (+ `report_bar`) | 5 report: Download (Excel) in the head, the as-of line its `meta`, the strip, the toolbar, one board `.doc-board.info` with `tr.grp-foot` |
| `/ui/system/audit` | `audit` (+ `report_bar`) | 5 report: the record number the search, the rest the Show row |
| `/ui/reference/settings` and a setting | `settings`, `setting` | 6 settings: a card per topic, a row per setting; a simple value saved in its row through `/ui/reference/settings/setting` (the setting's own fields) |
| `/ui/reference/series`, `/reasons` (+ a reason), `/warehouses` (+ a warehouse), `/company` (+ edit), `/approvals`, `/access` (+ a task) | `series`, `reasons`, `reason`, `warehouses`, `warehouse`, `company`, `company_form`, `approvals`, `access`, `access_permission` | 6 settings: cards of rows, each change under its row's Change, the History last |
| `/ui/people`, a user | `people`, `person` (+ `person_bar`) | 1 board (`q`, `show`), 2 record page (the account's actions under the head's More) |
| `/ui/system/sites`, `/ui/system/checks` | `sites`, `integrity` | 1 board + each store's part; 6 settings |

The classes it added (CSS: the "w13" block of `app.css`); a new Settings page uses them:

| Piece | Class | Notes |
|---|---|---|
| The column of cards | `div.set-list` > `section.set-card` (> `h2`, or `div.set-head` with `h2` and `.set-head-end` for its More) | 16 px apart; `.set-card > p` padded; `.set-card > .table-wrap` without a second box; `.set-body` for a form or a list |
| A row | `.set-row` (a `div`, an `article`, or the row's own `form`) > `.set-k` (`.set-kt`, `.set-kd`, `.set-kh`) + `.set-v` | `.unused` greys it; a value box `input.set-in` (`.wide` for text), the reason `input.set-why`; a plain `.btn` Save |
| A change of several fields | `.set-row > details.set-fold` > `summary.btn` + `form.record` / `.set-fold-body` | at the row's right closed, the card's width open |
| A record's facts | `.set-row.set-fact` | the label at the left, the value at the right |
| A report's share | `meter.rp-share` + its percent | the board's blue, 8 px |

- A Settings page's sections are the sidebar's sub-items (DC28): no in-page section list. Every POST form with a field to type carries
  `data-unsaved` + `data-unsaved-text`, and on a page with one every form carries `data-leaves` (W9.15).
- Tests: `UiTemplatesTest::testTheReportsSettingsAndSystemPagesFollowTheApprovedPatterns` (the templates),
  `tests/Integration/UiKernel/ReportsSettingsPatternsScreensTest.php` (the pages as served).

### The Matching pages on the approved patterns (`docs/decisions.md` W12)

Every page keeps its address, its routes and its forms; only the layout follows the pattern (1 board, 4 inbox, 7 matching = TP_Match).

| Page | Template (+ partials) | Pattern |
|---|---|---|
| a store product `/ui/review/listing/{id}` | `listing` (+ `listing_progress` the head's bar, `listing_more` the folds of the bar's More, `listing_form` the second steps) | 7: the question, the two cards, units and note, ONE form `#decide`, the bar Skip / More / Not the same / Same item |
| `/ui/review` (overview), `/ui/review?queue=…` | `mapping_overview`, `queue` | 1 board: ONE Show row (store, list, show, found by, sold at least); the list one group |
| `/ui/review/store` | `store_products` | 1 board by state (`StoreProductsController::GROUP_ORDER`, `groups`) |
| `/ui/review/products` | `by_product` | 1 board, one group in CW number order (`pills` carry their `value`; the rows links stay links) |
| `/ui/review/new-variants` | `new_variants` | 1 board, one group newest first (`periods` carry their `value`) |
| `/ui/review/duplicates`, a group `/{id}` | `duplicates`, `duplicate_group` | 1 board, one group biggest sellers first (each row its `tone`, `state`); a group 7 (cards side by side, the answers in the bar, `form="dup-decide"`) |
| `/ui/review/samples` | `samples` | 4 inbox (`SamplesController::index` `groups`, `record`: the open one's blocks and next) |
| `/ui/match` | `simple_match` | one picker at a time: every cell's fold in `details.sm-more[name="sm-pick"]` |
| `/ui/documents`, `/ui/documents/reviews` | `documents`, `reviews` | 1 board by status; 4 inbox (`ReviewsController::queue` `groups`, `record`; its action opens the task's page) |
| `/ui/staff-requests` | `staff_requests` | 4 inbox (`StaffRequestsController` `GROUPS`, `?open=`; OK main, Not OK under More) |

The classes it added (CSS: the "w12" block of `app.css`), for pattern 7 only:

| Piece | Class | Notes |
|---|---|---|
| The head's bar | `span.mt-progress` > `span.mt-fill.w-N`; a spot check's `ol.segments.mt-blocks` | passed to `$head(..., side:)`; its words in `aria-label` and `data-progress` |
| The page's one form | `form.mt-form#decide` (a `div.mt-form` when there is no answer here) | its first button the disabled hidden `button.po-default` (Enter answers nothing) |
| The two cards | `div.mt-cards` > `section.card.mt-card` + a tone (`info` the store, `done` the item) | the 6 px top edge in the tone's colour; heading `h2.mt-h`; `div.mt-who` > `div.mt-photo` + `div.mt-id` (`p.mt-name`, `p.mt-sub`) |
| The facts | `dl.mt-facts` > `dd` > `span.mt-mark.same` / `.diff` (`data-state`) | green where they agree, amber where they differ or one side does not say; the state's word for a screen reader |
| Other suggestions | `details.mt-others#cand` in `div.mt-card-head` | the candidates table (`#cand-C1` …) |
| Units and note | `section.card.mt-answer` > `div.field.mt-units` (`span.mt-units-row`), `div.field.mt-note` | a state that is not answered here uses `.mt-answer` for its note or box |
| The bar | `div.doc-bar.mt-bar` (spot: `.spot-answers`) | Skip `a.btn.ghost[data-leave]`, `details.more` (its menu opens upwards), the answers; a step of the bar `details.more.mt-step` |

- A store product's answer is the button pressed: `name="action"`, `value` link / reject / new_item / ignore (no radio). In a kernel test the
  form is `$page->form('/decide')` (its fields, no `action`) and its answers `$page->buttons('/decide')`, the main one
  `$page->buttons('/decide', 'action', true)`; send `$form + ['action' => 'link']` as the button does.
- A field inside a form that belongs to another (`form="mt-find"`) does not mark the form around it as typed in (app.js, W12.13).
- A list with several filters puts them in DC27's one Show pop-over (`details.tb-pop.tb-show`, its count `CARDS filters_on`); a store product's
  page and a duplicate group draw their way back with `$head(back:)` inside `div.match-head` (W12.16).
- Tests: `UiTemplatesTest::testTheMatchingPagesFollowTheApprovedPatterns`, `tests/Integration/UiKernel/MatchingPatternsScreensTest.php`.

### The Purchases and Sales pages on the redesign (`docs/decisions.md` RD-B1-RD-B10)

Layout only on the approved redesign of 30 Oct 2026; every page keeps its address, routes, permissions and forms.

| Page | Template (+ partials) | What it is now |
|---|---|---|
| `/ui/purchasing/orders` | `purchase_orders` | simple list: Order, Supplier, Status (`pill_word`: "28 of 30 received"), Expected, Total (`PurchaseOrdersController::screenRow`) |
| an order `/ui/purchasing/orders/{id}` | `purchase_order` (+ `po_bar` with the lines' downloads and the record under More, `po_action`) | record: `ol.po-steps` (`steps()`), `article.doc-view.po-paper` (`div.po-paper-head`: supplier, `section.po-deliver`, `dl.po-dates`), five line columns, `doc_totals`, `div.po-cards` (`section.po-related`, `section.po-history`); `docView()` gives `party`, `deliverTo`, `dates`, `factLine`, `related`, `events`, `totalRows` |
| a draft delivery `/ui/receiving/{id}` | `receipt_edit` | the one page: head with `back:`, the fact line (`GI fact_checked`), lines Item / Expected / Received / Check / the line's answers (`label.gi-duty` holds the duty select) |
| `/ui/purchasing/invoices`, `/credit-notes` | `invoices` | simple list: Invoice, Supplier, Status (`pill_word`, `pill_tone`: the match), Due, Total (`owed_line` under it); `boardGroups($rows, $kind)` |
| `/ui/stock/sales` | `sales_orders` | simple list: Order, Store, Placed, Units; groups `SalesController::GROUPS` / `SALE_GROUP`; Download in the head (`side:`); the Show select the stores, the rest under More |
| the other lists | `receipts`, `suppliers`, `supplier_returns`, `arrivals`, `incidents`, `invoices_to_match`, `invoices_not_invoiced`, `invoices_timed`, `sales_dispatch`, `sales_returns`, `handovers`, `handover_customers` | simple lists: three to five columns besides a row's action; Shipments' counts in its Show choices (`DispatchController` `shows[].count`) |
| the reorder pages | `reorder`, `reorder_low_stock`, `reorder_brands`, `reorder_suppliers`, `reorder_anomalies`, `sales_history` | the dot heading and the pill; strip and columns unchanged (RD-B7) |

- A list's group is `div.grp-block.doc-group.<tone>` (rd1's look; the `.rd-list` stand-in went at the integration, RD-I1); its count
  `span.grp-count` (its words, as before); a status `td.c-status.doc-st.<tone>` > `span.chip` (+ `span.o-sub`). CSS: the "rd2b" block of
  `app.css` holds only the order's and the delivery's own parts.
- Tests: `UiTemplatesTest::testThePurchasesAndSalesPagesFollowTheRedesign`; the pages' kernel tests.

### Pack RB: the rollback file (`docs/decisions.md` RB1-RB34; `docs/ops.md` "The way back to ERPNext")

| Path | What |
|---|---|
| `migrations/0046_rollback_export.sql` | the settings `rollback.cw_warehouses`, `rollback.erp_warehouse`, `rollback.erp_company`, `rollback.max_rows` and their baselines (no table changes) |
| `src/Ops/RollbackExport.php` | the rules: which rows are carried (`WEBSITE_TYPES`, `CARRIED_TYPES`, `JOIN_TYPES`, `REASONS`), the ERPNext item of a CW item (through `ErpItemResolver`), one entry per document added up per item, the eight files; `run()` reads everything in one snapshot, two passes by id |
| `src/Queues/Corrections.php`, `Suspense.php` | `KEY`: the Idempotency-Key prefix of a queue booking (the rollback file knows ERPNext's bookings by it) |
| `bin/rollback_export.php` | the command: a new directory, 0700 / 0600, `manifest.json` last; `--since`, `--item-list` |
| `src/Ops/ErpOpeningFiles.php` | `itemMap()` also returns `codes`: each item code as ERPNext wrote it |
| `src/Ui/Words.php` | `ROLLBACK_REASON`, `ROLLBACK_SET`, the four settings' names and help, the topic `rollback` |

- Tests: `tests/Integration/Ops/RollbackExportTest.php` (extends `HandoversTestCase`: real stock records, hand-overs, relay and queue bookings;
  the cut-off is the database clock, as `stock_ledger.created_at`; the script run out of process on the test schema),
  `tests/Integration/Ops/RollbackListsTest.php` (extends `PurchaseOrderTestCase`), `Migration0046Test`. A new movement type is either in
  `CARRIED_TYPES` or in `WEBSITE_TYPES`; anything else is listed as `unknown_type` and never carried.

### The redesign's shared parts (`docs/decisions.md` RD1-RD12; branch `redesign-shared`)

The approved redesign of 30 Oct 2026 (`/root/cw_work/design/redesign_20261030/project/`): every page's frame, header, Show and list look.

| Path | What |
|---|---|
| `src/Ui/Sections.php` | `MAP`: section (`gap`, `count` = the page whose count is the section's) => entries ("tabs": `pages`, `keep`, `more` = a specialist page under the header's More) => pages; `PHONE` (Home, Receive, Count, Approvals), `ICON` (a section's or a bar entry's sprite name), `FIGURES` (sections whose lists keep figure tiles); `frame()` returns `nav` (one row per section: `key`, `label`, `icon`, `href`, `query`, `count`, `gap`, `current`, `open`, `subs`), `pagebar` (the current section, its `more`), `segments` (the current entry's Show choices: `current`, `here`), `actions`, `list`, `phone`, `bell`, `here` |
| `src/Ui/View.php` | `$showMenu(?array $choices)` (the Show; no argument = the page's group), `$groupPages()` (the group as data), the head's Show slot filled in `page()` (`SHOW_SLOT`, `showRow()`), the head's More (`split` with `pages`); since the integration (RD-I2, RD-I3): `$showStart()` … `$showEnd()` around a page's `div.tb-state` (ONE Show holding its own fields), `$showMine($own, $other)` (the group with the page's own link choices in place of its entry), `$showNav()` (Settings' list is the group's), `$sectionMore()` (the specialist pages for a page's own More) |
| `src/Ui/Html.php` | `statement()`: no eyebrow but a given one; `back` as `p.ph-back` ("‹" drawn by CSS), its tag after " · " |
| `src/Ui/Context.php`, `src/Ui/Queries.php` | the layout's `list` and `stores` (`Queries::storeNames`, the sidebar's line under the name) |
| views `layout` (sidebar, top bar, bottom bar), `show_menu`, `split` (create button + More with the specialist pages) | |
| `src/Ui/Words.php` | `SECTION`, `NAV` (the phone bar), `MENU` (an entry's name = its page's title), `SEGMENT` (Show words), `MENU_HELP` (a specialist page's line), `NEW add_item` "New item", `UI side_find`, `show`, `more_pages` |
| `public/ui/assets/icons.svg` | the sections' icons (`sec-*`) and the bar's (`receive`, `count`, `dots`), from the artboards; the CSS names the sprite by its sha256 (first 16) |
| `public/ui/assets/app.css` | section 4 (the shell: `.side-brand`, `.brand-tile`, `.brand-stores`, `.side-find`, `.nav-item`, `.nav-chip`, `.nav-gap`, `.nav-sub`, `.sec-<section>` colours `--sec`/`--sec-tint`/`--sec-ink`, `.appbar-home`, `.appbar-title`, `.tabbar`, `.work.is-list .rp-figs`), section 5 (`.ph-back`, `.ph-meta`, `.show-row`, `details.show-menu`, `.show-select`, `.show-list`, `.show-item`), section 6 (`.grp-title::before` the dot), section 7 (`.chip` the pill), pi-design (`.doc-board` without its edge, `td.doc-st` holding the pill) |

| Piece | Markup | Notes |
|---|---|---|
| Status pill | `$chip($tone, $words)` / `$stateChip(...)`; in a board `<td class="c-status doc-st <tone>"><span class="chip">Words</span></td>` | the tone's tint and its darker words; `td.doc-st` is no longer filled |
| Group heading | `div.grp-block.doc-group.<tone>` > `h3.grp-title` (`button.grp-toggle` + `span.grp-count`) | the dot is CSS; name in ink |
| Table card | `div.table-wrap.doc-board` > `table.stack.list.board.doc-list` | 12 px corners, no coloured edge |
| Show | `<?= $showMenu() ?>` in the page's toolbar, or `$showMenu([...$groupPages(), [label, href, query, current]])`; a GET form's fields: `<?= $showStart() ?><div class="tb-state">…</div><?= $showEnd() ?>`; link choices: `$showMine($choices)` | without it the head draws the group's under itself; never two on a page (`MenusTest`) |
| Record header | `$head($name, back: [listHref, listName], chips: $chip(...), meta: '…', side: $bar)` | "‹ list", pill, one fact line, actions right |

- A new page: add it to its entry in `Sections::MAP` (a page of an entry with two or more is a Show choice: its `SEGMENT` word); a new entry
  needs `MENU` and `MENU_HELP`; Store listings' other pages are `'more' => true`.
- Tests: `tests/Unit/SectionsTest.php` (the map, the tree, the Show, the More, every page reached from Home for every job),
  `UiTemplatesTest::testTheLayoutDrawsTheSidebarOfThePersonsJobs`, `testEveryPageOpensWithItsStatement`, `testTheSharedPartsFollowTheApprovedMockups`,
  `UiUnitTest::testTheSidebarHoldsTheSectionsPagesAndNoPageHasATabRow` and the CSS pins; in a kernel test `self::nav()` (label => href,
  count), `self::currentSection()`, `self::sectionTabs()` (the open section's entries), `self::segments()` (the page's Show),
  `self::moreTabs()` (the header's More pages), `self::tabs()` (the phone bar).

### The redesign, step 2 part C (`docs/decisions.md` RD-C1-RD-C16; the approved canvas of 30 Oct 2026)

| Page | Template(s) | The parts (CSS: the "rd2c" block of `app.css`) |
|---|---|---|
| Check a match `/ui/review/listing/{id}` | `listing.php` | `section.card.mt-compare` > `div.mt-row.mt-heads` (`div.mt-side.mt-store` / `.mt-item`, `span.mt-dot`) + `div.mt-row.mt-fact.same|.diff[data-state]` (`div.mt-k`, `div.mt-v`, `div.mt-m` > `span.mt-mark[role=img]`); `div.mt-pick` (find + units); the note `div.field.mt-note` first in the bar's More; the head's line `span.mt-line[data-progress]` |
| Product matching `/ui/review/products` (+ `?tab=new`) | `by_product.php`, `by_product_new.php`, `by_product_tabs.php`, `by_product_bar.php` | `nav.tabs.bi-tabs`; `form.bi-find` (`select#bi-cov`, `a.bi-clear`); `section.card.bi-list` > `div.bi-row#p-<item>` (`div.bi-item`, `div.bi-stores` > `.bi-chip.on|.wait|.open[.suggested|.off][data-state]`, `details.quick-pick.bi-quick`); New: `div.bi-row#l-<variant>`, `span.chip.needs.bi-hint.likely`; More: the section's specialist pages (`$sectionMore()`, RD6, RD-I3) |
| The five reports, the duty register | `report_*.php`, `duty_register.php`, `report_bar.php`, `report_paper_head.php`, `report_all.php` | `back: ['#all-reports', …]`; `form.card.rp-options` (`div.rp-opt`, Run report the main button); `article.card.rp-paper` > `div.rp-paper-head` + `table.rp-table` (`tr.rp-group`, `tr.rp-gtotal`, `tr.rp-total`); `section.card.rp-all#all-reports`; data: `ReportsController::shared()` (company, all reports, today) |
| Approvals `/ui/approvals` | `approvals_inbox.php`, `approvals_show.php`, `approvals_record.php` | `form.ap-show` (`?show=<kind>`), `div.ap-inbox.rd-inbox` (scoped look), the answer's `inbox_show` |
| Settings (17 pages) | each page + `settings_nav.php` | `div.set-shell` > `nav.set-nav` (`a.set-nav-item`, the current `aria-current`) + `div.set-main` |
| Home `/ui/` | `home.php`, `home_actions.php`, `cards.php` | `div.hm-actions`; `section.hm-tiles.hm-figs` > `a.hm-tile.hm-<tint>[data-tile]` (`DashboardTiles::ORDER`, `LOOK`); `div.hm-grid` > `section.card.hm-jobs` (`div.hm-jobs-head`, the checklist of RD-H1-RD-H8 below, the notes' `a.hm-go`) + `div.hm-side` (`section.card.hm-stores`, `section.card.hm-today`) |

- The fix round (RD-F1-RD-F11): the answer form's hidden first button (`approvals_record`, `form.ap-answer > button.po-default`); Related's
  rows without a link (`span.po-rel-item`); `View::filtersOn()` / `onCount()` (the count of filters on, on a closed Show or More);
  `StockOpsController::unitsWay()`; the empty reports' `p.rp-asof`; `RD_INBOX none_kind`, `others_wait`, `see_all`.
- The words: `Words::RD_MATCH`, `RD_REPORTS`, `RD_INBOX`, `RD_SETTINGS`, `RD_HOME` (registered in `Words::GROUPS`); `MATCH` `to_match`, `find`,
  `units`, `units_of` say the artboard's words.
- Tests: `tests/Unit/RedesignCTemplatesTest.php` (the templates), `tests/Integration/UiKernel/RedesignCScreensTest.php` (the pages).

### The Items and Inventory pages on the approved redesign (`docs/decisions.md` RD-A1-RD-A9)

The artboards Items, Item, Inventory (Adjustments) and Counts (Stock counts) of the approved redesign of 30 Oct 2026, and the same simple list on
every other Items and Inventory page. Layout and view data only.

| Path | What |
|---|---|
| ONE Show (since the integration, RD-I8) | `$showMine($choices, $other)`: rd1's `details.show-menu` with the page's own link choices (label, href, current) in the group's place; `$other` said when none is shown |
| views `list_more` (+ `split`) | the list's own items in rd1's header More (`$head(…, menu: $bar)`): the "More filters" fold (a GET form `form.list-filters` of `selects` and `ticks`, `keep` as hidden fields), then `links`; the main button is the header's create button (`Sections::MAP` `new`); Stock counts draws `split` itself (`side:`, no create button: its main action is the bar's) with `extra` ("Open sheets") |
| views `item_cards`, `stock_ops`, `stock_counts`, `stock_count_sheets`, `stock_count_reviews`, `families`, `packs`, `pack_links`, `barcode_reviews`, `items_by_hand`, `repacks`, `stock_reservations`, `stock_movements`, `stock` | the lists: `$head(…, menu: $bar)`, `form.toolbar` (one search, the kept filters as hidden fields, `$showMine($show)`), the groups (`.doc-group` > `h3.grp-title` with the count as a figure, `.doc-board`), 3-5 columns |
| views `item` (+ `item_bar`) | the item page in sections: `section.item-strip`, `div.item-cols` > `div.item-main` (`section#card.item-details` with `div.facts-group.facts-<key>`, `section.item-moves` > `table.item-history`, the folds `details.it-fold#it-wh`, `#it-selling`, `#it-groups`, `#it-history`) + `aside.item-side` (`section.item-stores`, `section#barcodes` with `details.card-add` and `details.bc-change`, `section.item-suppliers`) |
| `src/Ui/Controller/ItemController.php` | `PARTS`, `NOTICE_PARTS`, `OLD_TABS`, `openPart()`; `facts()` (PRODUCT, BUYING, LEGAL), `storeRows()`; the view data `barcodeLines`, `supplierRows` |
| `src/Ui/Controller/StockOpsController.php` | `LIST_GROUPS`, `ADJUSTMENT_KINDS`, `weekStart()`, `groupNames()`, `showChoices()`, `bar()`; `listRow()`'s `kind_word`, `units_shown`, `units_dir`, `from`, `to` |
| `src/Ui/Controller/CountsController.php` | `views()` (Stock counts' Show), the boards' `bar`; `PLAN_TONES` (never counted grey) |
| `src/Ui/Words.php` | `INV_LIST`, `ITEM_PAGE` |

- CSS: the "rd2a" block at the end of `app.css` (`form.list-filters`, `table.stock-records td.chg`, `.count-more`, the item page's
  `.item-cols`, `.card-head`, `.card-link`, `dl.item-facts-grid`, `table.item-history`, `.side-row`, `.side-line`, `.side-sub`).
- A new Items or Inventory list: `$head(…, menu: $bar)` + `$showMine($show)`, the view data `show` and `bar` from its controller; no `div.tb-state`, no `rp-figs`,
  no `tr.grp-add`.
- Tests: `tests/Integration/UiKernel/InventoryRedesignScreensTest.php` (`assertSimpleList()` is the list's pin).

### Home's "Waiting for you" as a checklist in tabs (`docs/decisions.md` RD-H1-RD-H8; the owner, 31 Oct 2026)

| Path | What |
|---|---|
| `src/Ui/HomeTasks.php` | `GROUP` (card key => the sidebar section of the page its row opens), `GROUPS` (the tabs' order), `FOLD` (8 rows); `build()` sets each job's `line` and `urgent` (urgent first, then `RANK`); `checklist($jobs, $want)`: `total`, `tab`, `tabs` (key, label, count, href, current), `rows`, `more`, `none` |
| `src/Ui/Controller/DashboardController.php` | `checklist` for `home.php` from `?jobs=` |
| views `home` (the tab row `nav.tabs.hm-tabs` > `a.tab` with `span.count`; `details.hm-fold` > `summary`), `cards` (jobs: `ul.hm-check` > `li[data-card]` > `a.hm-job` with `span.hm-box[.urgent]`, `span.hm-job-text` > `span.hm-job-t` (+ `span.hm-urgent`) + `span.hm-job-l`, `span.hm-job-n`, `span.hm-job-go`; notes: `ul.hm-list.hm-notes` as before) | |
| `src/Ui/Words.php` | `TASK[key]['line']` (+ `line_no_rest`, `line_spot`), `RD_HOME` `kinds`, `all`, `jobs_list`, `urgent`, `more` |

- CSS: after the rd2c Home block of `app.css` (`.hm-tabs`, `.hm-check`, `.hm-job*`, `.hm-box`, `.hm-urgent`, `details.hm-fold`; the phone at 600 px).
- A new Home job: its words with a `line` in `Words::TASK`, its `RANK`, its `GROUP` (the section of the page it opens; `HomeTasksTest` checks it).

### "Confirm all ready" for ERPNext corrections (`docs/decisions.md` CA1-CA12; the owner, 31 Oct 2026)

| Path | What |
|---|---|
| `src/Queues/Corrections.php` | `readiness()` (open rows + `why`), `why()` (the rules in order, `NOT_READY`), `facts()`, `bigLimit()`, `lockedLimit()`, `confirmAll()` (one press: the run row first, `confirm(..., whenReady: true)` per id with the session's short lock wait, `BULK_MAX`, `BULK_SECONDS`, `BULK_LOCK_WAIT`, `BULK_FINAL_SECONDS`, the end row `RUN_END_ACTION`), `run()` (a press as saved, or as stopped: its marks `detail.booked.run`, CA22); `share()` and `BULK_WAITS` (one deadline, CA23); `LATEST_FIX_SQL` (rule f's guard, CA25); `list()` reads effects in batches (`effects()`, `fold()`); `confirm()`'s `$whenReady` (the item `FOR UPDATE`, the limit `FOR SHARE`) |
| `src/Auth/Csrf.php`, `src/Idempotency.php` | `Csrf::forForm()` (a form's own signature: the check page's ids, CA12); `Idempotency`'s key wait (constructor, default unchanged; CA15) |
| `src/Ui/Controller/StoreQueuesController.php` | `GET/POST /ui/queues/corrections/confirm-all`, `GET .../confirm-all/{id}` (`confirmAllCheck`, `confirmAllRun`, `confirmAllDone`); `confirmAllSignature()`, `CONFIRM_ALL_PAGE_SECONDS`; `confirmAllLine()`, `confirmAllWhy()`, `confirmAllRules()` |
| `src/Ui/Controller/InboxController.php` | `correctionsSplit()` when `?show=corrections`: the two groups, `confirmAll` (the button), `split` (the board's panel until a row is opened) |
| views `approvals_inbox`, `approvals_show` (`a.btn.ok.ap-confirm-all`), `approvals_split` (`article.card.ap-split`), `confirm_all` (`div.ca-page`, `section.card.ca-lines` > `div.ca-line` > `span.ca-dot.<tone>` + `span.ca-text` + `span.ca-fig`, `div.ca-says`, `form.ca-form`, `p.ca-actions`), `confirm_all_done` (`p.ca-status`, `section.card.ca-left` > `ul.ca-rows` > `li` > `span.ca-what` (`span.ca-t`, `span.ca-why`) + `a.ca-open`, `p.ca-saved`) | |
| `src/Ui/Words.php` | `CONFIRM_ALL` (groups, lines, `why_<code>`, `rule_<code>`, the check and done pages), `QUEUE_ERROR not_ready`, `AUDIT_ACTION count_review.confirm_all`, `SETTING` / `SETTING_HELP relay.correction_bulk_max_units` |
| `migrations/0054_correction_bulk_max_units.sql` | the setting `relay.correction_bulk_max_units` (100) and its baseline |

- CSS: the "ca" block at the end of `app.css` (the phone at 600 px).
- A new rule of Needs a look: its code in `Corrections::NOT_READY` at its place, its test in `why()`, its fact in `facts()` (read for many rows
  at once, and for one row under its locks), its `why_<code>` and `rule_<code>` words; `ConfirmAllUnitTest` checks every code has both.
- Tests: `tests/Unit/ConfirmAllUnitTest.php`, `tests/Integration/Queues/ConfirmAllTest.php`, `tests/Integration/Queues/Migration0054Test.php`,
  `tests/Integration/UiKernel/ConfirmAllScreensTest.php`.

### The nightly Confirm all (`docs/decisions.md` NC1-NC12; the owner, 1 Nov 2026)

| Path | What |
|---|---|
| `src/Queues/NightlyConfirm.php` | `tick()` (off / outside / busy / done / ran), `night()` (the window in UK time), `lockName()`, `settings()`, `runOf()`, `lastRun()`, `note()`, `line()` (the log line) |
| `src/Queues/Corrections.php` | `confirmNightly()` (the job's press: `NIGHTLY_JOB`, `NIGHTLY_SWITCH`, `NIGHTLY_SECONDS`), `isNightly()`, `authorise()` (the job's caller only inside `confirmNightly()`), `press()` (Confirm all's body, the run row's entity), `run()`'s `actor` and `night` |
| `bin/confirm_corrections_nightly.php`, `deploy/{staging,production}/*.cron` | the job and its cron line, every five minutes |
| `migrations/0055_nightly_confirm.sql` | `relay.nightly_confirm` (OFF), `relay.nightly_confirm_at` (04:30), `relay.nightly_confirm_max` (500) and their baselines |
| `src/Ui/Controller/ReferenceController.php`, views `settings` (`section.card.nc-last` > `span.nc-dot`, `span.nc-text`, `a.nc-open`, `span.nc-next`), `setting` | the Last night line; a switch's own words (`Words::SETTING_BOOL`, `Words::settingBool()`) |
| `src/Ui/Controller/StoreQueuesController.php` | a nightly run's done page for every holder of queues.corrections (`CONFIRM_ALL by_night`) |
| `src/Ui/Words.php` | `NIGHTLY`, `SETTING_BOOL`, the four rows' `SETTING` / `SETTING_HELP` |

- CSS: the "nc" block at the end of `app.css`.
- Tests: `tests/Unit/NightlyConfirmUnitTest.php`, `tests/Integration/Queues/NightlyConfirmTest.php`, `tests/Integration/Queues/Migration0055Test.php`,
  `tests/Integration/UiKernel/NightlyConfirmScreensTest.php`.

### The small screens (`docs/decisions.md` SS1-SS6; tracker CW-901, 906, 908, 910, 911; 1 Nov 2026)

| Path | What |
|---|---|
| `src/Catalogue/ItemCardList.php` | `where()`: a number of 6+ digits is also a barcode (`sku_barcode`, `Gtin::key`) |
| `src/Ui/SalesViews.php`, `src/Ui/Controller/SalesController.php` | `searched()` (order reference + the items' orders), `filters()` reads `q` (`SEARCH_ITEMS` 20); view `sales_orders` (`div.tb-search`) |
| `src/Ui/AnsweredToday.php`, `src/Ui/Controller/InboxController.php` | Approvals' `?show=answered`: one read a kind (`rows()`), the groups as the inbox draws them (rows with `href`); views `approvals_inbox`, `approvals_show` (a choice with no count) |
| `src/Ui/Controller/ByProductController.php` | New on the stores: All stores by default, `newOnEveryStore()` (`NEW_ALL_PAGES`), `first` (Match all new's store) |
| `src/Ui/Controller/SearchController.php`, `src/Ui/Context.php`, views `search` (`table.found-orders`), `layout` | orders by reference for `sales.view`; `findOrders` (the box's words) |
| `src/Ui/Words.php` | `INV_LIST items_search`, `CARDS search`/`none_search_text`, `SALE search`, `RD_INBOX answered*`/`outcome_*`/`by_*`, `RD_MATCH all_stores*`, `UI side_find_orders`, `SEARCH orders*` |

### The design gaps (`docs/decisions.md` DG1-; tracker CW-902, 903, 904, 909, 912, 905, 907; 1 Nov 2026)

| Path | What |
|---|---|
| `src/StockOps/StockOps.php` | `list()`: `net_units`, `line_reason` (DG2) |
| `src/Ui/Controller/ReportsController.php`, `src/Reports/ReportViews.php`, views `report_bar`, `report_value` | `xlsx()`, `sheet()`, `file()`, `slug()` (.csv/.xlsx), route `/ui/reports/{slug}.xlsx`; valuation `wh` (`valueByProduct`/`valueByBrand` `$warehouseId`); `details.rp-export` (DG7) |
| view `po_bar`, `public/ui/assets/app.js` | `button[data-print][hidden]` (`Words::ORDER paper_copy`); app.js shows it and calls `window.print()` (DG6) |
| `migrations/0057_report_stock_value.sql`, `src/Reports/ReportRefresh.php`, `src/Ui/DashboardTiles.php`, `src/Ui/Controller/DashboardController.php` | report_refresh `stock_value`/`items_with_stock`/`value_at`, `storeValue()`, tile `value` (teal), Today `deliveries_expected` (DG5); test `tests/Integration/Reports/Migration0057Test.php` |
| `src/Ui/ByProductContext.php`, `src/Ui/Queries.php`, `src/Ui/Controller/ByProductController.php`, view `by_product` | `coverageOf()` (store + match -> cov: `missing`, `none`, `on-<code>`), `productExtra()` (brand, kind, stock), `coverageAsked()`, `extraAsked()`, `Words::RD_MATCH_FILTER` (DG4) |
| `src/Ui/Controller/ItemController.php`, view `item` | `addSupplier()` `GET /ui/items/{id}/add-supplier`, `supplierChoices`, `details.card-add > form.add-supplier` (DG3) |
| `src/Ui/Controller/StockOpsController.php`, `src/Ui/Sections.php` | `ALL_PATH` `/ui/stock/adjustments/all`, `all()`; Show choice `kinds_all`; Sections page `adjustments_all` (DG1) |

### The valuation "As of" a past day and its PDF (`docs/decisions.md` AO1-AO6; tracker CW-914; 1 Nov 2026)

| Path | What |
|---|---|
| `src/Reports/ReportViews.php` | `at($end)` + `sources()` (the balances and report_item as of then, rules A-B, inside today's four reads), `bounded()` (session `max_execution_time`), `firstRecordDay()`, `AS_OF_MAX_MS` (AO7) |
| `src/Ui/Controller/ReportsController.php`, `src/Ui/Kernel.php` | `asof` (`pastDay()`, `endOfDay()`, `pageOf()`), `pdf()` + `valuePdf()` (`GET /ui/reports/stock-value.pdf`), 3024 -> `tooFar` |
| views `report_value` (input `asof`, `narrowed`), `report_bar` (`$pdf`) | the day in the line, the rule C note, the two messages; Words `RD_REPORTS as_of_label/as_of_note/too_far/before_records/export_pdf` |

### Copies of ERPNext purchase invoices (`docs/decisions.md` EC1-EC16; tracker CW-917; 4 Nov 2026)

| Path | What |
|---|---|
| `src/Invoices/ErpApiReader.php`, `ErpTransport.php`, `ErpHttpTransport.php` | the read-only ERPNext client: `changed()` (the filtered, paged list from the cursor), `invoice()`, `items()`, `fromConfig()` (app.env `erp_read_url` / `erp_read_key` / `erp_read_secret`); GET only, the transport injected |
| `src/Invoices/ErpInvoiceCopy.php` | the job: `run()` (off / the reasons check `assertReasons()` / at most `erp_copy.per_run` read / one transaction per invoice, a dry run rolled back), `cursor()`, `step()`, `plan()`, `resolve()` (relay, then sku_erp_item, then the Vape and Go listing), `reverseCopy()`, `prices()`, `relayRecheck()`, `normalise()` (ERPNext's invoice in CW's terms, its hash), `list()`, `logLines()`; `PROBLEMS` (`WAITS`, `SKIPS`) |
| `src/Documents/Documents.php` | `SYSTEM_JOBS`, `postBySystem()`, `reverseBySystem()`, `isSystemJob()` (EC4) |
| `src/Invoices/SupplierInvoices.php` | `createCopy()`; `current()` and `reverse()` refuse a copy (409 erp_copy); `header()`'s `credits_copy`; `list()`'s `origin` |
| `src/Invoices/SupplierInvoiceHandler.php` | `refuseStockOnCopy()` (409 copy_moves_stock); no value events, arrivals or Incoming for a copy; `content()` keeps `origin` for a copy |
| `src/Invoices/InvoiceMatch.php`, `InvoiceMath.php` | a copy matched against `erp_pi_line.relay_units` (`relayUnits()`), `not_booked` (EC9) |
| `src/Invoices/InvoiceInvariants.php` | V8 (EC10) |
| `src/Suppliers/Suppliers.php` | `createFromErp()` (EC11) |
| `src/Ui/Controller/InvoicesController.php`, views `invoices_from_erpnext`, `invoices`, `supplier_invoice` | `fromErpnext()` (`GET /ui/purchasing/invoices/from-erpnext`), the badge (`erp` of `listRow()`, `erpCopy` of `page()`), no cancel or credit on a copy |
| `src/Ui/Words.php` | `ERP_COPY`, `ERP_COPY_WHY`, `ERP_COPY_STATE`, `MATCH_WHY not_booked`, `INVOICE_ERROR erp_copy/credits_copy/copy_moves_stock/system_job_only`, the five settings' words |
| `bin/copy_erp_invoices.php`, `deploy/{staging,production}/*.cron` | the job (dry run by default; `--apply`, `--from`, `--limit`) and its cron line, every 30 minutes |
| `migrations/0060_erp_invoice_copy.sql` | `supplier_invoice.origin`, `erp_pi`, `erp_pi_line`, `erp_copy_run`, the reasons `erp_cancelled` / `erp_changed`, the settings `erp_copy.*` and their baselines |

- Tests: `tests/Integration/Invoices/ErpInvoiceCopyTest.php` (ERPNext answered by `tests/Support/ErpFakeTransport.php`, real relayed stock),
  `ErpCopyJobTest.php`, `Migration0060Test.php`, `tests/Integration/UiKernel/ErpCopyScreensTest.php`, `tests/Unit/ErpApiReaderTest.php`,
  `tests/Unit/ErpCopyUnitTest.php`.

### Settings › APIs: the ERPNext key on a page (`docs/decisions.md` AK1-AK12; branch `settings-apis`; 5 Nov 2026)

| Path | What |
|---|---|
| `migrations/0063_api_credentials.sql` | `api_credential` (one row per API, made here: `erp_read`), its CHECKs |
| `src/Admin/ApiCredentials.php` | `shown()` (never the key or the secret), `open()` (unseals, for the reader only), `save()`, `remove()`, `recordCheck()`, `url()`; settings.manage re-checked, version, audit without the key |
| `src/Invoices/ErpApiReader.php` | `fromConfig($config, $transport, $db, $box)`: the saved key first, else app.env; `check()` (ONE GET, a fixed word); `source()`, `base()`, `keyLast4()` |
| `src/Invoices/ErpHttpTransport.php`, `ErpAddressRefused.php` | the public-only mode for a saved address (look-up, global addresses only, pinned with `CURLOPT_RESOLVE`, no proxy) |
| `src/Ui/Controller/ApisController.php`, view `apis` | `GET /ui/system/apis` (system.view), `POST /ui/system/apis`, `/check`, `/remove` (settings.manage) |
| `src/Ui/{Kernel,Sections,Words}.php`, `ReferenceController::SETTINGS_SECTIONS` | the routes (the kernel takes a transport and an app.env for the tests), the Settings entry, `Words::APIS*` |
| `src/Schema/Grants.php`, `tests/Support/TestDb.php` | `api_credential` UPDATE-only columns; the test clean-up empties its row |

- Tests: `tests/Unit/ApiCredentialsUnitTest.php`, `tests/Integration/Admin/ApiCredentialsTest.php`, `tests/Integration/UiKernel/ApisScreensTest.php`,
  `tests/Integration/Migration0063Test.php`, `tests/Integration/Invoices/ErpCopyJobTest.php`.

### Reorder › Suggestions "Buy for N days" (`docs/decisions.md` BF1-BF12; branch `reorder-buy-for`; 4 Nov 2026)

| Path | What |
|---|---|
| `migrations/0061_reorder_buy_for.sql` | eleven input columns at the end of `reorder_line` (INSTANT, only while none is there), their back-fill from each row's stored line (only rows without them), the settings `reorder.buy_for_presets`, `reorder.buy_for_min_days`, `reorder.buy_for_max_days` and their baselines |
| `src/Reorder/ReorderList.php` | `filters()`' `buy_for`; `forDays()` (a line bought for N: ReorderMath with N in place of R, `buy_for`, `usual_review`); `lines()` applies it |
| `src/Reorder/ReorderLines.php` | `INPUTS`, `inputs()`; `page()` / `ids()` bought for N (`buyForSql()`, `PACKS_N`, `HINT_N`, `idsN()`: chosen, counted and ordered in SQL, `waiting`), `lines($ids, $days)` |
| `src/Reorder/ReorderRefresh.php` | writes the inputs with each line; a row whose stored inputs are not its line's is written again |
| `src/Reorder/ReorderMath.php` | `VALUE_MAX_E4`, `value()`: a line's cost exact up to £100 trillion and held there above it (BF13) |
| `src/Reorder/DraftPos.php`, `ReorderSettings.php` (`buyFor()`), `Explain.php`, `src/Ui/ReorderWhy.php` | drafts store N's suggestion (422 `bad_buy_for` outside the range); the range and presets; the maths and the Why say "bought for N days (you chose)" |
| `src/Ui/Controller/ReorderController.php`, view `reorder`, `public/ui/assets/app.css` (`.tb-buyfor`, `input.tb-days`) | the choice and the typed number (`buy_for`, `buy_days`; `buyFor()`, `daysWords()`, `buyForOptions()`), the figure strip's line, the draft form's `buy_for`, the CSV |
| `src/Ui/Words.php`, `src/Settings.php` | `REORDER_BUY_FOR`, `WHY cover_buy_for`, `REORDER_ENGINE_ERROR bad_buy_for`, the three settings' words; `Settings::RULES` |

- Tests: `tests/Unit/ReorderBuyForUnitTest.php`, `tests/Integration/Reorder/ReorderBuyForTest.php` (the stored list for N, SQL = ReorderMath on 400
  random lines, drafts, the refresh's inputs), `tests/Integration/UiKernel/ReorderBuyForScreensTest.php`, `tests/Integration/Migration0061Test.php`.
  The EXPLAIN on 20,000 lines (BF9) is a scratch tool kept out of the repository: `/root/cw_work/runs/bf_explain_scratch.php`.

### The lines of a document as a standard grid, the site's keys, and square-ish corners (`docs/decisions.md` KG1-KG37; branch `doc-key-grid`; 6 Nov 2026)

The order's and the supplier invoice's page (and, later, the sales invoice's) share ONE grid: a No. column, rows one line high on a
computer, the empty line last (its Item box the product box, `combo()`), every box of every line edited in place, lines added and removed
with no reload, Save sent without leaving the page, ERPNext's layout, and every POST of the page sending all lines at once. The site has
ONE layer of keys (one table, one listener) and a panel of them on every page.

| Path | What |
|---|---|
| `src/Ui/DocGrid.php` | the server's half, shared: `FIELD` (`new_lines`: JSON `[{si \| sku (+u), line?, q, p}]`, one field however many lines; `line`: the saved line it takes the place of), `read()` (strict on a save: 400 `bad_form`; lenient to draw a page again), `rows()`, `view()`, `order()` (where each line goes: a replacement in its line's place), `rowOf()` (a refusal's row), `amount()`, `stock()` (each item's current stock, one query: KG34) |
| `src/Ui/Controller/PurchaseOrdersController.php` | `create` / `lines`: `gridLines()` (kept + new in `DocGrid::order`), FormOnce `ui.po.grid`; the supplier box on a draft (`supplier_changed`, `unpriced()`); `editedLines()`; `gridVat()`; `productChoice()` |
| `src/Ui/Controller/InvoiceOnePage.php`, `InvoicesController::editedLines` (`$nos`) | the same for the invoice (`gridLines()` by `goodsLine()` / `goodsLineFor()`, FormOnce `ui.invoice.grid`); `apply(..., $to)`: another supplier by `changeSupplier()` |
| `src/Ui/Controller/PoAddNew.php` | `NEW_ITEM`, `newItemLine()`: "+ Add new item" by the script (KG21), the item and the supplier's pack, never the document; answers the `po_new_item` fragment |
| `src/PurchaseOrders/PurchaseOrders.php` | `resolve()`'s choices carry `last_pack_price`; `makeItem()` (shared by `addNewItem()` and KG21); `saveDraft()` moves the lines to another supplier (`repoint()`, `moveLines()`, KG30) |
| `src/Invoices/SupplierInvoices.php` | `goodsLine()`, `goodsLineFor()`, `appendLines()`, `changeSupplier()` + `repointLines()` (KG30) |
| `src/Ui/Context.php` | `newDoc()`: Ctrl+B's new document of the page (who may make one) |
| views `purchase_order_edit`, `invoice_edit` (the form `form.kg-doc[data-kg-editor]`, its sections, the grid `table.kg-grid[data-kg-grid]`), `doc_head_bar` (the actions in the head; `po_head_more`, `pi_head_more` its "..." rows), `po_grid_line`, `pi_grid_line`, `doc_grid_words` (the grid's words as `data-kg-*`), `doc_grid_tools` (Add row, Add several, + Add new item, Delete, Download / Upload), `doc_grid_keys` (Undo, the short hint, "All keys (?)"), `pi_posting` (the posting date and time), `po_new_item` (KG21's fragment), `layout` (the panel "Keyboard shortcuts"), `purchase_order`, `supplier_invoice` (`table.kg-view`) | |
| `public/ui/assets/app.js` | the keys' layer (`var kb`, `KEYS`, the one listener), `fragment()` (`SENT`: the only two things ever posted by fetch), the supplier box (the question on a change, KG30), `docGrid(table, box)` (to "(the lines' grid ends here)"), the posting time's block |
| `public/ui/assets/app.css` | block "kg" (to "end kg"): the grid, the head bar, the sections and fields, the strict grid (KG28), the panel, the radius tokens (KG12, KG29) |
| `src/Ui/Words.php` | `DOC_GRID`, `KEYS` (each key's words), `KEYS_KBD` (each key as printed: a computer's, a Mac's) |
| "Make it final now?" (KG36) | `InvoiceOnePage::CONFIRM` (`post_now_confirmed=1`: the ONLY way an invoice is made final now from its editor; sent by the button of `pi_final_ask` and of `pi_head_more`, with no `action`); without it and without a posting time the post is refused 422 `confirm_final_now` (the question drawn open); `InvoiceOnePage::POSTING` (the posting fields every step carries); `data-kg-ask-final` (the question, `div.kg-confirm.kg-final-ask`, drawn `hidden`), `data-kg-confirm-now` (its answer), `data-kg-ask-cancel`; pack C's `/{id}/post` asks the same for a supplier invoice (KG37). "How its goods come in" (KG37): no form of its own, its choices `form="pi-form"` and its Save `form="pi-form" formaction=".../receiving"` (`div.record.kg-how`), so the posting fields go with it script or not; `linesFit($lines, $stamps)` counts its duty stamps |

**Every key** (`KEYS` in `app.js`; Mac: Cmd for Ctrl, Option for Alt; letters by `ev.code`):

| Key | Where | Does |
|---|---|---|
| Tab / Shift+Tab | the lines | the next / last box (in the item box with a choice marked: takes it) |
| Enter | a line's box | the next box; the last box of the last line: the empty line's item box |
| Up / Down | a line's box | the same box of the line above / below |
| Ctrl+Enter, Alt+N, Insert (no Mac key) | the lines | a new line: the empty line's item box |
| Ctrl+Delete, Cmd+Backspace (Mac), Alt+R | the lines | remove the line ("Line 3 removed." Undo) |
| Alt+U; Ctrl+Z when not in a box | a lines page | Undo the last removal |
| Ctrl+D | a line's box | fill down from the line above |
| Alt+C | the item box, the supplier box | "+ Add new item" / "+ Add new supplier" with what was typed (who may) |
| Ctrl+S | a lines page | Save / Save as draft, without leaving the page; never Confirm or make final |
| Esc | a box | shut the dropdown, then leave the box; the panel: shut it |
| Ctrl+B | orders, invoices | a new order / invoice (its link: the unsaved guard asks) |
| Ctrl+G; / when not typing | every page | the page's search box, else the sidebar's find |
| Ctrl+P | a saved order | its PDF (elsewhere the browser prints) |
| ? when not typing; Ctrl+/ | every page | the panel "Keyboard shortcuts" |
| Up / Down, then Enter | the orders' and invoices' lists | mark a row, open it |
| a letter, a figure or # when not typing | New take-out | the scan box takes it: a label scanned with the cursor in no field (SC4) |

Never taken: Ctrl+N / T / W / Tab, Ctrl+Shift+N / T / Delete, Alt+D / E / F, the F keys, Delete or Backspace alone.

**The grid's contract** (what a new page, such as the sales invoice's, gives to reuse it): a `form[data-kg-editor="<kind>:<id|new>"]`
(`data-kg-address`: a new document's draft address after its first save) holding a `table[data-kg-grid]` with `data-kg-max`,
`data-kg-max-qty`, `data-kg-min-qty`, `data-kg-remove` (a saved line's remove field, `%d` its number) and the words (`doc_grid_words`);
each line a `tr[data-kg-row]` (saved: `data-kg-line`, `data-kg-upp`, `data-si`/`data-sku`/`data-u`/`data-name`/`data-code`/`data-pack`/
`data-their`, VAT `data-kg-vat` + `data-kg-rate`, `data-kg-e2`; new: `data-kg-new`), its number `[data-kg-no]`, its boxes
`input[data-kg-cell]` (`item`, `qty`, `price`, `amount`, `upp`, `words`), its amount `[data-kg-amount]`, its x `[data-kg-x]`, its tick; the
empty line `tr[data-kg-empty]` holding the product box (`input[data-po-pick]`); a `<template data-kg-row>`; the form's
`input[data-kg-field]`; `[data-kg-swap-part]` parts the ajax save puts in place; the totals' `[data-kg-total]`, `[data-kg-vat-rows]`,
`input[data-kg-delivery]`; the partials `doc_grid_tools`, `doc_grid_keys`, `doc_head_bar`. On the server: `DocGrid::read()` / `view()` /
`order()` / `rowOf()`, and the page's own `gridLines()`.
The purchase order's draft draws the same contract on its paper (`docs/decisions.md` LP1-LP8: `purchase_order.php` with `po_paper_head`,
`po_paper_lines`, `po_paper_line`, `po_paper_foot`, `po_cards`; the form also `.kg-paper`, its boxes `input.kg-flat`, its head bar
`po_bar` with `editor`): their code and the pack in the item's line (`[data-kg-their]`, `[data-kg-pack]` inside `.kg-sub`), the pack
figures under the packs box (`[data-kg-units][data-words]`, `data-kg-pack-of` on a line without a supplier item), the totals a `dl`
(`[data-kg-vat-rows]` on it, a VAT code a `div[data-kg-vat-row]` drawn before `[data-kg-vat-end]`; `[data-kg-total="vat"]`). The old
one-page form stays while `po.draft_look = form`. A line without a price (`docs/decisions.md` SP7-SP10): `[data-kg-need]` ("Type the price") in the price
cell, `td.kg-noprice`; `data-kg-offer` / `-offer-put` on a new line (what CW put in: the exact price of one unit, "100000/3", the choice's `data-unit`; the box's text), `data-kg-copied` on one copied from the line above whose price is not typed over; the form's hidden
`prices_from` (whose prices its lines hold: the page's Confirm asks for a Save when the supplier box is another); Confirm's question is
`po_free_ask` (`input[data-po-free]`, field `free`, the stamp of `PurchaseOrders::freeStamp()`: one hash a line, `-` between). JS: `run_kg.js` with `page({ kind: 'po', paper: true })` (lookpaper's copy of the harness,
`/root/cw_work/lookpaper_20261118/js_harness/`).
Who is here on a draft order (`docs/decisions.md` LV18-LV25, setting `live.mode`): the element the script starts on carries `data-live`
(the poll's address), `data-live-tab`, `data-live-v`, the rhythm `data-live-*-ms` and every word `data-live-<code>` (partial `live_attrs`,
`Words::LIVE`); `live_here` under the title; a saved line `tr[data-uid]`, its boxes `[data-live-cell]`, the head's `[data-live-box="h:…"]`.
app.js block "live" (`// live drafts` … `// (live ends here)`); colours `.who-c1`…`.who-c8`. JS: `run_live.js`
(`/root/cw_work/presence2_20261119/js_harness/`, `runs/presence2_js.sh`).
Each box saved by itself (`docs/decisions.md` LS1-LS14, `live.mode = on`, the paper's editor only): the form also carries `data-live-save`,
`-head`, `-doc`, `-confirm`, `-e`, `-retry-ms`, `-me`; a saved line `data-rev`, `data-by`, `data-by-name`; the head's boxes `data-live-field` and
`data-live-base`; the bar `[data-live-status]` beside Save; the warnings `[data-live-notes]`. The fragment `po_live` (`data-live-fragment="po:<id>"`,
parts `[data-live-part]`: header, lines, foot, notes, history, events, conflict; `live_conflict` with `button[data-live-choice]`,
`[data-live-safe]`). In app.js the grid hands each change to `kb.live` (set by the block's part `saving()`), the block uses the grid's
`kb.liveGrid`; `fragment()` sends the third kind (`[data-live-fragment]`). Two timers in the block (the poll's chain, the save's retry), each
set in one place. JS: `run_save.js` (and `run_kg.js`'s section "live") in `/root/cw_work/livesave_20261119/js_harness/`, `runs/livesave_js.sh`.

- Tests: `tests/Integration/UiKernel/DocKeyGridScreensTest.php` (lines in one post, FormOnce, conflicts, the limit, refusals on their row,
  without the script, the head bar, "+ Add new item"'s route, a saved line's item changed in place, the posting time, the keys' pages, the
  supplier changed on a draft order and invoice), `UiUnitTest::testTheDocumentLinesAreOneKeyboardGridOnTheOneDropdown` (one engine, one
  layer, no browser key), `testEveryCornerIsSmallAndNoneIsOval`, `testTheAssetsNeedNothingFromOutsideAndNoEval` (`SENT`),
  `WordsTest::testTheLinesGridNamesItsKeysInWords`. The script was driven in node with a minimal DOM (`/root/cw_work/runs/kg_js_harness/`,
  outside the repo: copy it into the worktree as `tools/kg_js/` for a run through the slot runner, `/root/poone_js/node` on cw-test, and
  remove it).

### Goods received as a standard grid (`docs/decisions.md` GW1-GW10; branch `gi-key-grid`; tracker CW-920 part 1; 7 Nov 2026)

A delivery's draft page uses the grid's contract (above) and the site's keys: its lines `table.gi-lines.kg-grid[data-kg-grid]` (the No.
column, `data-kg-cell` boxes, `data-kg-keyer`, `data-kg-count`, `data-kg-from`, `data-kg-max`, the words of `doc_grid_words` and
`data-gi-added` / `data-gi-more` / `data-gi-their`), its form `form.gi-form[data-kg-editor="grn:<id>"]` (`data-gi-notice`), the keyer's
`new_lines` (`input[data-kg-field]`) and `form_key`, a `<template data-kg-row>` of `gi_grid_line`, `doc_grid_keys` with the page's keys.

| Path | What |
|---|---|
| `src/Receiving/GoodsReceipts.php` | Add's rules shared: `resolveScan()` (what Add would add for a scan or words, read only), `newLine()` (this supplier's pack switched on, or an item not joined, packs of u), `merge()` (the same purchase gets the packs); `addLine()` / `addChoice()` / `addResolved()` use them |
| `src/Ui/Controller/ReceivingController.php` | `lines()`: `new_lines` (DocGrid::read), FormOnce `ui.grn.grid` around the look + save when there are new lines, `savedAddress()`, the refusal's row (`DocGrid::rowOf`, `gridBad`); `saveAll(..., $new, &$keys)`, `withNewLines()`; `choices()` (`GET /ui/receiving/{id}/products`, the scan box's fragment); `onePage()`: `newRows`, `newJson`, `formKey`, `gridKeys`, `pageNotice` |
| views `receipt_edit` (the grid), `gi_grid_line` (a new line, the template), `gi_products` (the scan box's choices, `data-gi-fragment`), `receipt` (`table.kg-view`), `doc_grid_keys` (`$kgKeys`), `doc_bar` (a button's `keys`), `layout` (`data-kb-key` on the keys' panel rows) | |
| `public/ui/assets/app.js` | `SENT` / `FRAGMENTS` (the delivery's form and its scan box's route), `kgToast` / `kgHold` (shared with docGrid), the Goods in block: `giWire(root)`, `giScanPlain()`, `giGrid(form)` (to `giSwap`), `giSwap(form, part)` |
| `public/ui/assets/app.css` | block "gw" (to "end gw") |
| `src/Ui/Words.php` | `DOC_GRID k_scan`, `kbd_scan`; `GI grid_added`, `grid_more`, `remove_new`; `RECEIPT_ERROR not_found_kept`, `grid_packs`, `unknown_supplier_item` |

- Tests: `tests/Integration/UiKernel/GoodsInGridScreensTest.php`, `UiUnitTest::testTheGoodsInPagesFollowTheApprovedDesign` (the grid's hooks),
  the route in `testEveryRealRouteHasADeliberateAccessLevel`, `UiSecurityTest` (sign-in). The script driven in node: `/root/cw_work/runs/gw_js_harness/`
  (`run_gw.js` the delivery's, `run_kg.js` the order's and the invoice's; outside the repo: copy them into the worktree as `tools/gw_js/` for a
  run through the slot runner, `/root/poone_js/node` on cw-test, and remove them; `runs/gw_js.sh` does it).


### The adjustment grid on the site's keys (`docs/decisions.md` AJ1-AJ8; branch `adjust-key-grid`; tracker CW-920 part 2; 9 Nov 2026)

The quick adjustment screen (AG) on the grid's keys and its save without reload: `form.aj-form[data-aj-grid][data-kg-editor="adj:new|adj:<id>"]`
(a draft's `data-kg-address`; `data-aj-notice`; `data-kg-conflict` after a version conflict; the words `data-saving`, `data-saved`,
`data-save-failed`, `data-removed` from `DOC_GRID`), `doc_grid_keys` under the lines. Its cells are NOT `data-kg-cell` (AG5's own keys).

| Path | What |
|---|---|
| `public/ui/assets/app.js` | `SENT` (`/ui/stock/adjustments/new`, `/<id>/grid`), `leaving(form)` (the leave guard, for forms put in place), the quick adjustment block: `removeRow` / `putBack` / `forgetUndo`, `fromAfter`, `drawAll` (bulk), `canSend` / `ajaxSave` / `swapIn`, `kb.grid` (its `keys`), `rowOf` |
| `src/Ui/Controller/StockOpsController.php` | `gridVars(..., $docId)` (`editor`, `address`, `notice`, `conflict`), `page()` (the grid's notice and conflict) |
| `src/Ui/views/stock_adjust_grid.php` | the form's marks and words, `aria-keyshortcuts`, `doc_grid_keys` |
| `public/ui/assets/app.css` | the `.aj-` block: 32 px boxes, the No. column, `.aj-lines > .kg-status, .kg-keys` |

- Tests: `tests/Integration/UiKernel/AdjustGridScreensTest.php`, `UiUnitTest::testTheAssetsNeedNothingFromOutsideAndNoEval` (SENT). The script in
  node: `/root/cw_work/runs/ajk_js_harness/` (`run_aj.js`; with `run_kg.js` and `run_gw.js`; `runs/ajk_js.sh` copies them in as `tools/ajk_js/`
  for a run on cw-test and removes them).

### The reason a new adjustment opens on (`docs/decisions.md` AJ9-AJ13; branch `adjust-open-reason`; tracker CW-920 part 2, step 2; 10 Nov 2026)

The setting `stock.adjust_opens_on` (Settings > Rules and numbers > "Stock records"): the reason "Why, for every line" opens on for a new
adjustment. A setting that names a reason has the rule `reason_use` in `Settings::RULES` and is a `<select name="value">` on its page and in
its row of the list (never a box to type a code in), shown by the reason's name everywhere. To add another such setting: the row (a
migration, with its baseline), `'<key>' => ['reason_use' => '<use>']`, its words (`Words::SETTING`, `SETTING_HELP`; a new key prefix needs a
`SETTING_TOPIC`); the screens need nothing more.

| Path | What |
|---|---|
| `migrations/0065_adjust_opens_on.sql` | the row ("data_correction", provisional) and its version-1 baseline |
| `src/Settings.php` | `RULES['stock.adjust_opens_on']` (`reason_use`), `checkRule` (the refusal), `reasonChoices($use)` (code => name, the Reasons order); `change()` takes a key only as it is stored, letter for letter (another case: `unknown_setting`) |
| `src/Ui/Controller/StockOpsController.php` | `gridTop($ctx, $reasons, $wanted)`: typed (`''`, "Choose…" from a refused form, too) / the draft's first line, the setting, `GRID_REASON` (the fall-back); "None" chooses nothing |
| `src/Ui/Controller/SettingsController.php` | `choices($ctx, $key, $held)` (None, the reasons offered, a held value "(not offered now)"), `hint()`, `page()` (`shown`, `choices`) |
| `src/Ui/Controller/ReferenceController.php`, `src/Ui/views/settings.php` | the row's `choices`: a select in the row, the value by name for who only looks |
| `src/Ui/views/setting.php` | the `$choices` branch of the form |
| `src/Ui/ConfigWords.php` | `history()` builds the names (code => name) for a `reason_use` setting; `changes` / `state` / `settingValue` take them as an optional last parameter; `coded()` adds the short codes where two reasons of one name would read as no change |
| `src/Ui/Words.php` | `SETTING`, `SETTING_HELP`, `SETTING_TOPIC['stock']`, `SETTING_EDIT` (`reason_use`, `reason_none`, `reason_gone`, `reason_coded`) |
| `public/ui/assets/app.js` | the quick adjustment block: `chooseFor`, `say`, `renumber` (the "Choose a product on line N." words go and move with their line), `swapIn` (`say('')`) (AJ13) |

- Migration `0065_adjust_opens_on.sql`: the setting `stock.adjust_opens_on` ("data_correction"). No reason is changed by it; which reason the
  page opens on is set on the screens (or `bin/settings.php`), and "Count difference" is offered on stock corrections on Settings > Reasons.
- Tests: `tests/Integration/UiKernel/AdjustOpensOnTest.php`, `tests/Integration/StockOps/Migration0065Test.php`. Both change seed rows
  (`reason_code`, `app_setting` are kept by `TestDb::clean`) and put them back themselves. The script in node:
  `/root/cw_work/runs/aor_js_harness/` (`run_aj.js` sections 29 and 30; with `run_kg.js` and `run_gw.js`; `runs/aor_js.sh` copies them in as
  `tools/aor_js/` and removes them; `runs/aor_full.sh <tag>` runs everything).

### Doubtful stock (`docs/decisions.md` DS1-DS9; branch `stock-doubt`; migration 0066; 12 Nov 2026)

Inventory › Doubtful stock: the items of a store whose stock figure is in doubt, loaded from a list, checked on the shelf one at a time. "Save
count" books a one-line count sheet through `CountSheets` (open, setQuantities, post) in the same transaction as the row's answer, under the
key `doubt:<id>`.

| Path | What |
|---|---|
| `migrations/0066_stock_doubt.sql` | `stock_doubt`; UNIQUE (`channel_id`, `open_sku_id`): one open row per store and item; CHECKs of an answered and a cleared row |
| `src/Counts/StockDoubt.php` | `readFile` (the list's six columns), `batch`, `order`, `quantity` (pure); `plan` / `load` (the loader); `count` ("Save count"), `dismiss` ("Not needed"); `open`, `checked`, `stores`, `openCount`, `answered` (the page) |
| `bin/doubt_load.php` | `--store --csv --batch [--apply]`: a dry run by default; exit 1 when the list is refused (nothing written) |
| `src/Ui/Controller/DoubtController.php` | `index` (To check: store, why, search, 50 a page, the line after an answer), `checked`, `count` (the barcode guard, then the range), `dismiss`; each form carries `store`, `why`, `q`, `page` back |
| `src/Ui/views/stock_doubt.php`, `stock_doubt_checked.php` | the board (`table.stack.board.doubt-list`, `doubt-checked`); per row one plain form and More › Not needed |
| `src/Ui/Sections.php`, `Context.php` | the entry `doubtful` (pages `doubtful`, `doubtful_checked`; keep `store`), the badge `stock_doubt` (who may post CNT) |
| `src/Ui/HomeTasks.php`, `HomeCounts.php` | the fact and line `doubt` (doc.CNT.post; rank 69; group inventory) |
| `src/Ui/Words.php` | `DOUBT`, `DOUBT_WHY`, `DOUBT_STATE`, `DOUBT_NOTICE`, `DOUBT_ERROR`; MENU / SEGMENT / MENU_HELP / BADGE / PAGE_INTRO / TASK / AUDIT_ACTION entries |
| `src/Schema/Grants.php` | `stock_doubt` in `NO_DELETE` |

- Tests: `tests/Unit/StockDoubtUnitTest.php`, `tests/Integration/Counts/StockDoubtTest.php`, `Migration0066Test.php`, `DoubtLoadCliTest.php`,
  `tests/Integration/UiKernel/DoubtfulStockScreensTest.php`. Runner: `/root/cw_work/runs/doubt_run.sh`, `doubt_full.sh <tag>`.

### Each box of a draft order saved by itself (`docs/decisions.md` LS1-LS14; branch `live-save`; migration 0072; 19 Nov 2026)

`live.mode = on`: the paper's editor saves one line or one head box at a time; `presence` (or `off`) keeps the whole-form Save (the undo).

| Path | What |
|---|---|
| `migrations/0072_live_save.sql` | `document_line.rev`, `changed_by`, `changed_at`; `draft_change`; the setting `housekeeping.draft_change_keep_days` |
| `src/Documents/Documents.php` | `setLines()` keeps or moves a line's version (`$keys`/`$oldKeys`: the module's own part of a line); `changeLine`, `appendLine`, `replaceLinesLive`, `changeHeaderLive` (no version check, no audit: the module records), `ensureUids`, `notDraft` |
| `src/PurchaseOrders/PurchaseOrders.php` | `setLine`, `addLineLive`, `removeLine`, `restoreLine`, `setHeaderField`, `lineMarks`; the refusals `line_conflict`, `line_gone`, `field_conflict`, `line_exists`, `nothing_to_restore`, `not_draft` (with who) |
| `src/Live/LiveChanges.php` | the draft_change rows, the hour's audit row (`po.live_edit`), `since`, `history`, `group`, `done` (an op key) |
| `src/Documents/DraftChanges.php` | `last()` reads draft_change too (by the document's version) |
| `src/Ui/Controller/LiveController.php`, `PurchaseOrdersController::liveView/linesData`, `src/Ui/LiveSaveWords.php` | `GET …/live/doc` (passive), `POST …/live/line`, `…/live/header`; the fragment's data; the words of a refusal, a change, the History card, Confirm |
| `src/Ui/views/po_live.php`, `live_conflict.php`, `po_history.php` | the fragment, a refusal with its choices, the History card (also under the paper) |
| `src/Ops/Housekeeping.php` | the nightly part `draft_change` (a final document's rows after the keep days) |

- Tests: `tests/Integration/PurchaseOrders/LiveLinesTest.php` (section 5's table, in place vs whole save, the audit hour, the clean-up),
  `LiveLinesRaceTest.php` (two workers, `po_worker.php` ops `live_*`), `tests/Integration/UiKernel/PoLiveScreensTest.php`,
  `tests/Integration/Migration0072Test.php`, `tests/Unit/LiveSaveUnitTest.php`, `UiUnitTest`, `WordsTest`. Runner: `/root/cw_work/runs/livesave_run.sh`,
  `livesave_full.sh <tag>` (the parts one after another); JS `runs/livesave_js.sh`.

### Who is here on a draft order, the server half (`docs/decisions.md` LV1-LV12; branch `live-presence`; migration 0070; 18 Nov 2026)

The poll of an open draft order and the rule that it keeps no session alive. Nothing is drawn yet (step 3b); `live.mode` is off by default.

| Path | What |
|---|---|
| `migrations/0070_live_presence.sql` | `document_line.uid` (UNIQUE with document_id), `document.next_line_uid`, `draft_presence`, the backfill of drafts' line ids, the settings `live.*` |
| `src/Live/Presence.php` | `beat` (one poll), `input`, `settings` / `settingsFrom`, `needsWrite`, `isHere`, `goneAfter`, `pollMs`, `colours`, `forget`, `newTab`; the reads as constants (`DOCUMENT_SQL`, `ROWS_SQL`, `SETTINGS_SQL`) |
| `src/Ui/Controller/LiveController.php` | `POST /ui/purchasing/orders/{id}/live` (purchasing.view, passive) |
| `src/Ui/Route.php`, `Router.php`, `Kernel.php`, `src/Auth/Sessions.php` | `Route::$passive`, `Router::add(..., passive: true)`, `Sessions::resolve($token, $touch)`: a passive request touches the session only with `active=1` |
| `src/Ui/Context.php` | `json()`: the only JSON answer of /ui |
| `src/Documents/Documents.php` | `setLines()` carries a line's `uid` and gives new ones (`takeUids`, `giveUids`); `lineUids()` for the page |
| `src/Ui/Controller/AuthController.php`, `src/Ops/Housekeeping.php` | the sign-out removes the session's rows; the nightly part `draft_presence` (rows older than a day) |
| `src/Settings.php`, `src/Ui/Words.php`, `src/Schema/Grants.php` | the rules, words and topic ("Working together") of the four settings; `next_line_uid` in `UPDATE_COLUMNS['document']` |

- Tests: `tests/Unit/PresenceUnitTest.php`, `UiUnitTest` (the passive flag, the route's access), `tests/Integration/Migration0070Test.php`,
  `tests/Integration/Live/PresenceTest.php`, `tests/Integration/UiKernel/LivePresenceScreensTest.php`, `UiSecurityTest::testThePollOfADraftOrderOverHttp`
  (slot ui), and the line ids through each type's service: `Documents/LineUidTest`, `PurchaseOrders/PoLineUidTest`, `Invoices/LineUidsInvoicesTest`,
  `StockOps/StockOpLineUidTest`, `Handovers/HandoverLineUidTest`, `Counts/CountLineUidTest` (`tests/Support/LineUids.php`). Runner:
  `/root/cw_work/runs/presence_run.sh`, `presence_full.sh <tag>`.

### Profit on every order, step 1 (`docs/decisions.md` PR1-PR155; branch `profit`; migrations 0074, 0075; 20-21 Nov 2026)

| File | What |
|---|---|
| `migrations/0074_profit.sql` | `order_snapshot`, `sale_order`, `sale_line`, `sale_parcel`, `item_cost`, `item_cost` / `item_cost_event` (`timeline`: an item's history in force, written again in time order when an event comes late), `item_cost_document` (the documents the cost job read whole), `profit_day`, `profit_item_day`, `profit_job`; five `profit.*` settings; the `profit.view` row of role_permission; `finance` in `staff_role.role`; `ix_erp_pi_line_sku` on erp_pi_line |
| `migrations/0075_profit_queue.sql` | `order_snapshot_queue`: per order the snapshot waiting for the money job (body, version, hash, seq); `order_snapshot` holds the one worked out (PR95, PR113) |
| `src/Profit/SnapshotBody.php` | the contract's checks and the normalised body (`parse`, `hash` without the version); no free text (PR96: numbers, fixed words; a delivery method or service name only from `SERVICE_NAMES`, PR155); the four ids in the connector's real shapes (`ORDER_REF`, `LINE_ID`, `VARIANT_ID`, `PARENT_REF`, PR153); `checkJsonShapes` |
| `src/Profit/ProfitMath.php` | the money rules (ex VAT, a line, its cost, margin) and the moving average (`receive`, `correct`, `remove`, `step`, `fold`), `operation` / `lowestLevel` (the fewest on hand between whole operations), `receiptPrice` (a receipt line of a final invoice), `spread`, `e4` |
| `src/Profit/OrderSnapshots.php` | `accept` (the API: stored and queued, one short transaction), `applyQueued` (the money job), `store` (both at once: bulk, tests), `apply` (order, lines, parcels, re-sends, day summaries), `recompute` (with a cost override) |
| `src/Profit/ProfitDays.php` | `orderShare` (THE definition), `change` (the snapshot's increments), `rebuild` / `compute` / `differences` (a store's day from the rows; the check), `snapshot` (one consistent read) |
| `src/Profit/CostEngine.php`, `ItemCosts.php`, `ProfitSettings.php` | the buying price: `plan` / `seed` (the start), `run` (deliveries, invoices, credits, reversals), `rebuild` (an item's history again, in time order, as its next timeline), `landed`, on hand in commit order (`onHandAt`, `onHandBefore`); the price at a moment; the settings |
| `src/Profit/PendingCosts.php`, `ReturnsSweep.php`, `MoneyReturns.php`, `SnapshotImport.php`, `ErpSalesImport.php`, `RecostSales.php`, `ProfitViews.php` | the sales that waited for the cost job; units back in stock (`run`, nightly `reconcile`; a money channel's by state, RW2, RW3); the bulk files; ERPNext's cost at sale; the re-cost; the screens' reads |
| `src/Api/Controller/OrderSnapshotController.php`, `src/Api/Request.php` | `PUT /v1/orders/{ref}/snapshot` (any mode; 256 KB, kept before the body is read: `Request::body($max)`) |
| `src/Ui/Controller/ProfitController.php`, `src/Ui/views/profit_*.php` | the Profit section (profit.view): summary, by day, by product, by order (+ one order), no buying price |
| `bin/seed_item_cost.php`, `refresh_item_cost.php`, `import_order_snapshots.php`, `import_erp_sales_cost.php`, `recost_sales.php`, `rebuild_profit_days.php`, `apply_order_snapshots.php` | the tools (README of build/A: the order to run them on live); their cron lines in `deploy/{production,staging}/cw-*.cron` (PR112) |
| `src/Auth/Permissions.php`, `src/Admin/RolePermissions.php`, `src/Ui/Controller/AccessController.php`, `src/Settings.php`, `src/Ops/Cli.php` | `LOOK_ONLY` (finance only looks, PR111); the VAT setting's rule (PR109); `Cli::BUSY` and `tryLock($waitSec)` (PR98) |

- Tests: `tests/Unit/ProfitMathTest.php`, `tests/Integration/Profit/*Test.php` (the build's and each Codex round's, `*ReviewR{1,2,3,4,5,6}Test`, `ProfitToolsReviewR5Test` runs the bin tools),
  `tests/Integration/ApiKernel/OrderSnapshotRouteTest.php`, `tests/Integration/UiKernel/ProfitScreens*Test.php` (`ProfitScreensReviewR5Test`, `R6Test` too), `tests/Integration/Migration0074Test.php`;
  the final review's: `tests/Unit/ProfitFinalReviewUnitTest.php`, `tests/Integration/Profit/FinalReview{Snapshot,Cost,Tools}Test.php`, `tests/Integration/Profit/RollbackReleaseTest.php` (the undo's recipe);
  the second final review's (PR130-PR151): `tests/Unit/ProfitFinalReview2UnitTest.php`, `tests/Integration/Profit/FinalReview2{Cost,Snapshot,Tools}Test.php`,
  `tests/Integration/UiKernel/ProfitScreensFinalReview2Test.php` (a delivery line's units take one invoice's price: `CostEngine::claimsOn` / `shares`; a delivery
  taken back leaves at the price it carries: `adjustmentOn`; a chain of replacements: `OrderSnapshots::rootOf` / `descendants`; each order's failure counted and
  named: `PendingCosts::failed` / `summary`, profit_job rows `pending_costs`, `returns`, `returns_check`); the Codex check of that round's (PR152):
  `tests/Unit/ProfitCodexR11UnitTest.php`, `tests/Integration/Profit/CodexR11{Cost,Snapshot}Test.php`, `tests/Integration/UiKernel/ProfitScreensCodexR11Test.php`
  (a delivery line's places: `CostEngine::layoutOn` / `shares` / `freeHere`, what an event really moved: `applied`); the last fix round's (PR153):
  `tests/Unit/ProfitIdShapesUnitTest.php`, `tests/Integration/Profit/IdShapesAndEarlyReadTest.php`, `tests/Unit/ProfitUndoScriptsBehaviourTest.php` (runs
  `deploy/production/profit_undo_b.sh` and `profit_drain_jobs.sh` on the stubs of `tests/fixtures/deploy_stubs/bin` and `.../profit_undo`); the third final
  review's (PR154): `tests/Unit/ProfitFinalReview3UnitTest.php`, `tests/Integration/Profit/FinalReview3{Cost,Release,Api,Snapshot}Test.php`,
  `tests/Integration/MigratorTest.php` (the migration's metadata-lock wait: `Migrator::LOCK_WAIT_SEC`) and the undo test's new cases (a delivery's FIFO layer:
  `CostEngine::layerHere` / `ProfitMath::lowestLayer`; the live feed's boundary: `OrderSnapshots::OUT_OF_RANGE` / `firstReservation` /
  `beforeFirstReservation`; the carriers' codes: `SnapshotBody::ROYAL_MAIL_CODES`; `RecostSales::ALL`); the last fix round's (PR155):
  `tests/Unit/ProfitFinalReview4UnitTest.php` (the service names: `SnapshotBody::SERVICE_NAMES`; bin/migrate.php's grants inside the Migrator's run), two
  more `MigratorTest` cases (`Migrator::migrate($then)`: the step keeps the bounded lock wait) and two more undo cases (www-data reads the whole rollback
  release: the `runuser` stub's `find PATH ! -readable -print -quit`, its working directory as GNU find needs it; the API's and the sign-in
  page's probes: the `profit_undo/curl` stub) and Codex r14's (undo B from root's own directory, curl's exit counted, the sign-in page);
  `PermissionsTest`, `RoleMapTest`, `SectionsTest`, `ReportsUnitTest`, `Admin/RolePermissionsTest`, `Staff/Migration0069Test` know the new job, its
  permission's row and section. Runner: `/root/cw_work/runs/profit_run.sh`,
  `profit_full.sh <tag>` (its last part runs tests/Integration/Profit and Migration0074Test, which part C's list does not name).


## Parcel2Go (CW-1160, 0085; docs/decisions.md PGL1-PGL12)

| Where | What |
|---|---|
| `src/Profit/Parcel2Go.php` | the service: `run()` (the 10-minute job: recent labels, tracking numbers, the baskets' invoices, the money placed again), `store()` (a basket's invoice as ONE bill, guarded write), `place()`, `import()` (the export), `switchOn/Off`, `undoAll`, `retryRefused`, `status`, `health` |
| `src/Profit/P2gApi.php`, `P2gHttp.php`, `CurlP2gHttp.php`, `P2gKey.php`, `P2gKeyDrop.php` | the read-only client (`CALLS`, `public-api` token), the key file (root:root 0600), the key page's drop and the job's take |
| `src/Profit/P2gInvoice.php`, `P2gPdfText.php`, `PdftotextText.php`, `P2gCsv.php` | the strict readers: the basket invoice (the real layout), its text (pdftotext as nobody), the My Orders export |
| `src/Profit/P2gInvariants.php` | DB13-DB18 (from `DeliveryInvariants::check`) |
| `bin/p2g_pull.php`, `deploy/*/cw-*.cron` | the job and its two cron lines (per account) |
| `src/Ui/Controller/Parcel2GoController.php`, `views/profit_parcel_{labels,keys}.php` | Profit > Delivery bills > Parcel2Go and its write-only key page |
| `tests/Unit/P2g{Api,Csv,Invoice}Test.php`, `tests/Integration/Profit/Parcel2GoTest.php`, `tests/Integration/UiKernel/Parcel2GoScreensTest.php`, `Migration0085Test` | the tests (Parcel2Go never called: `tests/Support/{P2gFixtures,FakeP2gHttp,FakePdfText}.php`) |


## New take-out's scan bar, driven key by key (CW-1308; docs/decisions.md SC1-SC15)

No PHP test runs `app.js`. **Required after every change of its blocks `bond-easy` or `scan-take-out`, and before they go live:** the run below, all of it, with
`0 failed`. It types what a scanner types into the page the real kernel drew and reads the cursor, the lines, the units and what was saved.

| Where | What |
|---|---|
| `tools/bond/js/BondScanServeTest.php` | the server: the real kernel on a TEST schema, HTTP on 127.0.0.1:18738 (in no suite, run by its path): `CW_SECONDS=420 php vendor/bin/phpunit tools/bond/js/BondScanServeTest.php`. Red when the kernel logged a program error |
| `tools/bond/js/scan.js`, `client.js` | the run: `CW_JSDOM=<jsdom's folder> node tools/bond/js/scan.js [sections]` (node 18, jsdom 22; `CW_PORT`, `CW_APP` for another port or app.js), on the same machine or through a tunnel to that port; a fresh server for each full run. Then `curl http://127.0.0.1:18738/__stop` |


## The staff chat (CW-1271, 0105; `docs/decisions.md` CH1-CH75)

| Where | What |
|---|---|
| `migrations/0105_staff_chat.sql` | seven tables (chat_conversation, chat_message, chat_file, chat_read, chat_upload, chat_file_gone, chat_ticket), the team room, six settings `chat.*` |
| `src/Chat/ChatPolicy.php` | the owner's constants (KEEP_MONTHS 12, EDIT_MINUTES 10), Q1 / Q2 switches, the paces and limits, the settings read |
| `src/Chat/ChatAccess.php` | THE reader of chat rows for a person: the visibility fragment bound [me, me] by position, the 12-month rule |
| `src/Chat/ChatPeople.php`, `ChatStore.php`, `ChatPoll.php`, `ChatView.php` | who is a chat person; send / edit / delete / read under the conversation's lock; the poll and history in one REPEATABLE READ snapshot; a message as the page gets it |
| `src/Chat/ChatTickets.php` | single-use 60 s download tickets (POST /ui/chat/ticket; the file route serves only a ticket: CH44) |
| `src/Chat/ChatFiles.php`, `ChatLinks.php`, `ChatRetention.php`, `ChatErrors.php`, `ChatWidget.php` | the folder, sniff and Office check, storing, thumbnails (GD only), downloads; CW numbers (with `src/Ui/DocLinks.php`); the nightly 12 months (Housekeeping); the code-only error boundary; the page frame's one statement |
| `src/Ui/Controller/ChatController.php` | the ten routes (`ROUTES`), all `Route::ANY`, listed in `Kernel::LIMITED_ANY`; `livePart()` for `LiveController::beat` |
| `src/Ui/views/chat_widget.php`, `public/ui/assets/app.js` block "chat" (to "(chat ends here)"), `app.css` section "chat" | the widget; the live block reaches it as `chatOf()` |
| `tests/Unit/Chat{Fence,Unit}Test.php`, `tests/Integration/Chat/*`, `tests/Integration/Migration0105Test.php`, `tests/Support/ChatTestCase.php`, `tests/Support/chat_worker.php` | the tests; ChatTestCase gives each test its own marked 0700 folder through `CW_CHAT_DIR` and removes it by name |
| `tools/chat/js/run_chat.js`, `tools/chat/js/dom.js` | the JS harness: `node tools/chat/js/run_chat.js public/ui/assets/app.js` (node 18; on the test box `/root/poone_js/node`) |
| `tools/chat/b1_probe.php` | B1: what finfo (and ChatFiles::classify) says about a folder of probe files |

Rules for anyone changing it: nothing outside src/Chat (and 0105) names the seven tables; only ChatAccess selects a text or a file's name; a new
user of src/Chat is added to ChatFenceTest's list with its reason; every chat refusal has its words in Words::CHAT_ERROR; no audit row, no
FormOnce; a new chat route goes in ChatController::ROUTES, Kernel::LIMITED_ANY and OwnerViewRoutesTest's hand list.
