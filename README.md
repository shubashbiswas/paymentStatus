# Payment Status Plugin for OJS

The Payment Status Plugin adds a `Payment Status` backend dashboard page to Open Journal Systems (OJS 3.5). It integrates natively into the OJS backend sidebar and follows the Reviewer Directory layout and component architecture.

## What It Does

- Adds a native `Payment Status` sidebar link via `TemplateManager::setupBackendPage` with a right-aligned pending payment badge.
- Supports **Authors** (`My Author Payments`), **Site Administrators**, **Journal Managers**, and optionally **Section/Sub Editors** (with a toggle between `My Author Payments` and `All Journal Payments`).
- Tracks Submission Fees, Publication Fees (APC), and Fast-Track Review Fees across `Pending`, `Paid`, and `Waived` statuses, including payments completed by third parties or confirmed by managers.
- **Payment Records tab**:
  - Interactive status tiles (`All`, `Pending`, `Paid`, `Waived`, and `Overdue`), currency-grouped paid totals, status breakdown bar & legend pills.
  - Collapsible filter drawer (`Fee Type`, `Payment Method`, `Currency`, `Date From`, `Date To`, `Overdue only`), search, sorting, server-side pagination, URL query-string state sync, and **CSV / XLSX** export.
  - Author actions: `Pay Now`, printable **Pro-Forma Invoice** / **Official Receipt**, optional **Request Waiver**, and **Submit Proof of Payment** (stored in `files_dir` with optional payer name, transaction reference, and payment date).
  - Manager actions (in `All Journal Payments` scope): `Mark Paid`, `Waive Fee` / `Remove Waiver`, `Send Reminder`, and `View Proof` / `Verify Proof` / `Reject Proof`.
- **Revenue & Analytics tab**: Collection rate, waiver rate, average time to pay, outstanding pending volume, overdue count, and breakdowns by fee type, payment method, and month.
- **Payment Methods & Guidelines tab**: Per-journal Bank Transfer, PayPal / Online Payment, International Transfer, and Manual Payment instructions configured via **Settings → Website → Plugins → Payment Status Plugin → Settings**.

## Files

```text
paymentStatus/
├── PaymentStatusPlugin.php
├── PaymentStatusHandler.php
├── index.php
├── version.xml
├── classes/
│   ├── PaymentStatusService.php
│   ├── ReceiptGenerator.php
│   ├── SpreadsheetWriter.php
│   ├── form/PaymentStatusSettingsForm.php
│   └── migration/PaymentStatusInstallMigration.php
├── locale/en/locale.po
├── templates/
│   ├── paymentStatus.tpl
│   └── settingsForm.tpl
├── assets/
│   ├── css/paymentStatus.css
│   └── js/paymentStatus.js
└── README.md
```

## Routes

- `/{journalPath}/paymentStatus`
- `/{journalPath}/paymentStatus/data`
- `/{journalPath}/paymentStatus/export`
- `/{journalPath}/paymentStatus/pay`
- `/{journalPath}/paymentStatus/submitProof`
- `/{journalPath}/paymentStatus/downloadProof`
- `/{journalPath}/paymentStatus/reviewProof`
- `/{journalPath}/paymentStatus/confirmPayment`
- `/{journalPath}/paymentStatus/toggleWaiver`
- `/{journalPath}/paymentStatus/sendReminder`
- `/{journalPath}/paymentStatus/requestWaiver`
- `/{journalPath}/paymentStatus/receipt`

## Development Validation

```powershell
Get-ChildItem plugins/generic/paymentStatus -Filter "*.php" -Recurse | ForEach-Object { php -l $_.FullName }
node --check plugins/generic/paymentStatus/assets/js/paymentStatus.js
```

## License

Distributed under the GNU General Public License v3.0. See `docs/COPYING` in the OJS installation.
