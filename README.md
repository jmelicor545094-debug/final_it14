# Davao MedCare Inventory System

Laravel 12 application for stock, suppliers, and replenishment: XAMPP MariaDB locally, with Render Docker and Supabase PostgreSQL deployment support. Frontend assets are served directly from the public folder.

## Open the configured workspace

Start MySQL in XAMPP. Open http://127.0.0.1:8000/login. If the local server is closed, open PowerShell in this project folder and run:

~~~powershell
php artisan serve --host=127.0.0.1 --port=8000
~~~

## Demo logins

**For local demonstration only; change before any deployment.** These credentials are set only by the local/testing demo tools; existing installations keep their current logins until the explicit update command is applied.

| Username | Role |
| --- | --- |
| admin | Administrator |
| staff | Inventory Staff |

Obtain the current password from the administrator. This guide does not disclose account passwords; production account secrets are supplied privately through deployment variables.

The demo seeder supports only local and testing environments. Fresh installs use hashed passwords and username-keyed updateOrCreate. Repeating a completed seed preserves the existing demo inventory and accounts. It refuses unrelated users and directs installations with the original demo usernames to the command below. Do not reseed an installed inventory to rename accounts.

For an existing installation, back up MariaDB first, then run the read-only preview and review its user IDs. Only after reviewing the preview, run the explicit update:

~~~powershell
php artisan medcare:set-demo-logins
php artisan medcare:set-demo-logins --force
~~~

The command renames only demo-admin and demo-staff and updates their hashed passwords in one transaction. It preserves IDs, names, emails, active flags, roles, permission records, sessions, stock and audit history. It refuses missing source accounts, username collisions, unexpected roles and environments other than local/testing. An inactive account stays inactive. No passwords or hashes are printed. After the migration, running it again refuses to reset already-renamed accounts.

The sign-in form accepts short passwords, with the existing ten-attempts-per-minute throttle. Administration, account password changes and password reset retain their existing 10-to-72-character password rules.

## Fresh XAMPP installation

1. Start **MySQL** in the XAMPP Control Panel. In phpMyAdmin create two empty databases with `utf8mb4_unicode_ci` collation. Use **davao_medcare_inventory_app** for the application and **davao_medcare_inventory_test** exclusively for automated tests. The tests rebuild tables in the test schema.
2. Run `php --ini` to find the active PHP 8.2 configuration. Enable GD, ZIP, mbstring, fileinfo, XML (including DOM, SimpleXML and XMLWriter), BCMath and PDO MySQL. Confirm with `php -m`. Restart the development server after changing PHP settings.
3. From the directory containing `artisan`, run the following on the **new installation**. Retain the existing environment file and application key when updating an installed system.

~~~powershell
composer install
if (!(Test-Path .env)) { Copy-Item .env.example .env }
~~~

4. Configure the MySQL host, port, username and password for this machine, and set the application database name to **davao_medcare_inventory_app**. The example configures database-backed sessions, cache and queues, and log mail. SQLite is not used.
5. On a fresh installation only, generate the key and install the schema. The optional demo seeder populates an empty inventory with example users and stock.

~~~powershell
php artisan key:generate
php artisan migrate
php artisan db:seed --class=DemoSeeder
php artisan serve --host=127.0.0.1 --port=8000
~~~

Open the sign-in page and use the demo accounts listed above. For an installation without demo data, create the first administrator with `php artisan medcare:admin your-username you@example.com`. See [the full specification](docs/Davao_MedCare_Specs.md). The Final Document PDF belongs in the same `docs/` directory.

## Stock rules

- Expiry-tracked items require a dated lot. FEFO issues the earliest eligible expiry first, then the earliest receipt date. The expiry date itself counts as expired, using Manila time.
- Non-expiring items require undated lots. FIFO issues the oldest receipt first. These items are excluded from expiry alerts and cleanup.
- Stock-out records an internal inventory issue to a person or department. The application covers inventory and procurement. Sales, selling prices, taxes, payments, and invoicing are outside its scope.
- Inventory reports use moving weighted-average acquisition cost in Philippine pesos (PHP). An internal stock issue uses the average cost at posting. Quarantined units stay in physical on-hand stock and valuation until an authorized adjustment records their disposition.
- Purchase orders track ordered and received quantities separately. Posted deliveries affect on-hand quantities. If any outstanding quantity is left undelivered, enter a discrepancy reason in the receipt notes. The receipt and purchase-order activity history retain the note. The application applies no delivery penalties.
- Administrators preview and confirm expiry quarantine. Historical receipts and batch balances remain available for review.
- Use **Export Excel** on the report page to download matching rows as an .xlsx workbook. Both roles can export Stock Summary, Transactions, Expiry Watch and Delivery History. Staff activity downloads contain only their own entries. Successful downloads are audited.
- Report and receipt print buttons use the browser's print dialog.

## Accounts and activity

- Both roles can deactivate their account in Account Settings with their current password. A deactivated account is signed out and its history is retained. An administrator can reactivate it in User Management. The last active administrator must remain active.
- Administrators can see all entries in the Activity Log. Inventory Staff can see their own entries. The separate Transactions page follows its existing access rules.
- Inventory Staff can request access to create draft purchase orders. An approved grant stays active until an administrator revokes it.

Run the PHP suite with **php artisan test**. The suite checks the configured database and actual write connection before refreshing the dedicated MariaDB test schema. Run the JavaScript suite with **node --test "tests/Browser/*.test.cjs"**.


## Workspace navigation

The top module pills navigate to their home pages; the loaded page selects its own pill and ribbon. The ribbon is the single section navigation and holds page actions after a divider. Search stays in each page's filter form. At phone width, the ribbon scrolls horizontally. Table/Charts, chart series and theme controls continue to switch content within their pages.


## Export all reports

On report pages, use **Export all reports** in the ribbon to open its date-range dialog, then choose **Download**. From and To default to the last 30 Manila calendar days including today. The inclusive date range may be at most 366 days. A direct visit to /reports/export-all also uses the defaults.

The workbook starts with Summary, followed by the Stock summary, Transactions, Expiry watch, Delivery history and Activity log sheets permitted by the existing route authorization. Staff activity contains only their own entries. Report-specific filters do not carry over. Transactions includes active and archived postings. Stock summary is the current snapshot, including quarantined value. Dates filter posting dates, expiry dates and Manila activity timestamps using the existing queries. Expiry watch keeps its configured warning threshold.

Each data sheet exports at most 50,000 rows. Configure a lower cap in config/exports.php. Summary and the truncated sheet identify omitted rows. Low-stock figures use the existing dashboard definition. Individual report exports retain their existing 1,500-row limit.

PhpSpreadsheet and PHP GD, ZIP, mbstring, fileinfo, XML/DOM/SimpleXML/XMLReader/XMLWriter and BCMath must be available. PHP process execution (proc_open) and writable temporary storage are also needed. The application has a finite 300-second generation budget, further limited by the PHP request time limit when one is set. It uses its installed Symfony Process component to run the shared workbook writer in a PHP worker. Row spools and the workbook cell cache use temporary files, with fixed column widths and chunked reads.

If generation exceeds the available memory or time budget, the report page displays “The export is too large. Choose a shorter date range.” Choose a shorter range and retry. Stock summary is a current snapshot, so a shorter range does not reduce its item count. Dependencies have a separate friendly error message. Successful transfers create one Excel export audit entry containing the date range and included sheets.

## Adjustment history and references

Operations has one Adjustment history link at /transactions/adjustment-history. The default Active view excludes archived rows; Archived and All remain readable by both existing roles. Counts follow the current filters. The legacy /transactions/adjustments URL redirects with all filters preserved (its previous default is All). Archive, restore and reversal remain administrator-only receipt actions.

The history shows the stored reason/notes rather than the batch supplier, and derives Increase, Decrease and signed quantity from ledger lines. Reversal reasons remain their own stored notes. Supplier (stock-in) filters only receipts; supplier IDs on adjustments remain provenance and are not shown as parties. Long reasons expand with Show more. Full references remain in print, on receipts and in Excel; old ADJUSTMENT-ULID table references shorten with the full reference on hover and support searching either form.

New adjustment reviews reserve ADJ-000001-style references in an independent locked counter. Abandoned or rejected reviews leave gaps; numbers are not reclaimed. Six digits expand naturally. The forward-only migration initializes above any existing numeric ADJ references and never rewrites transaction records. Run php artisan migrate after backing up the installation. Other document prefixes and archive/reversal behavior are unchanged.

## Transactions list

Operations has one Transactions link at /transactions/history, with a shared Active / Archived / All counted switch also used by Adjustment history. Active is the default. Counts follow the current filters and existing record visibility. All contains Active plus Archived, including reversals and reversed originals. Existing roles retain read access to all three views; archive, restore and reversal remain administrator-only receipt actions.

Legacy /transactions URLs redirect with HTTP 302, preserving the selected view and other query parameters. Dashboard, receipt, stock form and activity-record links point directly to the merged page. Transactions appears only in Operations; its Active, Archived and All views retain the same URLs and filters. The selected view and filters carry into pagination, Excel and print headers. The Operations ribbon keeps the movement, adjustment and purchasing actions with their existing permissions.

## Item units and issue order

New item units are configured in config/units.php: piece, box, set, kit, pack, pair, bottle and roll. Add/Edit item uses a required Unit of measure select. The reorder helper follows the selected unit, with server-rendered text and optional JavaScript updates. Existing unit text remains unchanged in lists, receipts, print and text-typed Excel unit cells.

A legacy unit outside the configured list remains available as its current option on that item only. Empty or whitespace-padded legacy values use a form-only token so request trimming cannot rewrite them. An item's unit is locked once any stock batch, transaction line (including adjustments/reversals), or purchase-order line exists, including empty batches and cancelled orders. The edit select is disabled, and a locked item row plus a server-side history check prevents crafted changes. Unused items may change to a configured unit. No migration or automatic data normalization is performed.

The allocation setting is labeled Issue order. Its existing expiry_tracked values and FEFO/FIFO behavior are unchanged. SKU previews and category-dependent defaults are unchanged.

## Transaction details

Transactions and Adjustment history use a shared Details formatter: From for stock-in suppliers, To for stock-out requesters, Reason for stored adjustment notes, and Reverses for the original transaction reference. Blank values and unsupported types show a dash. Reasons are escaped and long details expand through native Show more; printing expands the complete text. Receipts and Excel use the same labels and full values, with Excel Details cells explicitly typed as text.

Supplier (stock-in) filtering requires type in on the server. The supplier control is not offered in Adjustment history; legacy supplier parameters still mean stock-in only and therefore cannot match an adjustment. Search matches transaction references, visible supplier/recipient names, reason/notes text and reversal target references. Existing role checks, archive views, quantities, costing and audit behavior are unchanged. Retained supplier IDs on adjustments and reversals are historical provenance, not their party. No data repair or migration is performed.

## Near-expiry warning setting

Expiry watch shows the saved warning window, its Manila cutoff date and the count of unexpired expiry-tracked batches with stock on hand in that window. Expired batches remain listed. The default is 90 days, and administrators may save whole numbers from 1 to 365. Staff can read the setting but cannot change it. Input errors retain the entered value beside a field-level explanation.

A real change records one audit entry with the previous value, new value, actor and timestamp. Saving the same effective value creates no change audit entry. The setting is read directly from inventory_settings without a persistent cache, so dashboard warnings, Stock Summary, Expiry watch and Inventory/Issue order flags refresh on the next request. The chart's existing fixed 30-day bucket remains unchanged. Individual and combined Excel expiry sheets and the Expiry watch print header show the configured window.

The expiry date itself counts as expired in Manila time. Changing the warning window only changes flagging; expired-stock blocking, quarantine, quantities, batch history and valuation are unchanged. Existing stored settings are not normalized automatically. No migration or data backfill is required.


### Ribbon link uniqueness

Each module ribbon lists each destination once. Section links take precedence over matching page actions; empty action groups and trailing dividers are not rendered. Purchase orders has one Create purchase order section link, retaining its icon, active state and existing permission checks. Receipt history shortcuts and All orders page actions reuse the corresponding section link. Distinct query-string destinations remain distinct. Contextual filter Reset, form Cancel, summary-card and chart links remain in the page. Each page has one home module, with no cross-module section shortcuts. Identical labels for different destinations are not silently removed and are checked by the navigation tests.


### Page-owned navigation and export range

config/navigation.php is the single page-to-module map. Named routes use their existing names; unnamed routes use their existing URI pattern and route parameters. The existing low=1 Inventory filter identifies the Low stock page. Route names, URLs and middleware are unchanged. Unassigned application routes or new constrained page types fail the navigation tests. Detail and form pages highlight their parent section.

Monitoring owns Expiry watch, Low stock (/catalog/items?low=1), Activity log and Permission requests. Operations owns Stock-in, Stock-out, New adjustment, Transactions, Adjustment history, Purchase orders and Create purchase order, subject to existing permissions. Reports owns Stock summary, Supplier directory and Delivery history. Dashboard, Inventory and Administration retain their existing sections. Module pills navigate normally; keyboard arrows move focus without changing the current page's home. The active pill and its section link carry aria-current="page".

Print, Export Excel and Export all reports remain page actions where already supported, including Monitoring reports. Export all reports opens an accessible native dialog with From, To, Cancel and Download. It defaults to the last 30 Manila calendar days and validates an inclusive range of at most 366 days in the browser and on the server. The ribbon has no inline date inputs. Existing working page filters, including expiry-date filters on Expiry watch, remain in their page forms. Without dialog support or JavaScript, the existing export link downloads the default range. Print remains light and hides the shell and export dialog.

## Render Docker and Supabase PostgreSQL

### Fictional Davao sample data

All sample supplier names, streets, supply desks and recipient units are fictional. Real Davao geographic labels are used only for local context; no real business, health facility or person is represented. Generic products have no brands. Use `php artisan medcare:seed-sample-data` to preview, then explicitly add `--force` to write. Back up first. Existing item name/SKU collisions are reported and skipped; category and supplier matches are reused read-only. Movements use only newly created items. Safe checklists are printed and logged; unrelated legacy integrity problems are warnings. The application keeps its normal reference format. See [the sample-data instructions](docs/DEPLOYMENT.md#optional-fictional-davao-sample-data) for Render, temporary PowerShell connections, counts and safety limits.

See [the deployment guide](docs/DEPLOYMENT.md) for migration review, Supabase Session pooler setup, Render variables, strong production account seeding, RLS, health checks and troubleshooting. Local XAMPP continues using MariaDB; deployment does not transfer or alter existing local data. Review the two PostgreSQL-only forward migrations before deploying.

The Docker image uses PHP 8.2 and Apache, installs database/Excel extensions, serves public assets without a build step, and streams exports. Production secrets come only from environment variables. Startup uses forward migrations and seeds only an empty inventory, with strong admin/staff passwords; local weak demo credentials are never used in production.

MariaDB tests remain `php artisan test` against the dedicated MariaDB test database. The same suite runs with `php vendor/bin/phpunit --configuration phpunit.pgsql.xml` against a separate PostgreSQL `_test` database; follow the guide to enable PDO PostgreSQL and start the supplied test container. Both profiles verify the actual database name before rebuilding test tables.
