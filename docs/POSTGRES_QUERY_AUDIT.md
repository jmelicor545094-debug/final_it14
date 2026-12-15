# Conditional-count PostgreSQL regression audit

## Query change

`app/Http/Controllers/InventoryController.php:119`: the single shared counts query used by Transactions and Adjustment history summed `t.archived_at IS NULL` and `IS NOT NULL` directly. Both now sum explicit numeric CASE expressions. COUNT(*), filtering, visibility, joins, empty-result zeroes and the active/archived/all definitions are unchanged. No schema or stored records are changed.

## Full query review

Reviewed 103 PHP/Blade files in app, migrations/seeders and views, including shared export services.

| Location | Finding and decision |
| --- | --- |
| InventoryController::index | Fixed the two SUM(boolean expression) arguments in one shared query. |
| Inventory::figures and stock | Conditional COUNT/CASE and numeric SUM already portable. Boolean literals are TRUE/FALSE. No changes. |
| ItemCatalog::show | Summary COUNT/CASE and batch flag SUM/CASE, MIN/CASE already portable. Status 0/1 are bound parameters, not raw boolean/integer operators; regression tests execute both filters. No changes. |
| ReportController dashboard, daily movements, category values, expiryRisk | Conditional SUM returns numeric values; COUNT selects complete grouping keys. No changes. |
| DashboardSeries months, coverage, purchases | Numeric SUM, SUM/CASE and portable EXTRACT; complete GROUP BY. Percentages are calculated in PHP. No changes. |
| ActivityQuery::todayTotals | COUNT(CASE WHEN ... THEN 1 END) already portable; staff scope applied first. No changes. |
| ReportQueries transaction adjustment totals | SUM(quantity) is numeric. Search and role scopes unchanged. No changes. |
| ReportController distinct action list | Selects and orders the same action column; no DISTINCT/ORDER BY mismatch. No changes. |
| Shared exports | Reuse the above builders and server totals; no independent boolean aggregate. No changes. |
| Migrations and seeders | No remaining boolean aggregate, MySQL IF/IFNULL, raw integer boolean comparison or database-specific SQL division/rounding found. No changes. |
| Views | No unsafe inline SQL aggregate. Existing PHP percentage rounding is presentation only; monetary calculations remain decimal/BCMath. No changes. |

No aggregate over a bare boolean column was found. The full PostgreSQL run additionally found a case-sensitive username lookup in `app/Console/Commands/SetDemoLogins.php:30`. It now uses DatabaseDialect::equal in the locked query so dry runs detect uppercase destination usernames, preserving MariaDB collision behavior. The command was tested only against `_test`; it was not run on application data.

No additional raw boolean/integer comparisons, incomplete aggregate GROUP BY, MySQL IF/IFNULL, mismatched DISTINCT ordering, SQL integer division or SQL ROUND/CAST difference needed a change. Bound IDs/status values retain their existing semantics; no stored value was normalized.

## Regression protection

- PortableAggregateScanTest scans PHP SQL string tokens throughout app for direct SUM/AVG/MIN/MAX/COUNT comparisons and SUM/AVG/MIN/MAX over known boolean fields. It detects parenthesized bare comparisons and validates itself using unsafe and safe examples.
- ConditionalCountPortabilityTest executes empty, active, archived, reversal and filtered transaction/adjustment counts as admin and staff; Inventory summary, active/inactive filters, dashboard, category coverage, expiry buckets, quarantine valuation and own-only activity counts on the selected driver.
- Existing transaction visibility, adjustment history, dashboard movement and export tests remain unchanged.
- Each PHPUnit profile now forces EXPECTED_TEST_DB_DRIVER. TestCase checks it before connecting/migrating and checks actual connection identity before RefreshDatabase. Child reference processes inherit the intended driver explicitly.
- Run PostgreSQL with `php vendor/bin/phpunit --configuration phpunit.pgsql.xml`; bypassing the Artisan wrapper avoids duplicate configuration arguments. No stop-on-failure option is used.

## First complete PostgreSQL run: grouped failures

150 tests executed without stop-on-failure: 148 passed, 2 failed.

1. Test-environment isolation: DatabaseIsolationTest.php:21 could not unset PHPUnit's immutable PostgreSQL driver, so it did not exercise the MySQL fallback. A fresh PHP process now removes DB_CONNECTION/DB_URL before evaluating the same config, while retaining the strict mysql assertion. No connection is opened in the child.
2. Case-insensitive username lookup: SetDemoLogins.php:30 missed uppercase ADMIN during a dry run, failing DemoLoginsTest.php:139. Reused DatabaseDialect::equal; existing tests still require refusal and unchanged account data.

No remaining aggregate SQL or schema failures were reported by that run.

## Final verification

- MariaDB: final sequential full `php vendor/bin/phpunit --configuration phpunit.xml` passed 150 tests and 3,722 assertions in 317.521 seconds on December 15, against the guarded MariaDB `_test` database.
- Browser tests: 29 passed.
- PostgreSQL: final sequential full rerun passed 150 tests and 3,722 assertions in 316.194 seconds on December 15.
- PostgreSQL runs use a separate temporary PostgreSQL 19 cluster bound to loopback on port 55432, database davao_medcare_inventory_test. The user's existing PostgreSQL server and MariaDB application database are not changed.
- Neither complete run uses stop-on-failure, and the original test assertions, export timeout and workload are retained.

### December 15 rerun details

The initial concurrent full runs each finished 149 passed / 1 failed (3,714 assertions): only the 50,001-row export timed out. Sequential complete reruns both passed without changing code, workload, assertions or export limits. Run the full database suites sequentially on this machine.

MariaDB command: `php vendor/bin/phpunit --configuration phpunit.xml`.

PostgreSQL command: `php vendor/bin/phpunit --configuration phpunit.pgsql.xml`, with process DB_PORT=55432 and an empty DB_PASSWORD only for the separate temporary loopback trust-authenticated test cluster. The committed profile still defaults to port 5433. Do not apply these local authentication settings to deployment.

Volume measurements: MariaDB 244.730 seconds; PostgreSQL 252.898 seconds. Both used 816 queries, worker peak 262,144,000 bytes and parent peak 79,691,776 bytes. These are local measurements, not deployment benchmarks.

PostgreSQL catalog check: 24 public application tables, all 24 with RLS enabled, zero public policies. Docker startup and live Render/Supabase deployment remain unverified.