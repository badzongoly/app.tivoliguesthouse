# Staff access and workspace updates

## Before updating

Follow the [access upgrade instructions](ACCESS_UPGRADE.md) for version 4. Install the schema and application together. Publishing the source does not install it on a server.

## What staff will see

- Staff access reflects current roles and permissions. If someone else has already changed an assignment, reload the page to review their changes before saving.
- Available downloads and exports depend on the signed-in account. Spreadsheet exports preserve text values. The audit trail records export and document access decisions.
- Use Check-In & Occupancy for current stays. The older room and bill links show details only. Existing records remain available.
- When adding an extra, choose whether to charge the room or record a payment now. On the payment and balance forms, select Cash or MoMo. The statement for a completed stay is labelled Final Statement once the bill is final.
- Weekly review shows receipt totals first. Staff can return to the previous completed week and see a warning if deposit totals are unavailable.
- The stock cost review retains the selected period and item search when opening an item and returning to the list.

## Regression checks

Use a disposable, marked synthetic installation following [the testing guide](TESTING.md). Keep generated accounts, private configuration, test mail, attachments and results outside version control. Disable real delivery. Never point the tests at operating data.

- Run `php tests/Contract/access_navigation_permissions.php` and `php tests/Unit/csv_export_text.php` for offline checks.
- With the synthetic service available, `php tests/Integration/access_runtime.php` verifies assignment changes and session behavior under a limited account. The separate test installer needs permission to prepare and remove its temporary fixture.
- Run HTTP contracts on the marked synthetic server after their fixtures are prepared. Set `TIVOLI_TEST_ADMIN_PASSWORD` for the access contract and `TIVOLI_TEST_STOCK_PASSWORD` for the stock evidence contract using the matching synthetic accounts.
- `python tests/Contract/stays_legacy_guard.py` starts its own temporary server against the marked test database. It checks read access, denied writes, audit counts and preservation of the underlying records.
- Exercise payment choices, room charges, checkout, weekly review, stock search and Cancel on a phone and a larger display. Verify denied actions with a separate staff account.
