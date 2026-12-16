# Access schema version 4

This release requires the account, role and permission changes to be installed together. It preserves existing assignments and tracks whether each assignment is active.

## Installation order

1. Confirm the target database, recovery plan and backup with the installation owner. Rehearse on an isolated copy. Record counts of users, role links and permission links for comparison.
2. Pause incoming requests and stop workers using the previous version. Use an installer account with permission to apply the schema changes.
3. For the standard local development installation, run `php scripts/setup-access.php --confirmed-local` from the application root. The command accepts the standard local database or the verified synthetic instance in test mode. It is not a hosted deployment command. Never repoint a configuration to bypass a target check.
4. Verify that migration `011_assignment_active.php` has prepared both assignment tables and the access schema reports version 4. Compare the user and assignment counts. A repeat run must preserve the state of inactive assignments.
5. Start only matching application and worker versions. Verify sign-in, allowed and denied access, permission changes and session renewal with designated test accounts in the rehearsal environment.

## Recovery

If a check fails, keep traffic paused. DDL can commit separately from a later setup step. Check both table definitions before resuming the additive installer. Preserve all existing links, audit history and financial records. Use a compatible release or a reviewed forward repair. Earlier readers do not understand inactive assignments.
