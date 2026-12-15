# New fingerprint inbox on AT2

Use the same ADMS SQL Server database as the running application. Verify the deployment revision and back up the database first. Check the original roster against active and offline ADMS devices and confirm their ingress permissions. Inspect outstanding authorized jobs before changing any delivery permissions. The dashboard does not cancel existing decisions.

## Cutover

Run only the following migration under the migration account, once. It briefly takes an exclusive lock on adms.employee_biometrics. Schedule it outside peak punch times. The runtime account needs read access to adms.fingerprint_baseline.

```sh
php artisan migrate --database=sqlsrv --path=database/migrations/2026_12_15_000001_snapshot_fingerprint_inventory.php --force
```

The cutoff covers valid templates already stored in ADMS. An unseen historical upload can still require review. Preserve the baseline if reverting the application. No template bytes are copied to the baseline. Protect version hashes as sensitive data.

## Acceptance checks

1. Verify the AT2 dashboard shows no baseline entries. A missing baseline should show unavailable. Confirm unauthorized users cannot access either route.
2. Check that enrolled terminals negotiate EnrollFP and ChgFP. Numeric masks require firmware-specific configuration. Do not bulk request historical templates.
3. In staging, upload a synthetic fingerprint from a registered source. Check that one pending entry appears within 30 seconds and no device command is queued. Replay it from another device and expect one entry. A changed version should appear separately.
4. Reject an entry and replay it. Verify no new entry or command. Change a version while the form is open and verify stale approval is refused.
5. Approve a test template. Check one decision per other eligible device, no source command, and no duplicates after repeated submission. Check that conflicts are held and an offline target waits. Verify ACK status on the delivery page.
6. Verify authorized polling and callbacks individually. ZKTECO_FINGERPRINT_REVIEW_DISPATCH must be enabled for delivery. Use authenticated terminals or verified source bindings. A pilot-only allowlist does not enable fleet delivery. Never expand serial-only access implicitly. Confirm attendance, face uploads and ZenHR continue normally.
