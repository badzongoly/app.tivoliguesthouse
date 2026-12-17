# Owner reports, checkout follow-up and integrations

## Choose a view

| Question | Where to start | What to check |
| --- | --- | --- |
| What changed yesterday? | Overview → AI COO → Morning Briefing | Recorded payments, expenses, room activity and the same weekday a week earlier |
| Which items need attention? | AI COO → Exceptions | The responsible person, due date and original workflow |
| What did the daily figures include? | Dashboard → Daily Overview | Select the same date and check the receipt scope and any missing sources |
| What remains unresolved after checkout? | Check-In & Occupancy → Departures | Pending incidentals after checkout |
| What evidence was available when the report was saved? | Revenue Assurance → Saved runs | Report period, cutoff and version |

Access depends on the signed-in account and its current permissions. AI COO and Revenue Assurance require designated owner access.

## Read the figures

The Daily Summary uses the property date in Africa/Accra. Today's occupancy is current. A historical count refers to the end of the selected day. Unknown values and unavailable sources need further review. A zero is a measured value.

A recorded payment and a room charge can describe the same stay. Adding them together double counts the activity. Neither figure alone measures profit. Payments include applicable posted corrections. A later correction stays in its own posting period. Check the original stay and payment log for the details behind a discrepancy.

**Ask Tivoli** uses locally prepared answers. Use its links to open the existing workflow for a decision. A briefing refresh makes no financial entry.

## Pending incidentals

Before checkout, review pending items on the stay. If an item must remain open, enter the reason and confirm the exception. The pending item stays outside the final balance. The existing controls for unpaid balances still apply.

The owner can record a follow-up to request more evidence or finish the review. The follow-up preserves the original bill. Any actual correction or recovery must use the authorized financial workflow.

## Revenue Assurance

- **Daily briefing** covers a completed day. **Monday review** covers a completed Monday–Sunday week. Select the Sunday to review an earlier week.
- **Investigation queue** shows open issues. Check the linked records before deciding what happened.
- **Review current records** opens a preview. **Generate and save** keeps a snapshot. Regenerating retains earlier versions. Acknowledging a report records that it was seen.
- The included merchant statement fixture simulates reconciliation. It cannot certify receipt of funds. A missing statement leaves coverage unknown.

A scheduler, external delivery and model explanations require separate configuration. The manual reports can be reviewed without enabling those services.

## Optional OpenClaw Daily Summary

The [API endpoint](../public/api/v1/daily-summary.php) supplies aggregate figures. The [MCP connector](../scripts/openclaw/server.mjs) exposes one read-only tool, `daily_summary`. Its optional input is a date in `YYYY-MM-DD` format. Omit the date for today. Money values are decimal strings in GHS.

1. An authorized maintainer should review the [additive schema migration](../database/migrations/013_openclaw.php) for the intended installation. Publishing the source does not install it or issue access.
2. In **Settings → OpenClaw**, use **Create Key**. Store the downloaded file outside the repository and web root with access limited to the connector account.
3. Register the server as a local standard input/output process using Node.js 22 or later. Run `node` with the absolute path to `scripts/openclaw/server.mjs`. Set `TIVOLI_API_URL` to the approved HTTPS endpoint and `TIVOLI_API_KEY_FILE` to the absolute path of the private file. Keep the key value out of commands, source files and messages.
4. Compare a completed day's totals with Daily Overview for the same date. Use **Replace Key** to rotate access, then update the private file. **Revoke Access** stops the current key from working.

A client that sends its tool results to a hosted model can share the summary with that provider. For local-only reporting, use AI COO inside Tivoli or an entirely local client and model.

## Verify the code

Run these checks in a clean development checkout with the project autoloader available, PHP, Python 3 and Node.js. The MCP test uses a loopback fixture. The full layout check also requires a Chromium browser and the Python package `pypdf`.

~~~sh
php tests/Unit/api_guards.php
php tests/Unit/incidentals.php
php tests/Unit/incidentals_ui.php
php tests/Unit/openclaw_summary.php
node tests/Unit/openclaw_mcp.mjs
python -B -X utf8 tests/Contract/assurance_offline.py
python -B -X utf8 tests/Contract/assurance_layout.py
~~~

Database and authenticated HTTP tests require a separately marked disposable installation with synthetic accounts. They create test records. Keep real payment, messaging and model services disconnected. Check permissions, concurrent submissions, audit rollback, report versions and original record integrity before release.
