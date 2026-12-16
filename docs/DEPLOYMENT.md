# Render Docker and Supabase deployment

The local installation continues to use XAMPP MariaDB. Render uses a separate Supabase PostgreSQL database. This procedure does not copy, migrate or alter your existing MariaDB data. Public CSS, JavaScript, fonts and SVG assets are served directly; there is no frontend build or CDN dependency.

## Review migrations before the first deployment

Do not deploy until you have reviewed and approved these forward-only migrations:

- `2026_12_14_000001_add_postgres_compatibility_guards.php` calls `App\PostgresCompatibility::apply()`. On PostgreSQL only, it adds case-insensitive unique indexes, unsigned-range and nonnegative ID/counter checks and widens unsigned 16/32-bit application fields to suitable PostgreSQL signed types. It does nothing on MariaDB. Existing values that violate a constraint stop the migration; they are never repaired automatically.
- `2026_12_14_000002_enable_postgres_application_rls.php` calls `App\PostgresRls::enable()`. On PostgreSQL only, it enables RLS without policies on public application tables, including Laravel infrastructure tables. Extension-owned tables are excluded. Existing policies cause a refusal for review, rather than being deleted. It does nothing on MariaDB.

Both down methods refuse reversal. Full SQL construction is in the two named application helpers. No application database migration was run during preparation. Automated tests passed on dedicated MariaDB and PostgreSQL test databases; PostgreSQL exercises the constraints and RLS, and MariaDB exercises their no-op branches.

The historical adjustment-sequence migration retains its original schema definition. Its read-only maximum-reference initializer now uses a cursor, PHP regular expression and BCMath instead of MySQL REGEXP/UNSIGNED SQL. This is necessary before later migrations can run on a fresh PostgreSQL database; an already-applied migration is not rerun on your MariaDB installation.

For each public table added later, add a forward-only migration that calls `App\PostgresRls::enable()` after creating it. Do not disable RLS or add public API policies merely to make Laravel work. Laravel connects as the database owner through the pooler, which bypasses RLS; browser Data API clients using anon/authenticated roles have no application-table policies. Never expose the database password or a privileged Supabase API key to a browser.

## 1. Create Supabase

1. Sign in at https://supabase.com/dashboard and select **New project**. Select your organization, a project name and a nearby region. Generate and retain a strong database password privately.
2. Wait until the database is ready. Open **Connect**, then select **Session pooler**. Use its exact host, database and username. Session pooling uses port **5432** and a username shaped like `postgres.[PROJECT-REF]`. Copy the displayed values into Render environment variables, not a committed file.
3. Use the session pooler for an IPv4 connection. Do not substitute the direct database hostname or the transaction pooler port 6543. Set `DB_SSLMODE=require`.
4. Free projects may pause after inactivity. If connection attempts fail, open the Supabase dashboard, check project status and select **Resume project** if paused. Wait until it is ready before redeploying.

This deployment creates a new empty inventory with two users. It does not import your school demonstration or real MariaDB records. A later data transfer requires a separately reviewed import.

## 2. Prepare the application key

On your own machine, in the project folder, run:

```powershell
php artisan key:generate --show
```

Copy the output directly into Render's secret `APP_KEY` field. Do not commit it, paste it into a chat, or regenerate it on every deployment. Keep this key stable across deployments. The command prints a new key without changing your local environment file.

## 3. Create the Render service

1. Push the reviewed deployment files to the repository. In Render select **New > Web Service**, connect GitHub and select `jmelicor545094-debug/md_it14`.
2. Select branch **main**, runtime **Docker**, Dockerfile `./Dockerfile`, repository root as the root directory, and the **Free** instance type. Leave the Docker command unset; the image entrypoint starts Apache. Do not use `php artisan serve` in production.
3. Add all variables below in **Environment**. Secret values belong only in Render. The committed `render.yaml` contains keys with `sync: false`, never values.
4. Set health check path **/health**. Enable automatic deployments on commits to main. Alternatively use **New > Blueprint** and select `render.yaml`; enter the same values when prompted. Existing Blueprint services may require manual Environment updates for newly added secret keys.
5. Review the migrations above, then select **Create Web Service**. The entrypoint waits for the database, caches configuration/routes/views, runs only `migrate --force`, and invokes the deployment seeder. It never resets a database.

| Variable | Value to enter |
| --- | --- |
| APP_NAME | Davao MedCare Inventory System |
| APP_ENV | production |
| APP_DEBUG | false |
| APP_KEY | Newly generated secret; keep private |
| APP_URL | https://YOUR-SERVICE.onrender.com |
| LOG_CHANNEL | stderr |
| DB_CONNECTION | pgsql |
| DB_HOST | Exact Session pooler hostname from Connect |
| DB_PORT | 5432 |
| DB_DATABASE | postgres, or the exact database shown in Connect |
| DB_USERNAME | Exact pooler username, including project reference |
| DB_PASSWORD | Your private Supabase database password |
| DB_SSLMODE | require |
| SESSION_DRIVER | database |
| CACHE_STORE | database |
| QUEUE_CONNECTION | sync |
| MAIL_MAILER | log |
| DEMO_ADMIN_PASSWORD | Private strong password, 12 to 72 bytes |
| DEMO_STAFF_PASSWORD | Different private strong password, 12 to 72 bytes |

Render supplies `PORT`; Apache listens on it as a non-root user. Do not add a hardcoded port override. PHP includes PDO PostgreSQL/MySQL, BCMath, GD, ZIP, mbstring, XML, intl and fileinfo. Composer dependencies are installed without development packages. The image serves the existing offline assets.

The production seeder locks the sequence row and checks application tables in a transaction. It creates only `admin` (Administrator) and `staff` (Inventory Staff) with hashed environment passwords when all business tables are empty. Missing, short or overlong passwords stop initial seeding without partial users. Laravel migration/sequence/session/cache infrastructure does not count as business data. Any existing users or inventory cause seeding to be skipped; a redeploy never overwrites accounts. Changing a password variable later does not reset an existing account. The local DemoSeeder remains local/testing-only and refuses weak production logins.

## 4. First deployment checks

1. Open `https://YOUR-SERVICE.onrender.com/health`: expect HTTP 200 and `{"status":"ok"}`. A database failure returns only HTTP 503 and `{"status":"unavailable"}`; no credentials or data are exposed.
2. Sign in as `admin` using the strong Render password, then as `staff` using its separate password. Verify each role's existing menus. The passwords are not the local admin/admin and staff/staff defaults.
3. Create initial catalog data through existing authorized screens if needed. Download Stock summary Excel, print a report, check the theme and Table/Charts controls, and check Activity log. Staff must see only their own activity entries. Staff Delivery history/export access remains unchanged.
4. Confirm successful exports are audited and the missing-library/extension case still shows the friendly report error. Excel uses temporary files while generating and streams the response; it does not keep permanent exported files.
5. Check Supabase public application tables have RLS enabled and no policies. Read-only checks in its SQL editor:

```sql
SELECT schemaname, tablename, rowsecurity
FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename;
SELECT schemaname, tablename, policyname
FROM pg_policies WHERE schemaname = 'public' ORDER BY tablename;
```

Extension-owned tables can differ. Application tables must have RLS enabled. Keep the owner connection server-side; owner access intentionally bypasses RLS.

Free Render services sleep after inactivity; allow time for a cold start and refresh once the instance is healthy. Filesystem changes are ephemeral. Sessions and cache are in Supabase, assets are in the image, and the app has no permanent upload feature. Mail is logged, not delivered; keep service logs private because mail logs can contain reset links. Large workbooks may exceed free-tier resources: narrow the date range and retain row caps. No unlimited memory/time settings are used.

## 5. Test on a separate PostgreSQL database

These tests rebuild ONLY a database ending in `_test`. Never point them at the Supabase application database. MariaDB continues using `phpunit.xml` and `davao_medcare_inventory_test`.

1. Run `php --ini` and enable `extension=pdo_pgsql` in that loaded PHP configuration (usually `C:\xampp\php\php.ini`). Confirm `php -m | Select-String '^pdo_pgsql$'`. Keep the PostgreSQL DLL dependencies supplied with your matching XAMPP PHP distribution.
2. Install/start Docker Desktop. In a **new PowerShell window**, run:

```powershell
Set-Location 'C:\Users\Administrator\Desktop\IT14 FILES\davao-medcare'
composer install
$testPassword = Read-Host 'Temporary PostgreSQL test password' -AsSecureString
$env:PG_TEST_PASSWORD = [System.Net.NetworkCredential]::new('', $testPassword).Password
$env:DB_PASSWORD = $env:PG_TEST_PASSWORD
docker compose -f compose.pgsql-test.yaml up -d --wait
php vendor/bin/phpunit --configuration phpunit.pgsql.xml
node --test "tests/Browser/*.test.cjs"
```

The profile forces localhost port 5433, user postgres, database `davao_medcare_inventory_test`, and SSL disable for this local test container only. Production remains SSL require. Passwords are passed in process environment, never committed. Run these full database suites sequentially; concurrent large-export checks can exceed the time budget on this machine. Use a fresh terminal for MariaDB tests so the temporary PostgreSQL password is not inherited:

```powershell
php artisan test
```

The shared test guard verifies both the configured name and the actual connected database before RefreshDatabase. PostgreSQL runs the same Feature/Unit suite, including expiry, valuation, search, reports and export checks. Query compilation tests alone do not prove PostgreSQL execution.

To check the production build on a machine with Docker:

```powershell
docker build -t davao-medcare:render .
docker run --rm --entrypoint php davao-medcare:render -m
```

Do not use production credentials for tests. Do not run a destructive schema/reset command on either application database.

## Troubleshooting

| Symptom | Check and next step |
| --- | --- |
| Database connection refused | Supabase project active/resumed; Session pooler host/5432; exact project-qualified username; password in Render. |
| SSL connection failure | DB_SSLMODE=require and pooler details; never disable production SSL to suppress an error. |
| Health check unavailable | Wait for startup/cold start, then inspect the named deployment stage in private Render logs. No secrets are printed by the startup handler. |
| HTTP 500 with debug off | Inspect private logs, APP_KEY validity, correct HTTPS APP_URL and migrations. Keep APP_DEBUG=false; never share full environment output. |
| Missing PHP extension or Excel library | Check image build logs and Composer platform requirements; redeploy the Docker image. Existing Excel guard remains friendly. |
| Migration failure | Review constraint violations, schema permissions and migration name. Repair only through a separately reviewed forward migration; never reset an installed database. |
| Duplicate case-insensitive text | PostgreSQL LOWER indexes reject existing case-fold collisions. Review conflicting rows; no automatic rewriting is performed. |
| Large export fails | Choose a shorter date range. Free-tier memory is finite; do not set unlimited limits. |
| Login fails after changing password variables | Existing users are intentionally preserved. Use the app's existing password management/reset process. |

PostgreSQL uses LOWER/ILIKE for case-insensitive equality/search; costs remain decimal plus BCMath, Laravel timestamps use UTC and Manila display/business dates; PostgreSQL explicitly uses UTC. The local MariaDB session timezone is not changed, so historical TIMESTAMP values are not silently reinterpreted. Check legacy server/session timezone before any separately approved data transfer. PostgreSQL BIGINT IDs/counters retain a signed 64-bit maximum; generated IDs remain positive and no existing IDs are rewritten. PostgreSQL locale-specific accent folding and ordering are not guaranteed to match MariaDB's Unicode collation; verify unusual accented names on the PostgreSQL test environment before importing any real dataset.

## Security checklist

- Strong distinct account and database passwords; no weak demo production seed.
- Secrets only in Render environment; no environment files or private keys in GitHub or Docker context.
- APP_DEBUG=false, HTTPS APP_URL, secure HttpOnly SameSite=Lax cookies, trusted production proxy and SSL database connection.
- RLS enabled without public policies on application tables; no privileged browser keys.
- Stable private APP_KEY; rotate any password/key ever exposed, with an appropriate session/encryption recovery plan.
- Review forward migrations before deployment; retain backups. Local MariaDB data is not transferred or changed by this guide.

Official references: [Render Docker](https://render.com/docs/docker), [Blueprint](https://render.com/docs/blueprint-spec), [free services](https://render.com/docs/free), [Supabase connections](https://supabase.com/docs/guides/database/connecting-to-postgres), [RLS](https://supabase.com/docs/guides/database/postgres/row-level-security), [project pausing](https://supabase.com/docs/guides/platform/free-project-pausing).

## Selecting the PostgreSQL test profile

Use exactly `php vendor/bin/phpunit --configuration phpunit.pgsql.xml`. Calling PHPUnit directly avoids the duplicate `--configuration` option added by the Artisan test wrapper. The startup banner must name phpunit.pgsql.xml. Neither profile enables stop-on-failure.

Each profile forces EXPECTED_TEST_DB_DRIVER (pgsql for PostgreSQL, mysql for MariaDB). The bootstrap checks the declared driver and `_test` name; before RefreshDatabase, TestCase also checks the actual connection driver and actual database name. A cached or overridden connection using the wrong driver is refused. Never run tests against an application database. The PostgreSQL profile defaults to port 5433; an explicit process DB_PORT can select a different isolated local test server.

## Optional fictional Davao sample data

All supplier names, recipient units, supply desks and street names in this generator are fictional. Real Davao district/locality names provide geographic context only. The data does not describe real facilities, companies, brands or people. Contacts use example.com and the requested clearly fake (082) 555-01xx format. No TINs, licenses, real persons, controlled medicines or prescription drugs are generated.

Back up the target database first with `pg_dump` (and confirm the dump completed successfully). Posted application records are retained by design: there is no sample-data cleanup/delete command, and this feature never resets the database. For local MariaDB, use your normal MariaDB backup tool before writing. The application does not itself run a backup or restore.

### Settings and guarantees

Edit the constants at the top of `database/seeders/MedcareDavaoSampleDataSeeder.php`: CATEGORIES=6, SUPPLIERS=8, ITEMS=40, TRANSACTIONS=200, PURCHASE_ORDERS=3, DAYS_BACK=60. RANDOM_SEED fixes the transaction choices. Supported catalog sizes are 3–6 categories, 1–8 suppliers, and 6–40 items; expand the lists before requesting more. At least 3 purchase orders and sufficient transaction slots are required. Additional orders cycle ordered / partial / received. More than 3 categories are mapped to their dedicated groups; omitted groups use Medical consumables. Dates are anchored to the current Manila day, so different run days produce shifted dates. Existing app-generated IDs, SKUs and ULIDs remain application-generated; fixed randomness does not promise identical identifiers across databases.

The defaults select six named categories, eight named suppliers, and forty named items, reusing category/supplier name matches read-only and skipping item name/SKU matches without changing them. Existing categories with other names remain intact; therefore global totals can exceed six. Every matching existing item ID is reported, and the generated item is skipped even when multiple item names match. Inactive categories are retained read-only and their generated items are skipped; inactive suppliers are excluded from new movements. Only new sample items receive movements; existing items, costs, batches, users and transactions remain untouched. Normal application sequence counters advance when new records are created. At least six new items, including a stocked expiry-tracked item, must remain after reuse; otherwise generation rolls back with a safe failure.

There are exactly 200 NEW stock movements in a default successful run, including linked order receipts, three adjustments and two issue reversals. The default three orders finish ordered, partially received and received. The new sample items include three positive low-stock items and one item with zero stock; their batches include one already-expired batch (retained after a small disposal adjustment), near-expiry stock and longer-dated stock. These scenario counts concern the generated sample subset, not pre-existing data. Only eligible batches are issued by the application's FEFO/FIFO logic; acquisition cost and valuation use the application's BCMath workflow.

The existing active `admin` account is required; the generator never creates or resets users. All actions use that administrator through the actual catalog and posting controllers/services, including adjustment review/confirmation and order status/receiving. Standard readable Activity log descriptions are retained. The generator uses the current app references (ULID references for receipts, issues, orders and reversals; sequential ADJ references for adjustments); no short reference format is imposed.

One outer transaction holds the existing SKU-sequence singleton lock, serializing concurrent sample runs and rolling back partial business data on failure. The final `davao_sample_seeded_v1` activity entry is the completion marker. A second run prints `already seeded` and creates nothing. Do not delete or edit this marker to force reseeding. Database identity sequences may retain gaps after rollback; that is normal. No migrations, raw business inserts, schema changes, deletes or truncation are performed by the generator. Item SKU generation uses the existing non-reservation path and does not purge reservation records.

### Local preview, write and read-only verification

Run these from the project folder against the intended application database, never a `_test` database:

```powershell
Set-Location 'C:\Users\Administrator\Desktop\IT14 FILES\davao-medcare'
php artisan medcare:seed-sample-data
# Review the plan and complete a backup before the next command.
php artisan medcare:seed-sample-data --force
php artisan medcare:seed-sample-data --check
```

Without `--force`, the command only prints a plan and refuses to write. Direct `db:seed --class=MedcareDavaoSampleDataSeeder` also writes nothing. `--check` only reads: it checks batch balances and nonnegative stock, Available <= On hand, item and total decimal valuations, transaction audit coverage and duplicate references, then prints row counts. Unrelated existing integrity problems are logged as warnings and do not block generation. Strict checks cover the new sample items, batches, transaction audit entries, values and references only. The default preview exit is success because it is a valid dry run; failures return a nonzero exit code without echoing credentials or exception contents.

### Render one-time opt-in

1. Back up Supabase with `pg_dump` and verify that backup before enabling the opt-in.
2. Deploy the reviewed code, with the usual production variables already configured. Do not enable sample seeding on a database you did not intend to populate.
3. In the Render service's Environment page, add `SEED_SAMPLE_DATA` with value `true` and save/redeploy. No secret values belong in Git or this guide. The existing startup migrations and empty-install account setup still run as before; sample generation itself never migrates anything.
4. Startup checks the completion marker. Only when the flag is boolean true and the marker is absent does it call `medcare:seed-sample-data --force`. Its output is captured; startup logs only `Fictional sample data ready.` on success. Failure stops startup with the existing short, sanitized stage message.
5. Verify the counts below and sign into the application to inspect Transactions, Purchase orders, Expiry watch and Activity log.
6. Remove `SEED_SAMPLE_DATA` from Render and save/redeploy. The persisted marker also prevents repeat generation if the variable is accidentally retained. It is not enabled in render.yaml and is off by default.

### Alternative: temporary PowerShell connection to Supabase

Use a fresh PowerShell window with the project dependencies and PHP PDO PostgreSQL enabled. Read the exact Session pooler connection details from Supabase Connect. The script stores connection values only in the current process environment, not an environment file. It uses a temporary *nonexistent* config-cache path so local cached MariaDB configuration cannot override the temporary connection. It does not generate or change APP_KEY.

Ensure PostgreSQL's `pg_dump` is on PATH (or replace it with its full executable path). The backup contains database records; keep it private. Never pass a password as a command argument, paste it into chat, print the environment, or commit it.

```powershell
Set-Location 'C:\Users\Administrator\Desktop\IT14 FILES\davao-medcare'
$sampleEnvNames = @('APP_CONFIG_CACHE','DB_URL','DB_CONNECTION','DB_HOST','DB_PORT',
    'DB_DATABASE','DB_USERNAME','DB_PASSWORD','DB_SSLMODE',
    'PGHOST','PGPORT','PGDATABASE','PGUSER','PGPASSWORD','PGSSLMODE')
$samplePrior = @{}
foreach ($sampleEnvName in $sampleEnvNames) {
    $samplePrior[$sampleEnvName] = [Environment]::GetEnvironmentVariable($sampleEnvName,'Process')
}
try {
    $env:APP_CONFIG_CACHE = Join-Path $env:TEMP ('medcare-sample-no-cache-'+[guid]::NewGuid()+'.php')
    $env:DB_URL = ''
    $env:DB_CONNECTION = 'pgsql'
    $env:DB_HOST = Read-Host 'Supabase Session pooler host'
    $env:DB_PORT = '5432'
    $env:DB_DATABASE = Read-Host 'Database name shown in Connect'
    $env:DB_USERNAME = Read-Host 'Session pooler username shown in Connect'
    $samplePassword = Read-Host 'Database password' -AsSecureString
    $env:DB_PASSWORD = [System.Net.NetworkCredential]::new('', $samplePassword).Password
    $env:DB_SSLMODE = 'require'
    $env:PGHOST = $env:DB_HOST
    $env:PGPORT = $env:DB_PORT
    $env:PGDATABASE = $env:DB_DATABASE
    $env:PGUSER = $env:DB_USERNAME
    $env:PGPASSWORD = $env:DB_PASSWORD
    $env:PGSSLMODE = 'require'
    $sampleBackup = Join-Path $env:TEMP ('medcare-before-samples-'+(Get-Date -Format 'yyyyMMdd-HHmmss')+'.dump')
    pg_dump --format=custom --file $sampleBackup
    if ($LASTEXITCODE -ne 0) { throw 'Backup failed; do not seed.' }
    pg_restore --list $sampleBackup | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Backup listing failed; do not seed.' }
    php artisan medcare:seed-sample-data
    if ($LASTEXITCODE -ne 0) { throw 'Preview failed.' }
    # Review preview and verify the backup before typing WRITE.
    $sampleDecision = Read-Host 'Type WRITE to post the fictional sample data'
    if ($sampleDecision -eq 'WRITE') {
        php artisan medcare:seed-sample-data --force
        if ($LASTEXITCODE -ne 0) { throw 'Sample generation failed safely.' }
        php artisan medcare:seed-sample-data --check
        if ($LASTEXITCODE -ne 0) { throw 'Read-only verification failed.' }
    }
} finally {
    foreach ($sampleEnvName in $sampleEnvNames) {
        [Environment]::SetEnvironmentVariable($sampleEnvName,$samplePrior[$sampleEnvName],'Process')
    }
    if ($samplePassword) { $samplePassword.Dispose() }
    $samplePassword = $null
    $samplePrior.Clear()
}
```

`pg_restore --list` checks that the dump is readable; it is not a substitute for a separately tested restore procedure. Do not run this script with transcript/command tracing enabled. Closing the temporary terminal also discards its process-only environment. A `_test` target is refused even with `--force` outside the actual PHPUnit runner; merely setting APP_ENV=testing does not bypass the guard.

### Verify in Supabase SQL Editor (read-only)

Run counts before and after generation. Existing data remains, so compare the deltas rather than assuming the whole database equals the requested sample counts.

```sql
SELECT 'categories' AS table_name, COUNT(*) AS rows FROM public.categories
UNION ALL SELECT 'suppliers', COUNT(*) FROM public.suppliers
UNION ALL SELECT 'items', COUNT(*) FROM public.items
UNION ALL SELECT 'stock_batches', COUNT(*) FROM public.stock_batches
UNION ALL SELECT 'inventory_transactions', COUNT(*) FROM public.inventory_transactions
UNION ALL SELECT 'transaction_lines', COUNT(*) FROM public.transaction_lines
UNION ALL SELECT 'purchase_orders', COUNT(*) FROM public.purchase_orders
UNION ALL SELECT 'purchase_order_lines', COUNT(*) FROM public.purchase_order_lines
UNION ALL SELECT 'activity_logs', COUNT(*) FROM public.activity_logs
UNION ALL SELECT 'users', COUNT(*) FROM public.users;

SELECT id, action, created_at,
       json_array_length((details::json)->'transaction_ids') AS sample_transactions,
       json_array_length((details::json)->'item_ids') AS new_sample_items,
       json_array_length((details::json)->'order_ids') AS sample_orders
FROM public.activity_logs WHERE action = 'davao_sample_seeded_v1';

SELECT t.type, COUNT(*) AS sample_movements
FROM public.inventory_transactions AS t
JOIN public.activity_logs AS a ON a.action = 'davao_sample_seeded_v1'
WHERE t.id IN (SELECT value::bigint FROM json_array_elements_text((a.details::json)->'transaction_ids'))
GROUP BY t.type ORDER BY t.type;

SELECT o.status, COUNT(*) AS sample_orders
FROM public.purchase_orders AS o
JOIN public.activity_logs AS a ON a.action = 'davao_sample_seeded_v1'
WHERE o.id IN (SELECT value::bigint FROM json_array_elements_text((a.details::json)->'order_ids'))
GROUP BY o.status ORDER BY o.status;
```

Expect one marker, 200 sample movements and 3 sample orders at default settings. The order statuses should each have one sample row. Activity-log growth exceeds 200 because catalog creation, movements and order actions audit themselves. Run `--check` for application-level balances, valuation and audit verification. No elevated browser key, public policy, or RLS change is required.

### Automated checks

Tests use only guarded `_test` databases. Run `php artisan test`, then (sequentially) `php vendor/bin/phpunit --configuration phpunit.pgsql.xml` with the isolated PostgreSQL test connection described earlier. New coverage includes dry-run immutability, configured defaults, scenarios, historical FEFO replay, unchanged existing demo records, idempotence, audit descriptions, failure rollback, identity guards and a test-only real-name exclusion list. Do not use the application database to run these tests.


## Sample-data diagnostics and collision handling

Start with `php artisan medcare:seed-sample-data` (read-only). The checklist uses [DB], [ADMIN], [CONFLICT], [INTEGRITY] and [IDEMPOTENCY], with OK/FAILED states and WARNING for unrelated legacy problems. Review all lines before adding --force. A missing administrator role is distinguished from inactive administrator accounts; the command selects an existing active administrator without changing accounts or permissions.

Each item-name collision reports the generated name and existing ID and skips the generated item. An occupied candidate automatic SKU also skips that generated item and reports the SKU and existing item/reservation ID. Existing items are never posted to, renamed, updated or deleted. Categories and suppliers are reused read-only; inactive categories cause dependent sample items to be skipped, and inactive suppliers are not used for receipts. An ambiguous category/supplier, conflicting category code, no usable supplier, or insufficient new sample items causes a preflight failure with no database writes.

Checks list every detected discrepancy rather than throwing at the first. Integrity lines identify the SKU, check and disagreeing numbers. Batch balance is also compared against its ledger, so legacy batches lacking matching ledger lines can be diagnosed. Legacy discrepancies are warnings; --check uses the saved marker IDs for strict sample checks. Failure after posting rolls back the outer transaction, including the completion marker. File logs remain available after rollback.

The same diagnostic lines are written to storage/logs/laravel.log through the single channel and to the configured default Laravel channel (stderr on Render). Review Render logs as well as the local file; container files are ephemeral. If logging itself is unavailable the console shows [LOG] FAILED with the exception class. Database exceptions print only their class and a validated five-character SQLSTATE (or unavailable). Validation failures show field and rule names only. Raw exception messages, SQL, bindings, connection details and environment-file contents are never included in diagnostics. No account, access or schema rules are changed.

Next commands:

```powershell
php artisan medcare:seed-sample-data
# After reviewing the checklist and verifying your backup:
php artisan medcare:seed-sample-data --force
php artisan medcare:seed-sample-data --check
Get-Content .\storage\logs\laravel.log -Tail 80
```

A completed sample run prints [IDEMPOTENCY] OK already seeded; no writes. Do not remove its marker to force a second run. If administrator access is missing/inactive, resolve it through the existing user-management process. If a collision cannot safely be skipped, review the reported existing ID; the generator will not repair or alter that record.
