# Resolving an unknown badge in AT2

Apply database/sql/fingerprint_identity_links.sql once to Att2000_V4 under the DBA account after checking the database backup. It grants SELECT and INSERT on the new table only. There is no baseline refresh or Laravel migration. The dashboard leaves create and link controls disabled until the table is available. The registration request table, adms.register_device_employee procedure and dedicated legacy writer must already be provisioned. Keep ZKTECO_EMPLOYEE_REGISTRATION_AUTO=false for manual review.

## Workflow

* For an authorized new staff member confirm the original badge with HR and enter the verified name (up to 40 ASCII characters including a Latin letter). Review the preview and confirm within five minutes. This uses the existing attendance directory procedure. It does not create a payroll or ZenHR record. The legacy writer commits separately. If interrupted, check the directory and request ledger before retrying.
* For an incorrect source PIN, verify an exact existing badge and the name shown before confirming. This binds only the selected version, source and finger slot. The terminal PIN and punch history remain unchanged. Arrange correction at the source separately. A different target for another finger under the same unknown badge is blocked. No future template inherits approval.
* Reject finger dismisses one version. Employee registrations > Reject registration rejects a pending named registration and blocks distribution for that device and badge. Neither action removes data from a device.
* Check each approved identity again before selecting the separate distribution button. No link or creation submits device jobs. Avoid linking test badges to real identities.

## Staging checks

1. Use synthetic data and an isolated database. Deny non-admin, wrong host and missing CSRF submissions. Confirm no write on preview, cancel, expired confirmation, stale hash, changed person or conflict.
2. Create one badge for three new slots. Verify one new directory row and three independent pending fingerprints. Reject one, leaving two. Check no user or template commands.
3. Link a different synthetic badge to an existing employee. Check the original biometric row stays untouched. Approve only one slot, inspect the effective badge in delivery status and verify duplicate feedback stays hidden. Change the directory name before poll and check that delivery stops.
4. Do not roll back to code that ignores links with linked deliveries pending. Preserve the audit table.
