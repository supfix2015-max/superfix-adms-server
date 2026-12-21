# Branch fingerprint inventory

Use the AT2 admin sidebar under Fingerprint Management. This build reuses adms.employee_biometrics, fingerprint_sync_reviews, employee_registration_requests, the original directory and existing approval workflow. Do not rebuild the baseline. No schema change.

## Deployment

* Verify the running revision includes the December identity workflow and its SQL prerequisites. Back up SQL and retain the previous image. Use one application with both hosts sharing the same protected Laravel file cache and locks. Separate containers with isolated file caches cannot share scan evidence.
* Check the original registry and serial assignments before enabling ADMS_PILOT_ENABLED=true and ADMS_ALLOW_HISTORICAL_DEVICES=true. Keep existing authentication and network controls. Verify EnrollFP and ChgFP in TransData on reconnect. Numeric masks need firmware-specific configuration.
* Review outstanding jobs before setting ZKTECO_FINGERPRINT_REVIEW_DISPATCH=true. Keep general command dispatch and automatic employee creation off. For collection and fleet delivery configure per-terminal tokens or existing verified source bindings with the correct trusted proxies. Serial-only is insufficient. Use protected transport. No credential belongs in Git.
* Run php tests/fleet.php and build the container. Test on isolated terminals first. Check both hosts, admin access, punches, new enrollments, command responses, and firmware support for DATA QUERY FINGERTMP. Never mark a timeout as success.

## Reconciliation

1. Collect from all branches. Each allowed device receives one query at its next authorized poll. No deletion, reset, or user account updates. Refresh to see acknowledgments. The request covers registered active and offline devices only. No polling, unsupported firmware or missing ACK means incomplete.
2. Compare the device's enrolled finger count independently against unique uploaded slots. Confirm only after all batches arrive and the terminal has been quiet for at least 30 seconds. PUSH uploads may interleave with live enrollments. Restart collection if the device changes during verification. File cache contains temporary hashes, never template bytes. Scan evidence expires after 24 hours or on cache loss.
3. Filter Present at A and Missing at B. Stored means older evidence, not current presence. Stale server records, prior delivery decisions, conflicting templates and unverified devices are excluded from automatic replacement. Investigate those separately. Resolve name conflicts against the directory. No new employee is created by fleet sync.
4. Review and approve ready rows, up to 25 slots per page. With Missing at selected, only that device is targeted. With no destination filter this queues every verified gap on the page. Repeat on remaining ready rows. Use Delivery status for pending, failure, unknown and conflict states. Check missing user accounts separately. Recollect after delivery for physical verification.
5. To pause, disable fingerprint dispatch and preserve all ledgers. Rolling back code does not recall queued jobs. Keep dispatch off until reviewing any outstanding fleet decisions.

## Preliminary serial preview

Use Collect with serial preview only on protected transport and outside enrollment periods. The normal Collect button stays strict. The optional button permits a fixed read query on the existing registered serial allowlist. It does not add serials, relax general command controls or enable writes. A verified terminal still uses the verified workflow. On a denied poll the Scan column shows the reason. Do not expand the shared review allowlist merely to resolve a denial, because that setting also controls other operations.

For a serial preview, incoming fingers during capture are staged separately in encrypted file-cache batches with a logical expiry at the end of the 24-hour scan. File cache expiry does not guarantee physical erasure. Keep storage private and purge expired cache files according to site policy. No import from unverified staging. Reported counts are preliminary. Verify by a new authenticated scan before reconciliation. A preview ends after two quiet minutes following acknowledgment or after 15 minutes, whichever comes first. Untagged live enrollments during that window may also be staged, and late packets outside it follow ordinary ingestion. Check enrollment and delivery status afterward. The serial number alone does not establish device identity.
