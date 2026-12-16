# Staff Chat · 17 December 2026

## Scope and acceptance

**Observed** on local base `68f282a` with pre-existing local access hardening. The staff workspace has reminders and formal handovers, but no shared conversation. A staff account can be used without a linked HR file.

**Implemented** for Tivoli staff by Codex. Staff share one text conversation at `staff-chat.php`, linked from Overview. Every active staff sign-in with effective workspace permissions can participate, including custom roles. Show names, UTC timestamps, older messages and an individual unread count. Preserve existing authentication, roles, idle expiry, handovers, approval controls, audit visibility and all guest and financial records. No file uploads, external delivery, private conversations or automatic deletion.

**Risk** involves access to internal messages and an additive schema change. Use authenticated, non-cacheable reads, CSRF-protected writes, explicit account checks and escaped text. A retry of the same send must return one message and one audit event, with no text in the audit log. Verify duplicate and conflicting requests, access revocation, stale sessions, scrolling, phone and desktop layouts, and isolation when the schema is missing. Test only against synthetic records on a verified local test server. Roll back by withdrawing the chat route, navigation and code while retaining all three chat tables and audit events. Hosted rollout requires separate approval and recovery evidence.

## Implemented and verified locally

Open **Overview → Staff Chat** or use **Menu → Staff Chat** on a phone. Choose **Send** or press Ctrl/Cmd+Enter. Enter makes a new line. All participating accounts, including newly authorized staff, can see the shared history. Keep guest, HR and payment details in their restricted workflows. A chat message has no effect on a handover, approval, room status or transaction.

- The protected page and JSON feed use the shared sign-in guard, current session version, employment restrictions and active role grants. A stale tab cannot send as a different sign-in. Background requests do not refresh idle time. Unavailable setup keeps the link hidden and the endpoint closed.
- The active chat checks for new messages every five seconds. Other visible workspace pages check only the count every 30 seconds. A mobile menu dot indicates new activity. The count excludes the sender's own messages and advances through the latest message when the end of the chat is visible. This is a personal position in the conversation, never evidence of another person's acknowledgement. History loads in groups of 40.
- Messages are plain text, up to 2,000 Unicode code points and 30 sends per account per minute. Name snapshots, UTC timestamps and bodies are stored in the database. The audit trail records opens and successful sends without message text. There is no automatic expiry, edit or deletion. Each send uses a random key unique per account. The security transaction serializes sends and commits the message and audit together. A lost response can be retried with the same key.
- Migration `012_staff_chat.php` adds `staff_chat_messages`, `staff_chat_reads` and the readiness marker `staff_chat_schema`. It checks the existing access installation, keys and InnoDB engine. Setup creates no accounts or grants and performs no edits to guest, HR, financial or existing user rows. The public build supports access version 3, where removing an assignment removes its link, and installations with both active assignment flags. Incomplete assignment flag installations are rejected. The compatibility update only changes the access preflight in migration 012. Its table definitions and stored data are unchanged. The SHA-256 of the Git version of migration 012 with LF line endings is `D174F4537C11A503039A18BC81533FF654605FB6A1159C9B9F0F40BBD40F0A37`.

### Checks on the local implementation

- PHP 8.2.12 `php -n -l` passed on all 12 changed PHP files. `node --check public/assets/js/staff-chat.js` passed. `python -B -X utf8 tests/Contract/apache_routes.py` passed nine public routes, seven private paths and the default deny rules. `php tests/Contract/access_navigation_permissions.php` passed 53 assertions.
- On a fresh disposable MariaDB 10.4.32 instance on loopback port 3307 with the synthetic marker, isolated test account, dedicated directory and `TIVOLI_TEST_MODE=1`, ran `php scripts/setup-staff-chat.php --confirmed-local tivoli_auth_test` repeatedly, including after messages existed. An interrupted installation with no readiness marker hid the link and returned 503 for page, feed and send.
- `php tests/Integration/staff_chat.php` passed 13 checks including idle expiry, custom roles, inactive assignments, disabled accounts, stale sessions, forced password changes, chronology, rate limiting, rollback on audit failure and recovery. A separate five-process simultaneous retry produced one message and one audit event.
- `python -B -X utf8 tests/Contract/staff_chat_http.py` passed on the marked synthetic service on port 8099. Coverage included anonymous access, mismatched account, CSRF, sender-field rejection, Unicode limits, multiline text, duplicate and conflicting requests, sender labels, paging, count-only responses, per-reader cursor order and logout.
- Chrome with synthetic sessions checked 320, 375, 390, 768, 1024 and 1440 pixel widths, literal markup, rapid double click, composer reset, history scroll, automatic arrival of a second user's reply, unread indicators on another screen, mobile drawer navigation, and clearing content after logout. A combined browser run lost its temporary helper after navigation. Running the layout and interaction checks in a fresh browser context passed.
- A separate code review flagged a missing install gate and read-position primary key check. Both were added and rechecked before local activation.

### Checks on the public candidate

Exported the selected Git files into a temporary directory, separately from all local configurations. PHP syntax checks on 12 files, JavaScript syntax, nine public and seven restricted route checks and 52 access presentation assertions passed on that export. The integration and HTTP tests passed with both the original access version 3 and the newer assignment flags. The partial flag installation was rejected. The extra local access presentation assertion belongs to separate access work.

For the HTTP tests, set the test-only environment variables `TIVOLI_CHAT_TEST_ADMIN_EMAIL`, `TIVOLI_CHAT_TEST_ADMIN_PASSWORD`, `TIVOLI_CHAT_TEST_CLERK_EMAIL` and `TIVOLI_CHAT_TEST_CLERK_PASSWORD` for two distinct synthetic accounts. Use only addresses ending in `@example.invalid`. The test server must return its synthetic mode marker. Never use real accounts.

### Local activation and recovery

Verified the local URL, exact configured database, port 3306, XAMPP data directory, required transactional tables, assignment flags, user ID type and absence of pre-existing chat tables. Ran `php scripts/setup-staff-chat.php --confirmed-local <verified-local-database-name>` on this local installation only. Verified all three tables, version 1 and signed-out Apache responses of 302 for the page, 401 for the feed and 200 for CSS and JavaScript. No test accounts or test messages were inserted into the active database.

The hosted system remains unchanged. For recovery, withdraw the chat route, shared menu changes and page together. Retain all three tables and the audit history. Review partially installed tables before repeating the additive setup. Physical-device checks, host-specific MySQL compatibility, backup and restore evidence, retention policy and hosted release approval remain separate.
