# KNZ Quotations

PHP + MySQL version of the KNZ Quotations workspace, built for Hostinger shared hosting.

The interface is the original app (export v12): same markup, CSS, pages and workflows.
Only the storage layer changed — records are saved in MySQL through a PHP API instead of the browser's localStorage — plus sign-in and a one-time installer.

- No Node.js, Composer, build step or cron job. Upload / deploy and open the site.
- Requirements: PHP 7.4+ (8.x recommended) with `pdo_mysql`, `mbstring`, `dom`, `curl`, `openssl`; MySQL 5.7+ / MariaDB 10.3+.

## Deploy on Hostinger (GitHub)

1. **hPanel → Databases → MySQL Databases**: create a database and a user, note the name, username and password.
2. **hPanel → Advanced → Git**: add this repository, choose the branch, leave the install path empty so it deploys into `public_html` (it must be empty the first time). Turn on **Auto deployment** and add the webhook URL it shows to GitHub → Settings → Webhooks if you want every push to go live.
3. Open your domain. The installer appears once: enter the database details, create the administrator, and press **Install and lock setup**.
4. Sign in with the administrator email and password.

The repository root is the web root, so `public_html/index.php` is this repo's `index.php`. It also works from a subfolder (for example `public_html/quotes`).

### What a Git update never touches

| Kept on the server | Where |
| --- | --- |
| Database contents | MySQL (not in the repo) |
| Installed configuration, encryption key, install lock | `storage/config.php`, `storage/installed.lock` (git-ignored) |
| User files | `uploads/` (git-ignored) |
| Product data sheets (PDF) | `storage/datasheets/` (git-ignored, served only through the signed-in `api/datasheet.php`) |

Back up the database (hPanel → Databases → phpMyAdmin → Export), `storage/config.php` **and** `storage/datasheets/`.

## Product data sheets, videos, groups & import

Open a product and use **Data sheet (PDF)** to upload one (PDF, up to 15 MB; replace or remove it any time) or **Product video (YouTube link)** to attach a YouTube URL. On a quotation line whose product has a data sheet, tick **Attach data sheet**. Products can be organized into **Product groups** (managed in Settings), exported to Excel, and bulk-imported via **↑ Import** (`.xlsx` or `.csv`). **Product history** lists quoted prices per product over time.

## Updating

Deploy the new code. If a release changes the database, the app upgrades it automatically on the first page load (the applied version is recorded in `storage/schema.version`).

## Installer and lock

- `install/` runs only while neither `storage/config.php` nor `storage/installed.lock` exists. Afterwards it redirects to the app.
- If those files are ever lost and the installer is pointed at a database that already contains an installation, it does not reset anything: it only reconnects, and only when given the email and password of an existing Admin.
- `storage/` and `app/` are denied by `.htaccess`; the config file additionally refuses to run when requested directly.

## Accounts and roles

Every user has one role. Open **User management → New role** (or click a role) to set:

- **Modules they can open** (all · none): Overview, Quotations, Orders / POs, Customers, Products, Settings. Quotations, orders, customers and products can be ticked **view only**. Unticked modules disappear from the menu and are blocked on the server. **Reports** (price history) opens for anyone who can open Quotations, and shows only the quotations that user can see.
- **What they can do** (all · none): Add, Edit, Delete, Create orders, See everyone's records (otherwise only quotations and orders they created), Export, Change settings, Manage users.

**Super Admin** always has every right. **Sales** and **Viewer** are built-in starting roles: they can be edited but not deleted. A role still assigned to users cannot be deleted. Someone with *Manage users* who is not a Super Admin cannot create or assign a role with more rights than their own, change their own role, or manage Super Admins. On upgrade, accounts that had custom per-user access get their own role ("Custom: name") with the same access.

Roles are enforced on the server; a blocked action shows a message and the screen reverts.

- **Add user** (User management): the Admin is shown a temporary password once, in a box with **Copy password** and **Copy sign-in details**. The user must choose their own at first sign-in.
- **Reset password** (User management): opens a dialog where the Admin sets the new password directly. A strong password is filled in; keep it, press **Generate** for another, or type one (at least 10 characters, letters plus a number or symbol). Tick **Ask them to choose their own password at next sign-in** to make it a one-time temporary password; leave it unticked and it stays their password. The result shows the password once with copy buttons. No email or link is sent. The user is signed out everywhere. You cannot reset your own password here (use **Change my password**), and only a Super Admin can reset a Super Admin.
- **Disable / Enable** on each row turns an account off (signed out at once) or back on. Each row also shows the last sign-in and whether the user still has to choose a password.
- Temporary passwords expire after 72 hours.
- **Change password**: any user can change their own from the link on the sign-in page (`login.php?change=1`). Keep at least two Admin accounts: an Admin who forgets their password needs another Admin to reset it.
- The team list is visible to Admins only; other users see just their own account.
- If two people edit the same quotation, the second save is refused with a message instead of silently overwriting the first.
- **Sign out**: click the avatar at the top right.
- **KNZ team accounts**: on the workspace that has `info@knz.ae`, an update adds Habiba Fazil (finance@, Admin), Uday Thaker (sales@, Sales) and Sanu Joseph (marketing@, Sales) if they are missing, and names the info@ account Rahul Isaac if it is still called Kabeer. The new accounts have no password: press **Reset password** on each to issue its temporary password.
- Sign-in is limited to 5 failed attempts per account and address (20 per address) in 15 minutes.

## Follow-up reminders

The bell at the top right counts and lists the follow-ups that are missed, due today or due tomorrow: the **Next follow-up** date is tomorrow or earlier and the quotation is not Won or Lost (customers marked Inactive are left out). A Super Admin sees the whole team's; everyone else sees those on the quotations they created. The count blinks while any is missed or due today; tomorrow's alone do not blink or pop up (it stays still on devices set to reduce motion). Click the bell for the list.

The **Follow-ups** page (in the menu above Report, for anyone who can open Quotations) lists open quotations as Pending, Overdue, Due today, Upcoming or No date, with search and, for a Super Admin, a salesperson filter. **Day**, **Week** and **Month** show the follow-ups dated in that period; use ‹ › or the date box to move to another one.

The page opens with everything missed plus today. **Settings → Follow-ups page** changes that default filter and the day the week starts on (Monday, Sunday or Saturday), for everyone.

A reminder also pops up on every other page, one quotation at a time, and stays until it is dealt with:

- **Completed** clears the follow-up date; **Follow up again on** moves it to a later date. Both take it off the count and are recorded in the quotation's history. They need the right to edit quotations.
- **×** or **Close all** only hides the pop-up in that browser until the next day. The follow-up stays in the bell count.

## Lost quotations

A quotation cannot be marked **Lost** without a reason. Choosing Lost in a list asks for it first (Cancel keeps the old stage); in the quotation editor a required **Lost reason** box appears. The reason is shown under the stage in the lists and recorded in the quotation's history, and is never printed on the PDF. Moving the quotation to another stage removes it. Quotations marked Lost before this rule can still be edited without one.

## Quotation → Order / PO

- The **Create Order / PO** buttons and the Orders / POs page have been removed from the app, so new orders cannot be started from the screens. The order dialog, its rules below and existing orders are still in the code and database.
- The quotation is validated and saved first; if that fails, an error is shown and no order is created. **Save draft** only saves the quotation.
- Standard quotations keep all items, discounts, separate service / documentation charges and material-only VAT. Multi-option quotations need exactly one selected option per alternative group; standard items and separate charges are kept, and the selection is saved on the quotation.
- The result is a draft Sales Order or Customer Purchase Order linked to the source quotation's ID and reference. Creating the same selection and document type again opens the existing order; the database also refuses duplicates.

## Edit PDF

**✎ Edit PDF** in the quotation editor (or on an order's PDF preview) saves the quotation and opens its PDF in edit mode: reference, enquiry, prepared-by, introduction, remarks, item descriptions, quantities, units, unit prices, separate charges, note, terms and closing lines. **Save PDF changes** stores them on the quotation or order and recalculates the totals; **Cancel** discards them. Customer details, dates, discounts, VAT and options are changed in the quotation editor. Only accounts that can edit that area see the button.

## Sending quotations

In the quotation editor, **Send by WhatsApp** and **Send by email** save the quotation, build its PDF in the browser and offer:

- **Share PDF…** – opens the device's share menu with the PDF attached (phones, and Chrome/Edge/Safari on Windows and Mac); pick WhatsApp, Outlook, Gmail and so on.
- **Download PDF & open WhatsApp / email** – for browsers that cannot share files: downloads the PDF and opens the chat (`wa.me`) or email (`mailto:`) with the message, ready for the PDF to be attached.

The PDF is made with [html2pdf.js](https://github.com/eKoopmans/html2pdf.js) 0.14.0 (MIT), with jsPDF 4.2.1, html2canvas 1.4.1 and DOMPurify 3.5.2. The single file in `assets/vendor/` is loaded only when sending. It is built by `tests/pdf-library/build.sh`, which also explains how to upgrade it.

## Project layout

```
index.php  login.php  logout.php     pages
api/        data.php save.php datasheet.php quote-log.php user-password.php   JSON / PDF endpoints (session + CSRF)
app/        bootstrap.php Auth.php Security.php Repository.php, views/ (app.php, sidebar.html, topbar.html, login.php)   (not web-accessible)
assets/     app.css, js/ (the workspace UI, see below), auth.css (sign-in / installer), logos
install/    index.php (wizard)  schema.sql  seed.json (starter records from the original app)
storage/    created by the installer: config.php, installed.lock, schema.version, datasheets/   (not web-accessible, git-ignored)
uploads/    reserved for user files (git-ignored, scripts disabled)
tests/      browser test suite and deployment check (not web-accessible, not needed on the server)
```

### Front-end scripts (`assets/js/`)

The workspace UI is split by sidebar page. The files are plain scripts (no modules, no build step) that share one global scope, so `app/views/app.php` loads them in a fixed order:

| File | Contains |
| --- | --- |
| `core/state.js` | Boot data, current page and filters, shared helpers (`$`, `esc`, `money`, `plainText`, `save`, `uid`…) |
| `core/access.js` | What the signed-in account may see and do (the server enforces it) |
| `core/server.js` | Load, save, reload, sign out. Requests are asynchronous and queued, so the page never freezes and saves arrive in order |
| `core/quote-model.js` | Quotation rules: item groups and options, validation, VAT and totals, numbering, Currency Master lookup |
| `core/records.js` | Owners, dates, sorting, pagination (`pagerHtml`), date filters, Excel export |
| `core/forms.js` | Form fields, keyboard focus, rich-text toolbar |
| `core/ui.js` | Navigation, rendering, notices, action menu, confirmations, deletion |
| `core/followups.js` | Follow-up bell, pending count and reminder pop-ups |
| `core/router.js` | Page addresses (see below) |
| `pages/dashboard.js` … `pages/settings.js` | One file per page: Overview, Quotations (list, editor, send, PDF preview), dormant Orders / POs dialog, Customers (+ Payment Terms), Products (+ Groups, Data Sheets, Videos, Excel/CSV Import), Product History, Follow-ups, Reports (pipeline & price history), User management, Settings (+ Currency Master & Share Templates) |
| `main.js` | Start-up; loaded last |

### Page addresses

The workspace is one page, but every screen has its own address, so refresh, the browser's Back / Forward buttons and bookmarks open the same screen:

| Address | Screen |
| --- | --- |
| `#dashboard` `#quotations` `#customers` `#products` `#prodhistory` `#followups` `#reports` `#users` `#settings` | The sidebar pages |
| `#quote/<id>` · `#quote/new` | Quotation editor (an existing quotation · a new one) |
| `#preview/<id>` | Quotation print / PDF preview |
| `#order/<id>` | Order preview (existing orders) |

An address the account may not open, or a deleted record, opens the nearest allowed page with a notice. Leaving the quotation editor with Back, or refreshing it, asks before unsaved changes are discarded.

A new file must be added to the list in `app/views/app.php`. Code that runs when a file loads (not inside a function) may only use what earlier files define.

## Tests

`tests/` holds an end-to-end browser suite (Playwright). It installs the app through the real installer and then checks every workflow and the security controls: roles, CSRF, login lockout, script-injection payloads, edit conflicts, password flows, database upgrade and reinstall protection.

- **Automatically:** GitHub Actions runs it on every push (`.github/workflows/tests.yml`). A red cross on a commit means a check failed; do not deploy that commit.
- **Locally:** needs PHP, Node.js with Playwright (`cd tests && npm install && npx playwright install chromium`) and a disposable MySQL/MariaDB database whose name contains `test`. Every `knz_` table in it is wiped on each run.

```bash
KNZ_TEST_DB_NAME=knz_test KNZ_TEST_DB_USER=root KNZ_TEST_DB_PASS=secret tests/run.sh
```

The suite serves a temporary copy of the app, so it never touches a real installation's `storage/` folder.

To confirm that a deployed site keeps its private files private (read-only, safe on the live site):

```bash
tests/check-deployment.sh https://your-domain
```

`tests/` and `.github/` are denied by `.htaccess`, so they are not reachable on the server even though a Git deployment copies them.

## Run locally

```bash
php -S 127.0.0.1:8080
```

Then open http://127.0.0.1:8080 and install against a local MySQL/MariaDB database. PHP's built-in server ignores `.htaccess`, so use it for development only.
