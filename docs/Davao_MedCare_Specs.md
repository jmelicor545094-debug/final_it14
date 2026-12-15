# Davao MedCare Inventory System - Project Specification

**Document type:** Product and technical specification  
**Implementation target:** Laravel 12 web application  
**Project owner:** Joshua (Student Programmer)  
**Status:** Implementation baseline — aligned with the current codebase  
**Last updated:** 2026-12-04

## 1. Project overview

Davao MedCare is a web-based inventory and procurement system. It manages user access, medical inventory, stock movements, suppliers, purchase orders, expiry monitoring, reports, and audit history. Posted inventory changes are traceable to a user and a transaction record.

### Goals

- Give administrators a single view of inventory and system operations.
- Let authorized staff record stock receipts and issuances accurately.
- Track stock by item and batch. Require expiration dates for items marked expiry-tracked.
- Identify low-stock, on-order, near-expiry, and expired inventory.
- Preserve transaction and audit history for reporting and accountability.
- Provide searchable, filterable, printable records.

### Out of scope unless later approved

- Sales, selling prices, tax calculations, payment totals, invoicing, and online payment integration.
- Integration with external accounting, hospital, or procurement systems.
- Multi-branch inventory and inter-branch transfers.
- Regulatory or legal certification claims.

## 2. User roles and authorization

Laravel authentication and Gates enforce access on the server. The authenticated application routes require an active account. Blade uses the same authorizations to control navigation and actions.

| Role | Main access |
|---|---|
| Administrator | Dashboard, user and catalog management, permission request review and grant revocation, stock-in/out, transaction and adjustment history, stock adjustment posting, archive/restore and reversals, reports and all activity logs, expiry settings and cleanup, purchase-order creation and management, own account settings |
| Inventory Staff | Dashboard, read-only catalog access, stock-in/out, printable receipts, transaction and adjustment history, reports, own activity-log entries, own permission requests and account settings. An active Create Purchase Orders grant adds draft creation. |

The system uses Administrator (`admin`) and Inventory Staff (`staff`) as its only application roles. Other job titles in the project documents do not have separate sign-in roles.

### Authorization rules

- Only an administrator can create user accounts and assign roles in the web application. Initial administrator setup also has a console command.
- Staff cannot grant themselves privileges, approve requests, manage users, edit catalog records, post adjustments, archive records, or reverse transactions.
- Both roles can read Stock Adjustment History without requesting permission. An approved purchase-order grant gives a staff member access to the draft creation form and save action. Direct access to order lists, order details, order status changes, and purchase-order receiving remains administrator-only.
- Users may update their own profile and settings. Administrators manage other accounts through User Management.
- Deactivation prevents future login and preserves historical records. See Section 3.10 for self-deactivation.

## 3. Functional requirements

### 3.1 Login and authentication

- Login with an assigned username and password. The account must be active. Laravel hashes passwords and regenerates the session on login.
- A successful login opens the originally requested authorized destination or the dashboard. Logout invalidates the session and regenerates the CSRF token. The application records login and logout events.
- Active accounts can request a password reset by email through Laravel’s password broker. Reset uses a token valid for 60 minutes and requires a confirmed password of 10–72 characters. Account Settings provides a separate password change action that requires the current password.
- Public registration is disabled. Administrators create accounts.
- Laravel web forms use CSRF protection. Login is throttled to 10 requests per minute. Password reset submissions, reset-link requests, and requests for an email verification link are throttled to five per minute.

### 3.2 Dashboards

Administrator and staff dashboards show role-appropriate inventory summaries, including:

- Total active item count and stock valuation.
- Low-stock and near-expiry/expired alerts. Active items are low-stock when available quantity is below reorder level.
- Recently added active items and recent unarchived stock movements.
- Pending permission requests, scoped to the staff member’s own requests for staff. Administrators also see open purchase orders in Draft, Ordered, or Partially received status.
- A seven-day grouped chart of posted Stock-in and Stock-out quantities, including archived postings. Adjustments and reversals are excluded from these totals. The daily table is available in Table view and in print.
- A valuation donut and table by category, using on-hand stock and moving weighted-average cost in PHP. It includes inactive items with on-hand stock and quarantined balances. The existing active-item counts by category are displayed separately.
- An expiry risk donut and table counting dated, expiry-tracked batches with positive on-hand stock. Buckets are Expired, Within 30 days, day 31 through the configured warning threshold, and Safe. When the warning threshold is 30 days or less, the day-31 bucket is empty and Safe begins after day 30.

The dashboard shows annual monthly stock-in, stock-out and net units, reorder coverage by category, a stock-health radar and the current share of active items strictly above reorder. The annual selector controls dated movements and the administrator’s three-year purchase-order comparison. The purchasing comparison groups ordered and received units by creation year for orders currently ordered, partial or received. Current-stock cards use present balances. The expiry overview sums remaining units, while the detailed risk chart counts batches. The 30-day value trend and change from one week earlier appear when the ledger can reproduce current item balances and weighted-average costs.

Module pills navigate to their home pages; the loaded page selects its own pill and ribbon. The ribbon is the only section navigation and places page actions after the section links with a divider. Each page retains one search/filter form. At widths below 640 px, the ribbon scrolls horizontally and the active section link is brought into view. In-page Table/Charts, chart series and theme controls remain available.

The charts are local SVGs drawn from server-computed data. Table and Charts buttons retain the choice for the browser session. Each report chart has an accessible name, a text summary, an empty state and corresponding table. The light, dark and auto settings persist on this device. Auto follows the operating system and print uses the light palette. The brand emblem appears in navigation, browser tabs and print headers. Guest screens use the full Davao MedCare Pharma OPC artwork.

Display stock quantities in units and inventory valuation in Philippine pesos (PHP). The system uses moving weighted-average acquisition cost. It records the actual unit cost on each receipt line. A receipt updates the average using (prior on-hand quantity × prior average cost + received quantity × receipt unit cost) ÷ (prior on-hand quantity + received quantity). If prior stock is zero, the receipt’s unit cost becomes the average. Stock-out is an internal issue and records the applicable moving-average cost at posting. Reports value physical on-hand stock at the current average, including quarantined units still on hand.

### 3.3 User management (administrator)

- Search by name, username, or email. The paginated list displays user ID, username, name, email, role, status, and creation date. Use the Add or View / edit form to create, edit, deactivate, or reactivate users.
- Store username, name, email, birthday, sex, contact number, and address (street, city, province, postal code). The profile fields calculate age from the recorded birthday when displayed.
- Require name, unique username and email, role, and active status. Usernames use ASCII letters, digits, dashes, or underscores. A password of 10–72 characters is required for creation and optional on edit. The optional birthday cannot be in the future.
- Preserve associated transactions and audit history when a user is deactivated. Deactivating an account or setting a new password through User Management removes its database sessions.
- An administrator cannot deactivate their own account or remove their own administrator role through User Management. Self-deactivation is available in Account Settings subject to Section 3.10.

### 3.4 Permission requests

- Inventory Staff can submit the configured **Create Purchase Orders** request with required details. Staff see their own requests. Administrators see all requests.
- The paginated history searches requester name and request type, with a separate status filter for All, Pending, Approved, or Rejected. Resolved requests remain in history.
- An administrator may approve or reject a pending request. Rejection requires a decision note. Approval accepts an optional note. An administrator cannot approve their own request.
- The request stores the requester, request type, details, permission, status, reviewer, decision note, and decision timestamps. Approval of a supported request creates a separate grant for an active staff account. A staff account can have one active draft-creation grant at a time.
- The **Create Purchase Orders** grant remains active until revoked and has no expiry time. An administrator can revoke an active grant with confirmation and a required reason. The system records the revoker, revocation time, and reason, preserves the request decision, and removes draft-creation access. A new approval can restore access after revocation.
- Historical requests and their original time-limited adjustment grants, where present, remain visible in the request history. Current adjustment-history access comes from the user’s role. Profile and verified email changes use Account Settings.

### 3.5 Inventory item management

Both roles can search, filter by active status, and browse the paginated catalog. Administrators create, edit, and deactivate:

- **Categories:** unique name, description, active status, and unique category code. The code is set at creation, uses uppercase letters and digits, and is read-only after creation.
- **Suppliers:** unique name, contact person, phone/email, address, delivery schedule, and active status. Delivery schedule is optional and displays as “Not specified” when blank.
- **Items:** unique item code/SKU, name, category, unit of measure, description, reorder level, expiry-tracked setting, batch-tracked setting, and active status. An active category is required for a new item or a category change. The existing category can be retained when editing an item.
- **SKU creation:** Auto mode previews and reserves an SKU after category selection. The reservation is tied to the administrator and category, lasts one day, and is consumed on successful save. Custom mode accepts an available code of up to 60 characters. A creation request with no SKU mode and no code can use server-side generation. Automated codes use `DMC-{CATEGORY_CODE}-{NUMBER}` with a global sequence and a number padded to at least six digits. Existing SKUs are read-only, including after a category change.
- **Tracking:** Clinical Equipment (`CE`) defaults to Non-expiring / FIFO at creation. Other categories require an explicit expiry setting. An administrator can override the default and can change expiry tracking after on-hand stock reaches zero. An expiry-tracked item always requires a manufacturer lot on receipt. The separate batch-tracked setting controls the lot requirement for non-expiring items and defaults to true at the database level.

Posted movements update batch balances. The catalog derives on-hand, available, and on-order quantities from operational records and shows the average inventory cost. Item forms do not directly edit balances or costs.

### 3.6 Stock-in and stock-out transactions

**Stock-in:** Record supplier, item, quantity, actual unit cost in PHP, receipt date, actor, and any required lot and expiry values. A standalone receipt requires an active supplier and active items. Expiry-tracked items require a manufacturer lot and expiry date. Non-expiring items require a blank expiry date and need a manufacturer lot only when batch-tracked. A lot input accepts one value of up to 100 characters with no line breaks. Enter separate lines for different lots or expiry dates. Each receipt line creates a batch with an internal identifier shown as `BATCH-{id}`. Posting runs in a database transaction.

**Stock-out:** Record the requesting department or person, issue date, items, quantities, and issuing staff member. The system excludes empty, quarantined, incompatible, or ineligible batches and rejects an issue above eligible stock. A batch’s receipt date cannot be later than the issue date. Expiry-tracked items use dated, unexpired batches in FEFO order. Expiry ties use earliest receipt date, then batch ID. Non-expiring items use undated batches in FIFO order by receipt date, then batch ID. Each allocation creates a negative transaction line with the applicable average cost.

**Posting validation:** Each movement accepts 1–30 lines, each with an item and a whole quantity from 1 to 1,000,000. The movement date cannot be later than the current Manila date. Receipt costs are nonnegative, at most PHP 9,999,999, and have up to four decimal places. Notes are optional except for the purchase-order receipt discrepancies in Section 3.7.

**Receipts and transaction records:** A completed movement has a unique reference and printable detail page. The page shows movement date, actor, supplier or requester where applicable, notes, and batch allocations with quantities and unit inventory costs. Transaction history has Active, Archived, and All views. Filters include date range, item, supplier, recorded-by user, and transaction type. Search matches reference or requester text.

**Corrections and archive:** An administrator can archive or restore a record without changing stock. A reversal requires a reason and creates a separate compensating movement linked to the original. The system rejects reversing an already reversed movement or a reversal, restoring incompatible batches, removing stock already issued if the original batch would go negative, or a reversal that would produce negative inventory value. Reversing a purchase-order receipt also adjusts received counts and recalculates order status, preserving a Cancelled status.

**Stock adjustments:** Administrators choose a batch, Increase or Decrease, a whole quantity, and a reason (Damaged, Expired, Physical count correction, or Other). Other requires an explanation. Expired applies only to a decrease of an expired batch. Decreases cannot exceed the batch balance, and increases respect the current expiry rule. The review shows before and after quantities. Posting requires an actor-bound encrypted confirmation valid for 15 minutes and a fresh review if the balance changed. A successful post records the adjustment and its reason, updates the batch, retains or applies quarantine to expired stock, and records before/after quantities in the audit log. Both roles can read adjustment and related reversal records through Stock Adjustment History.

### 3.7 Purchase orders and replenishment

- Administrators create and manage purchase orders. Staff with an active grant can create a draft and receive its reference after saving. Order list, details, status changes, and receiving require an administrator.
- The creation form requires an active supplier and 1–30 distinct active item lines with whole quantities from 1 to 1,000,000. Low-stock suggestions are the default. Selecting All active items exposes any active item. Item search matches names or SKUs, and options show available, reorder, and on-order quantities.
- Orders start in Draft. Administrators can mark a draft Ordered or cancel a Draft, Ordered, or Partially received order with a reason. Receipt posting sets Partially received or Received according to the remaining outstanding quantities. Only Ordered and Partially received orders contribute to on-order quantities.
- Stock on hand increases only when a stock-in record is posted. The receipt uses the order’s supplier, allows separate batches for the same item, and tracks ordered and cumulative received quantities separately. Receipts cannot exceed the outstanding quantity for an item.
- If any outstanding quantity is left undelivered, including an item omitted from the receipt, the delivery notes field requires a discrepancy reason. The linked stock-in receipt and purchase-order audit history both store the note. The history shows remaining quantities and records the actor. The system applies no delivery penalties.
- The order detail page shows its status and receipt history.

### 3.8 Reports

Stock Summary, Transactions, Expiry Watch, Delivery History, and Activity Log provide filtered Excel (.xlsx) downloads. Administrators and Inventory Staff can export the first four reports. Activity Log exports include all matching entries for administrators and only the signed-in staff member's entries for Inventory Staff. The system audits successful exports.

An administrator or staff member can download one Excel workbook with a Summary sheet and one sheet per report they are permitted to export, for a selected date range. Row counts per sheet are capped, and the system audits successful exports.

The combined download defaults to the last 30 Manila calendar days, accepts at most 366 inclusive days and caps each data sheet at 50,000 rows. It applies the date range through the existing report queries, without carrying over report-specific filters. Stock summary remains a current snapshot. Summary lists sheet counts, current inventory figures and any truncation. Individual exports retain their current behavior.


Both roles can open the reports below. Views are paginated, with browser printing or print-to-PDF for the current page. Search and filters apply as shown:

| Report or view | Search and filters |
|---|---|
| Stock summary | Item name, SKU, or category. Filter all items, low stock, or on order. Shows the same seven-day Stock-in/Stock-out chart and table as the dashboard, plus the filtered inventory value. |
| Supplier directory | Supplier name or contact person. Shows contact, address, delivery schedule, and status. |
| Delivery history | Supplier name, receipt reference, or order reference. Filter the receipt date range. Links to stock-in receipts. |
| Expiry watch | Item name, SKU, or manufacturer lot. Filter date range and all alerts, near expiry, expired, or quarantined. Administrators can change the threshold and open cleanup. |
| Activity log | Action, subject, or actor name and a date range. Administrators see all entries and the Details column. Staff see their own entries only, including through searches. |
| All, archived, and adjustment transactions | Separate views of Transactions. See Section 3.6 for filters, role access, and receipts. |

**Print layout.** Printable records identify the preparer, role, applied filters and local preparation time. Charts and tables print in light mode. The stock summary includes movement totals and category valuation totals. Transactions, Delivery History and Activity Log use A4 landscape. Stock Summary, Expiry Watch and receipts use portrait. Receipts, adjustment reviews and purchase orders have name and date lines for preparation, checking and approval. The confidentiality footer repeats on each sheet. Page X of Y requires browser support for page counters.

**Workbook output.** Filtered workbooks include the preparer, generation time, applied filters, frozen headings, formatted quantities and numeric peso cells. Stock Summary includes stock-level highlighting and valuation totals. Text is written explicitly as text. Missing export dependencies produce a friendly message on the report.

### 3.9 Expired-item review and cleanup

- The default near-expiry warning threshold is 90 days. Administrators can set it to a whole number from 1 through 365 and the change is audited.
- The expiry watch and cleanup use the expiry-tracked setting, dated batches, and positive remaining balances. The expiry date itself counts as expired in Manila time. Non-expiring items are excluded.
- The administrator’s dry-run preview lists up to 100 expired, non-quarantined batches and their proposed quarantine. Preview stores the listed IDs and a confirmation token in the session.
- The confirmed **Run cleanup** action requires an explicit acknowledgment and the preview token. It rechecks the listed batches under lock, quarantines only those still eligible, clears the preview, and records the changed batch IDs and count when any batches change.
- Quarantine keeps the batch, original movement history, and physical on-hand quantity. Quarantined stock is unavailable to issue. An administrator may record disposal with a stock adjustment.

### 3.10 Account settings and activity logs

- Users can update their own name, birthday, contact number, sex, and address. Age is calculated from birthday when shown.
- Email change sends a signed link to the proposed unique address. The link is valid for 30 minutes, is tied to the signed-in account, and is invalidated if the original email changes first. Password change requires the current password and a confirmed replacement and invalidates other database sessions.
- **Deactivate my account** requires the current password and an in-app confirmation. The system marks the account inactive, records the audit event, clears its database sessions, and signs the user out. The last active administrator cannot self-deactivate. An administrator can reactivate an account through User Management. Existing transactions and audit history are preserved.
- Logs identify the actor (or system), action, affected record or record type, and timestamp. Event details include before/after quantities for adjustments, delivery discrepancy notes, or changed batch IDs for cleanup where applicable. Passwords and tokens are not recorded in audit events.
- Administrators can see all users’ activity in the Activity Log. Inventory Staff can see only their own activity-log entries. Transactions and Stock Adjustment History follow their own access rules.

## 4. Laravel implementation

### Stack

- The application uses MySQL/MariaDB with utf8mb4. Production and test data occupy separate databases.

- Laravel 12 with PHP 8.2 or later within the Composer constraint, BCMath for costing, and PDO MySQL for the documented XAMPP MariaDB setup.
- Blade templates, shared partials, project CSS, and plain JavaScript served directly from `public/`. The shared dialog uses an HTML `dialog`. Cancel or Escape dismisses it without posting, and confirming submits the original form with its selected action and CSRF field.
- Charts use local SVG rendering and theme-aware CSS colors. Fonts and brand artwork are served locally.
- Controller validation, Laravel Gates, one Eloquent `User` model, Query Builder for domain records, and transactions with row locking for balance-affecting workflows.
- PHPUnit Feature and Unit suites and Node test runner coverage for the frontend scripts. PHPUnit runs against the dedicated MariaDB schema davao_medcare_inventory_test. The guard checks the configured name and SELECT DATABASE() on the write connection before database refresh.

The application is a monolith. The main workflow code is organized as follows:

### Module and code organization

```text
app/
  Http/Controllers/
    AccessController.php       # sign-in, recovery, profile, self-deactivation
    ManagementController.php   # catalog, users, permission requests and grants
    InventoryController.php    # stock movements, receipts, orders, adjustments
    ReportController.php       # dashboard, reports, expiry settings and cleanup
  Models/User.php
  Providers/AppServiceProvider.php  # Laravel Gates
  Inventory.php                # stock balances, batches, allocation, cost, audit
  ItemSku.php                  # SKU sequence, reservations, assignment
  PermissionGrant.php          # draft purchase-order authorization and grants
config/permission_requests.php
resources/views/
  access.blade.php, account.blade.php, layout.blade.php, dashboard.blade.php
  users.blade.php, user-form.blade.php, permissions.blade.php
  catalog.blade.php, catalog-form.blade.php
  stock-form.blade.php, transactions.blade.php, receipt.blade.php
  adjustment.blade.php, adjustment-review.blade.php
  orders.blade.php, order-form.blade.php, order.blade.php
  report.blade.php, cleanup.blade.php
  partials/                    # confirmation, messages, fields, charts, pagination
public/medcare.js
public/medcare.css              # shared and theme tokens
public/dashboard.js             # SVG charts
public/appearance.js            # theme and view preference
public/print.css                # paged ledger styling
public/images/                  # original logo and emblem
docs/                           # specification and project PDF
routes/web.php
routes/console.php
database/migrations/
database/seeders/
tests/Feature/
tests/Unit/
tests/Browser/                 # Node-based frontend tests
```

The branded `welcome.blade.php` has no application route. Local setup runs the migrations. `DemoSeeder` is restricted to the local environment and adds sample accounts, categories, supplier, items, and stock movements to an empty user and item database. The standard `DatabaseSeeder` delegates to the same local demo seeder. The `medcare:admin {username} {email}` console command creates an administrator using a privately entered password. See `README.md` for local setup and test commands.

## 5. Core data model

The table below reflects the schema after all committed migrations. Application tables with an auto-increment key use `id`, except the UUID reservation key and the explicitly initialized SKU sequence key. Optional fields below are nullable.

| Entity | Important fields / relationships |
|---|---|
| `users` | Unique `email` and unique nullable `username` at schema level. The account creation form requires both. `name`, hashed `password`, optional `email_verified_at` and `remember_token`, `role` (`admin` or `staff`, default `staff`), `active` (default true), optional `birthday`, `sex`, `phone`, `street`, `city`, `province`, `postal_code`, and Laravel timestamps. No stored age field. |
| `categories` | Unique `name`, unique required `category_code` (24 characters maximum), optional `description`, `active` (default true), timestamps. Referenced by items and SKU reservations. |
| `suppliers` | Unique `name`, optional `contact_person`, `phone`, `email`, `address`, `delivery_schedule`, `active` (default true), timestamps. |
| `items` | Required `category_id`, unique `code`, indexed `name`, `unit`, optional `description`, unsigned `reorder_level` (default 0), required `expiry_tracked`, `batch_tracked` (default true), `active` (default true), `average_cost` (decimal 16,6, default 0), timestamps. |
| `stock_batches` | Required `item_id` and `supplier_id`, optional manufacturer `lot` and `expiry_date`, `received_on` date, `receipt_cost` (decimal 14,4), unsigned `remaining`, `quarantined` (default false). Composite index on item, quarantine, expiry, and receipt date. The internal batch label uses the row ID. Original received quantity is in the receipt’s transaction line. |
| `inventory_transactions` | Unique `reference`, indexed `type` (`in`, `out`, `adjustment`, `reversal`), indexed `posted_on` date, required `actor_id`, optional `supplier_id`, `purchase_order_id`, `requester`, `notes`, indexed `archived_at`, timestamps. Optional unique `reverses_id` references the original transaction and limits it to one reversal. |
| `transaction_lines` | Required `inventory_transaction_id`, `item_id`, `stock_batch_id`, signed integer `quantity`, `unit_cost` (decimal 16,6). Each line references one batch allocation. |
| `purchase_orders` | Unique `reference`, required `supplier_id` and creator `actor_id`, indexed `status` (`draft`, `ordered`, `partial`, `received`, `cancelled`), optional `notes`, timestamps. Delivery dates come from linked stock-in records; status history comes from audit entries. |
| `purchase_order_lines` | Required `purchase_order_id` and `item_id`, unique together. Unsigned `ordered` and `received` (default 0). Actual costs are recorded on receipt lines. |
| `permission_requests` | Required `requester_id`, `request_type`, `details`, indexed `status` (`pending`, `approved`, `rejected`; default pending), optional `reviewer_id`, `decision_note`, `decided_at`, `permission`, and `duration_hours`, timestamps. The duration field supports historical data. |
| `permission_grants` | Required unique `request_id`, `user_id`, `permission`, `approved_by`, `approved_at`. Optional `duration_hours`, `expires_at`, `decision_note`, `revoked_by`, `revoked_at`, `revocation_reason`. Composite index on user, permission, and expiry. Historical temporary grants may have dates; new draft-creation grants have null duration and expiry. |
| `activity_logs` | Optional `actor_id` for system events, indexed `action`, `subject`, optional `subject_id`, optional JSON `details`, indexed `created_at`. The subject fields can identify different record types. |
| `inventory_settings` | `near_expiry_days` (unsigned small integer, default 90). The app uses row `id = 1` and falls back to 90 before a setting is saved. |
| `item_sku_sequences` | Unsigned tiny-integer primary key `id` and unsigned big-integer `last_number` (default 0). The migration initializes the global counter at `id = 1`. |
| `adjustment_reference_sequences` | Singleton unsigned tiny-integer primary key `id` and unsigned big-integer `last_number`. Committed review reservations are never reclaimed. |
| `item_sku_reservations` | UUID primary key `id`, required `user_id` and `category_id`, unique `code` (60 characters maximum), indexed `expires_at`. |
| `password_reset_tokens`, `sessions` | Reset tokens are keyed by email with token and creation time. Sessions have a string ID, optional indexed user ID, IP and user agent, payload, and indexed last activity. |
| `cache`, `cache_locks` | Laravel cache tables with keys and indexed expiration. Cache stores values and locks store owners. |
| `jobs`, `job_batches`, `failed_jobs` | Laravel queue records, batch metadata and counts, and failed job details. These migrations provide infrastructure; they do not define a domain workflow. |

Foreign keys link the domain records. Active fields and transaction archive timestamps preserve history through web application workflows. The application enforces lot and date requirements when receiving stock. Neither a separate selling-price table nor a direct item quantity field is part of the schema.

### Migration order

| Migration prefix | Effect |
|---|---|
| `0001_01_01_000000` | Create users, password reset tokens, and sessions. |
| `0001_01_01_000001` | Create cache and cache locks. |
| `0001_01_01_000002` | Create jobs, job batches, and failed jobs. |
| `2026_12_01_000001` | Add MedCare account fields and create the core catalog, inventory, procurement, permission request, activity, and settings tables. |
| `2026_12_01_000002` | Add category codes. Backfill the recognized PPE, MC, and CE categories and assign other rows a `CAT{id}` fallback. Enforce non-null unique codes and initialize the SKU sequence. |
| `2026_12_02_000001` | Add SKU reservations. |
| `2026_12_02_000002` | Add `items.batch_tracked` and make `stock_batches.lot` nullable. |
| `2026_12_02_000003` | Add permission and duration fields to requests and create the original time-limited grant schema. |
| `2026_12_02_000004` | Add grant revocation fields. |
| `2026_12_02_000005` | Make grant duration and expiry nullable to support purchase-order creation access until revocation. |
| `2026_12_12_000001` | Create and initialize the independent forward-only adjustment reference sequence without changing existing transactions. |

## 6. Route map

The following routes are defined in `routes/web.php`. GET routes also respond to HEAD. All routes except those marked Guest require an authenticated active account. Admin means Administrator, Staff means Inventory Staff, and Draft grant means a staff member with an active Create Purchase Orders grant. IDs on routes that take numeric record IDs are constrained to numbers.

```text
Method        URL                                  Access             Purpose
GET           /login                               Guest              Sign-in form
POST          /login                               Guest              Authenticate
GET/POST      /forgot-password                     Guest              Reset-link form / send link
GET           /reset-password/{token}               Guest              New password form
POST          /reset-password                      Guest              Reset password
GET           /                                    Both               Dashboard
ANY           /dashboard                           Both               Redirect to /
POST          /logout                              Both               Sign out
GET/POST      /account                             Both               Account settings / update profile
POST          /account/password                    Both               Change password
POST          /account/deactivate                  Both               Self-deactivate and sign out
POST          /account/email                       Both               Request email verification link
GET           /account/email/verify                Both, signed       Verify new email
GET           /users                               Admin              Search and list users
GET           /users/edit/{id?}                     Admin              Add / edit user form
POST          /users/{id?}                          Admin              Create / update user
GET           /permissions                         Both               Request history, scoped by role
POST          /permissions                         Staff              Submit permission request
POST          /permissions/{id}/decision            Admin              Approve / reject
POST          /permissions/{id}/revoke              Admin              Revoke active purchase-order grant
GET           /catalog/{type}                       Both               Search and list catalog records
GET           /catalog/{type}/edit/{id?}             Admin              Add / edit catalog form
POST          /catalog/{type}/{id?}                  Admin              Create / update catalog record
POST          /catalog/items/sku-preview            Admin              Reserve and return preview SKU
GET/POST      /stock/{type}                         Both               Stock movement form / post
GET           /transactions                       Both               Legacy transaction-list redirect
GET           /transactions/history               Both               Transactions (Active/Archived/All)
GET           /transactions/adjustments            Both               Legacy adjustment-list redirect
GET           /transactions/adjustment-history     Both               Stock Adjustment History (Active/Archived/All)
GET           /transactions/{id}                    Both               Printable movement record
POST          /transactions/{id}/archive            Admin              Archive / restore movement
POST          /transactions/{id}/reverse            Admin              Post compensating movement
GET/POST      /adjustments                         Admin              Adjustment form / review / post
GET           /orders                              Admin              List purchase orders
GET           /orders/create                       Admin, Draft grant Create draft form
POST          /orders                              Admin, Draft grant Save draft
GET           /orders/{id}                          Admin              Order details, receipts, history
POST          /orders/{id}/status                   Admin              Mark ordered / cancel
GET/POST      /orders/{id}/receive                  Admin              Delivery form / post receipt
GET           /reports/export-all                   Both               Combined Excel workbook
GET           /reports/{type?}                      Both               Report list view and filters
GET/POST      /expiry/cleanup                       Admin              Preview / confirm quarantine
POST          /expiry/settings                      Admin              Save warning threshold
```

Catalog types are `items`, `categories`, and `suppliers`. Stock types are `in` and `out`. Report types are `stock` (default), `suppliers`, `deliveries`, `expiry`, and `activity`. Stock Adjustment History and related transaction details check the adjustment-history Gate. The framework health endpoint `GET /up` is configured separately in `bootstrap/app.php`.

## 7. Non-functional requirements

- **Security:** Laravel supplies CSRF protection, password hashing, input validation, server-side authorization, session handling, and request throttling. Blade escapes rendered user content. The README describes local XAMPP configuration.
- **Data integrity:** Stock posting, receiving, corrections, and cleanup use database transactions. The application checks quantities, locks rows when changing stock, and validates status transitions. Database constraints protect identifiers and relationships.
- **Traceability:** All posted stock changes identify an actor, timestamp, and reference. The system records the applicable supplier, requester, or reason according to the movement type.
- **Usability:** Responsive CSS, validation messages, labelled controls, searchable tables, and print styles support the web workflows. High-impact forms use a shared labelled dialog with keyboard dismissal and return focus. Stock adjustments and expiry cleanup also have separate review pages.
- **Performance:** Catalog, users, permissions, orders, transactions, and report lists are paginated. The migrations index selected identifiers, statuses, and dates.
- **Backup/recovery:** Administrators manage database backups outside the application. An application backup or restore workflow is not implemented.
- **Privacy:** User management is administrator-only. Staff Activity Log queries enforce actor ownership, and the application restricts audit metadata to administrators.

## 8. Acceptance criteria

- Unauthenticated users cannot access protected pages. Server-side authorization is enforced independently of navigation.
- Administrators can create, edit, deactivate, and reactivate users. Staff cannot create accounts or change roles.
- Both roles can self-deactivate with the current password and confirmation. Sessions are invalidated and history is retained. The last active administrator cannot self-deactivate.
- Category codes and committed SKUs remain fixed. Auto SKU previews are tied to the user and category, save the exact reserved SKU once, and are rejected if expired or mismatched. Custom SKUs cannot collide with saved or actively reserved codes.
- Stock-in records the applicable manufacturer lot, batch, quantity, and unit cost. It rejects missing expiry dates for expiry-tracked items and supplied dates for non-expiring items. The lot requirement follows the item’s expiry and batch tracking rules.
- Stock-out is an internal issue. It uses FEFO for expiry-tracked items and FIFO for non-expiring items, records each batch allocation, and rejects quantities above eligible stock.
- Receipts update the moving weighted-average cost. Stock-out lines retain the applicable average cost, and reports value on-hand inventory in PHP.
- Staff can submit a Create Purchase Orders request. Approval grants draft creation until revocation, without changes to the staff role. Rejection creates no grant. Revocation removes draft access and preserves review history.
- PO draft creation offers low-stock suggestions and a choice of all active items. Ordered or partially received orders contribute to on-order stock. Deliveries change on-hand stock only when posted.
- A partial purchase-order receipt requires a discrepancy note, retained on the receipt and in the audit history. Exact fulfillment can be posted with no note. Ordered and received quantities remain separately recorded. An over-receipt is rejected.
- Transaction archive and restore preserve the original record and balances. Reversal creates an auditable compensating record. Stock adjustments require a valid review and record before/after quantities.
- Low-stock and expiry reports match the stored thresholds and batch quantities. Non-expiring items are excluded from expiry alerts and cleanup.
- Dashboard and Stock Summary stock-in/out totals come from posted transactions. Dashboard category valuation matches physical on-hand valuation, and expiry risk counts only dated, in-stock batches for expiry-tracked items. The SVG and its data table print together regardless of the screen view.
- Table and Charts switch the visible representation and remember the choice for the session. Light, Auto and Dark apply before first paint. The emblem appears in the shell, favicon and print header, and the full logo appears on guest pages.
- Excel downloads preserve report filters and actor visibility. Text cells remain literal, monetary cells are numeric, and successful workbook generation is audited. A missing dependency displays a report message.
- Automated database tests check the dedicated MariaDB schema before refreshing it.
- The cleanup preview leaves inventory unchanged. Confirmation quarantines only still-eligible previewed batches and creates an audit entry when batches change.
- Search, filters, pagination, and browser print work for the applicable lists and reports. Cancelling an in-app confirmation leaves the form unsubmitted.
- Staff Activity Log results contain only their own entries, including through filters. Administrators can view all activity. Both roles can view shared Transactions and Stock Adjustment History subject to their access rules.

## 9. Build sequence (implemented modules)

1. **Foundation:** Laravel application, database, authentication, roles, layouts, migrations, and administrator setup.
2. **Master data:** Categories, suppliers, items, SKU generation and reservation, validation, search, and pagination.
3. **Inventory ledger:** Batches, stock-in, stock-out, atomic posting, printable records, and core tests.
4. **Dashboards and reports:** Stock summary, movement history, low-stock and expiry views, and role-scoped Activity Log.
5. **Users and permissions:** User management, account settings, permission request review, and draft-creation grants.
6. **Procurement:** Purchase orders, receiving, and discrepancy notes.
7. **Audit and cleanup:** Activity logs, adjustments, expiry quarantine, archive, and reversal.
8. **Verification:** PHPUnit feature/unit tests and Node-based frontend tests. Production checks are listed below.

## 10. Confirmed requirements and defaults

1. Login uses a username and password. Account creation requires a unique email, which the account workflow uses for password recovery and verified email changes.
   Demo tools are restricted to local/testing environments; the one-time dry-run-first login command preserves user IDs and history, and normal password-management policies remain unchanged.
2. The application uses Laravel 12. Its documented local setup uses XAMPP MariaDB and PHP with BCMath and PDO MySQL.
3. The default near-expiry threshold is 90 days and administrators can change it. Expiry-tracked items use FEFO. Non-expiring items use FIFO and are excluded from expiry alerts and cleanup.
4. Stock-out is an internal issue. Philippine pesos (PHP) are used for inventory valuation. Sales, tax, payments, and invoicing are outside the implementation.
5. Administrator and Inventory Staff are the two roles. Inventory Staff submit Create Purchase Orders requests. Administrators decide requests and may revoke an active draft-creation grant. Stock Adjustment History requires no temporary grant.
6. Administrators manage purchase orders and linked receipts. A staff grant permits draft creation only and remains active until revoked. Staff can post standalone stock-in/out and read transaction history. Staff Activity Log access is limited to their own entries.
7. Catalog records and accounts can be deactivated. Transactions can be archived or restored. A reversal creates a separate, linked movement. Cleanup quarantines expired batches and preserves the history.
8. Receipts and reports support browser printing and print-to-PDF where available. Excel (.xlsx) is the sole downloadable report format and uses each page's filters and access rules.
9. Inventory valuation uses moving weighted-average acquisition cost. Receipt lines retain actual cost and issue lines retain the moving-average cost at posting.

---

## Not implemented / future work

- A dedicated PDF library for exports, barcode scanning, file uploads, multi-branch inventory, and inter-branch transfers.
- A separate item pricing or price-history workflow, a sales or payment workflow, and any delivery penalty formula.
- Additional request types for access or for profile/email changes through Permission Requests. Current profile and email changes are handled in Account Settings.
- Automated backups and restore workflows and a full end-to-end browser test suite. The current frontend suite tests JavaScript interactions with the Node test runner.

## Open questions for the author

- Should any additional permission request types be supported beyond Create Purchase Orders?

- Does the project adviser approve the current role assignments as changes to Milestone 4, including staff draft creation by grant and staff-only visibility of their own Activity Log?
- Is moving weighted-average acquisition cost the approved valuation policy, and is quarantine followed by a manual adjustment the approved final disposition for expired stock?
- Should excess deliveries continue to be refused, or should a separate over-delivery workflow be specified?
- What backup/restore procedure, HTTPS and secure-cookie configuration, and accessibility verification are required for production? The repository does not establish deployment settings or formal conformance.

### Adjustment history clarification

The Operations ribbon has one Adjustment history link. Its canonical route is /transactions/adjustment-history, defaulting to Active. Active, Archived and All retain the previous row sets, including reversals of adjustments, and share filters, counts, pagination, printing and Excel export. Both roles retain read access; archive, restore and reversal remain administrator-only receipt actions. Legacy adjustment-list URLs redirect with their query parameters and previous view preserved.

Adjustment reasons and explanations come from existing transaction notes. Signed quantities and Increase/Decrease come from grouped ledger lines; reversals retain the Reversal label. The former supplier/requester display was batch provenance; supplier filtering now applies only to stock-in records. Old references remain immutable, searchable by full or abbreviated display, and full in print, on receipts and in exports.

A new adjustment review commits an ADJ-number reservation before stock posting. The independent adjustment_reference_sequences table stores singleton id and unsigned last_number, initialized above existing numeric ADJ references. Locked increments, the existing unique transaction reference index and unreclaimed reservations prevent reuse. Numbers have at least six digits and grow beyond six. Other document reference formats remain unchanged.

### Transactions list clarification

Transactions has one canonical page at /transactions/history, titled Transactions, with the subtitle Search posted stock movements and open printable records. A shared accessible counted Active / Archived / All link switch is reused by Adjustment history. Active is the default; invalid view values fall back to Active. Counts use one aggregate query over the same filtered role-visible records. All is the union of Active and Archived, and reversals and reversed originals retain their previous visibility.

The Operations ribbon has one Transactions link. Transactions appears only in Operations; its Active, Archived and All views retain the same URLs and filters. Other module actions retain their role checks. The legacy /transactions endpoint redirects with HTTP 302 and preserves view, filters and pagination parameters. Receipt routes remain unchanged. Excel and print use the selected view and existing authorization and audit rules. Archive, restore and reversal remain administrator-only receipt actions. No stored data or table structures change.

### Item units clarification

config/units.php defines the lowercase allowed units piece, box, set, kit, pack, pair, bottle and roll with readable labels. Add/Edit item has a required Unit of measure select, retaining valid old input and an item's legacy current value. A progressive reorder helper describes quantities in the selected unit. Lists, receipts, print and Excel retain the stored unit; Excel unit cells remain explicit text.

Once any batch, stock transaction line (including adjustment/reversal), or purchase-order line exists, the unit is locked in the form and checked under the item-row transaction lock on save. Zero stock and cancelled orders do not remove history. Unused items can change to a configured unit. Legacy units are never normalized automatically; form-only preservation tokens protect blank and whitespace-padded values. The Issue order label replaces Expiry tracking in the item form without changing expiry_tracked values, category defaults, SKU generation, allocation or valuation. No table change is required.

### Type-aware transaction details

Transactions, Adjustment history, receipts, print and Excel share one formatter. Details shows From plus the supplier for stock-in, To plus the requester for stock-out, Reason plus stored notes for adjustments, and Reverses plus the original reference for reversals. Missing values and unsupported types show a dash. Long text uses escaped native details/summary expansion and prints in full. Excel has one Details text column with the same label prefix and unabridged value.

The Supplier (stock-in) filter is enforced as stock-in only, including crafted URLs. Adjustment history has no visible supplier selector. Search includes references, type-appropriate supplier and requester names, stored notes/reasons and reversal target references. Existing permission checks, view counts, archive/reversal logic, quantities and valuation remain unchanged. Historical supplier IDs on adjustments are retained batch provenance and are never displayed as adjustment parties. No stored data or schema is changed by this presentation update.

### Near-expiry warning clarification

The warning threshold is inventory_settings.near_expiry_days on singleton row 1, with a default of 90. Administrators may save whole numbers from 1 to 365; staff see a disabled field and cannot POST the setting. The compact days field has associated help, preserved invalid input and an adjacent error. Expiry watch shows its saved Manila cutoff and the unexpired tracked batch count with positive remaining stock. Expired batches remain listed and the expiry date itself is expired. The legend uses on or past the expiry date, within the window and beyond the window.

A real change appends one readable expiry_settings_updated activity entry with old/new values, actor and timestamp. Unchanged saves and failed validation create no change entry. Readers use the saved setting without a persistent cache. Dashboard warnings, Stock Summary charts, Expiry watch and Inventory/Issue order flags refresh on the next request. The existing fixed 30-day chart bucket is retained. Both Excel export modes show the configured window in the expiry sheet title block, and Expiry watch's print header states the window. Saving the threshold never changes stock, eligibility, quarantine, valuation or history; no schema or automatic data migration is required.


### Ribbon link uniqueness

Each module ribbon lists each destination once. Section links take precedence over matching page actions; empty action groups and trailing dividers are not rendered. Purchase orders has one Create purchase order section link, retaining its icon, active state and existing permission checks. Receipt history shortcuts and All orders page actions reuse the corresponding section link. Distinct query-string destinations remain distinct. Contextual filter Reset, form Cancel, summary-card and chart links remain in the page. Each page has one home module, with no cross-module section shortcuts. Identical labels for different destinations are not silently removed and are checked by the navigation tests.


### Page-owned navigation and export range

config/navigation.php is the single page-to-module map. Named routes use their existing names; unnamed routes use their existing URI pattern and route parameters. The existing low=1 Inventory filter identifies the Low stock page. Route names, URLs and middleware are unchanged. Unassigned application routes or new constrained page types fail the navigation tests. Detail and form pages highlight their parent section.

Monitoring owns Expiry watch, Low stock (/catalog/items?low=1), Activity log and Permission requests. Operations owns Stock-in, Stock-out, New adjustment, Transactions, Adjustment history, Purchase orders and Create purchase order, subject to existing permissions. Reports owns Stock summary, Supplier directory and Delivery history. Dashboard, Inventory and Administration retain their existing sections. Module pills navigate normally; keyboard arrows move focus without changing the current page's home. The active pill and its section link carry aria-current="page".

Print, Export Excel and Export all reports remain page actions where already supported, including Monitoring reports. Export all reports opens an accessible native dialog with From, To, Cancel and Download. It defaults to the last 30 Manila calendar days and validates an inclusive range of at most 366 days in the browser and on the server. The ribbon has no inline date inputs. Existing working page filters, including expiry-date filters on Expiry watch, remain in their page forms. Without dialog support or JavaScript, the existing export link downloads the default range. Print remains light and hides the shell and export dialog.
