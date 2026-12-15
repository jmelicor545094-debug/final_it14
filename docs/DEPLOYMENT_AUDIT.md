# Deployment compatibility audit

Prepared 2026-12-14. Scope: Render Docker/Supabase PostgreSQL plus existing XAMPP MariaDB. No real MariaDB rows or schema were migrated. No live Render deployment or PostgreSQL DDL was executed.

| Construct found | Evidence / change |
| --- | --- |
| Integer comparisons against boolean columns | `app/Inventory.php`: raw stock/availability/summary CASE expressions use SQL TRUE/FALSE, valid on both drivers. Query-builder boolean bindings remain native. |
| SUBSTR applied directly to dates/timestamps | `app/DashboardSeries.php`: monthly movements and order cohorts now use portable EXTRACT(MONTH/YEAR FROM ...). No date or ledger values are rewritten. |
| MySQL REGEXP operator in shortened-reference search | `app/DatabaseDialect.php` selects PostgreSQL ~* or MariaDB REGEXP. CONCAT/RIGHT are portable. `ReportQueries.php` uses the shared expression and LOWER matching. |
| REGEXP and CAST AS UNSIGNED in the historical adjustment migration | Only its read-only maximum-reference calculation becomes cursor + PHP regex + BCMath. The historical table definition is identical. This is required before later migrations can execute on a fresh PostgreSQL schema. |
| MariaDB collation made LIKE case-insensitive | Catalog, reports and management queries use Laravel whereLike/orWhereLike; PostgreSQL grammar emits ILIKE. Activity-log readable-text search already uses mb_stripos and retains redaction. |
| Equality and unique checks previously relied on MariaDB case folding | PostgreSQL-aware credential provider, validation rule and code/reference equality helper use LOWER. PostgreSQL-only LOWER unique indexes protect concurrent inserts. MariaDB continues native comparisons and original unique indexes. |
| Unsigned tiny/small/integer fields | New PostgreSQL-only migration adds range checks; widens unsigned 16/32-bit storage so the original range fits. Nullable fields stay nullable. No MySQL ALTER is issued. |
| Unsigned bigint IDs/foreign IDs/counters | PostgreSQL BIGINT remains signed, with nonnegative checks. Existing/generated IDs remain unchanged; its signed maximum differs from MySQL unsigned64. No identifier transfer was performed. |
| ENUM and auto-increment declarations | Existing Laravel Schema declarations compile to each driver's enum/check and identity/serial facilities. insertGetId and lock-based sequences remain; no count-plus-one references. PostgreSQL schema execution is verified by the December 15 test runs below. |
| JSON | Existing JSON columns are written through bound Laravel parameters. Activity details are decoded/redacted in PHP; no MySQL JSON functions were found. |
| Grouping and aggregates | Existing selected grouping columns are complete; COALESCE, CASE, SUM, MIN and MAX are portable. No relaxed MySQL GROUP BY dependency found. |
| Money, ROUND, CAST and integer division | Valuation retains decimal columns and existing BCMath calculations. No monetary floating-point change, MySQL-specific rounding or integer division was added. Excel numeric presentation is unchanged. |
| Time and expiry | Application timestamps remain UTC and the new PostgreSQL connection explicitly uses UTC. Existing MariaDB connection timezone behavior is retained to avoid reinterpreting historical TIMESTAMP values. Display and business-date helpers retain Asia/Manila. Expiry date itself stays expired. Tests cover the UTC/Manila day boundary, quarantined valuation and FEFO/FIFO data. |
| Test database identity | DatabaseDialect uses current_database() for PostgreSQL and DATABASE() for MariaDB. Both configured and actual names are guarded before RefreshDatabase. Child concurrency tests inherit the selected test connection securely via environment. |
| Other searched SQL constructs | No application IFNULL, DATE_FORMAT, CURDATE, NOW date arithmetic, FIND_IN_SET, hand-written LIMIT syntax or literal-backtick SQL dependency found. Laravel supplies driver-specific quoting. Framework/vendor code is not rewritten. |

PostgreSQL locale-specific accent folding and sorting need review on representative data; LOWER/ILIKE does not replicate every utf8mb4_unicode_ci linguistic rule. PostgreSQL schema execution is verified locally below; Docker startup remains unverified.

## Deployment files

- PHP 8.2 Apache Dockerfile, restricted build context, non-root runtime, Render PORT, finite resource limits, stderr logs, required PDO/Excel extensions.
- Safe startup: validate production configuration, bounded database retry, caches, forward migrations, empty-inventory strong-password seeding. Startup failure logs the stage and exception class, never connection strings or exception contents.
- Public read-only /health, production trusted proxies and HTTPS generation; secure HttpOnly SameSite=Lax cookies.
- Default-deny public application-table RLS without policies; PostgreSQL database owner remains able to run Laravel. Later tables need another forward RLS migration.
- Render Blueprint contains environment keys only; Supabase Session pooler setup and dedicated PostgreSQL test instructions are in DEPLOYMENT.md.

## Migration review

Review both 2026_12_14 migrations and their complete helpers before deploying. They have run on the isolated PostgreSQL test database, including the compatibility constraints and RLS. They have not run on the application MariaDB database. The test database exercises their MariaDB no-op branches. Do not run a rollback or reset on application data.

## Verification on this machine

- Full MariaDB suite: 145 passed, 3,659 assertions, 304.23 seconds; dedicated `_test` database only.
- Browser/JavaScript suite: 29 passed, 0 failed.
- PHP syntax lint: 118 application/config/migration/seeder/test files, 0 failures; final PostgreSQL helper edits also lint clean.
- Existing 50,001-row transaction/activity workbook volume check: 222.009 seconds, 816 queries, worker peak 262,144,000 bytes, parent peak 79,691,776 bytes. These are local test-machine measurements, not Render benchmarks.
- PostgreSQL suite attempted: 8 passed, 137 failed during connection setup because PDO PostgreSQL is unavailable. Root error: `could not find driver (Connection: pgsql, Host: 127.0.0.1, Port: 5433, Database: davao_medcare_inventory_test, SQL: SELECT current_database() AS db)`. No PostgreSQL migration or domain assertion ran.
- Docker and psql executables are unavailable. No image build, Apache runtime, Supabase connection, RLS runtime or live Render deployment has been verified. Follow DEPLOYMENT.md on a machine with Docker and PDO PostgreSQL before deploying.
- No real MariaDB migration, seeding, import or data correction was performed. No secrets were written into deployment files.

Final focused rerun after the last helper/config edits: 10 passed, 55 assertions (7.28 seconds). Bootstrap and routes syntax checks also passed.

## December 15 verification update

This section supersedes the earlier missing-driver and PostgreSQL execution limitations. PHP 8.2.12 now loads pdo_pgsql. The separate temporary PostgreSQL 19 test cluster runs on 127.0.0.1:55432; no application database was reset or migrated.

Both complete 150-test runs initially executed concurrently: each finished with 149 passed, 1 failed, 3,714 assertions. The sole failure in each was AllReportsVolumeTest exceeding the existing export time budget during the 50,001-row workload. No SQL, migration or domain assertion failed. Sequential complete reruns both passed with unchanged workload, assertions and timeout: MariaDB 150 tests / 3,722 assertions in 317.521 seconds; PostgreSQL 150 tests / 3,722 assertions in 316.194 seconds. Volume generation took 244.730 and 252.898 seconds respectively; each used 816 queries and a 262,144,000-byte worker peak. Run these heavy suites sequentially on this machine.

Read-only PostgreSQL catalog verification found 24 public application tables, all 24 with RLS enabled, and zero public policies. JavaScript suite: 29 passed, zero failed. Syntax checks passed for 11 relevant application, deployment and regression-test files. git diff --check passed.

Docker image startup and a live Render/Supabase deployment remain unverified.
