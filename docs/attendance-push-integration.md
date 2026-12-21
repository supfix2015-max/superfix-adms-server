# Attendance PUSH integration status

Offline only. Run `php docker/check-attendance-push.php` with PHP 8.3. The fixture implements no cryptography. No routes, settings, permissions or production responses have changed. An unavailable adapter returns no channel. Do not advertise an encryption version based on the device version alone.

## Request for ZKTeco Middle East

To zk_me@zkteco.com  
Subject — Attendance PUSH server encryption SDK for UA300 and UA300 Pro on Linux

Hello ZKTeco Support,

We operate 18 UA300 and UA300 Pro attendance terminals in the UAE with a custom ADMS server on Linux (Debian 12, PHP 8.3, Docker). The devices report Attendance PUSH 2.4.0 (8 units), 2.4.1 (9 units) and 2.2.14 (1 unit). They connect directly over HTTP and the available cloud settings only expose a server address and proxy options.

Please provide the official server-side Attendance PUSH encryption SDK, Linux integration examples, supported runtimes, licensing terms, and a verified download with checksums. Please confirm the following for these models.

- Which firmware builds support authenticated encrypted attendance, fingerprint uploads, template distribution and remote enrollment? Our oldest build is 7.0.3.106-20170703. Is there a supported firmware update?
- How should we provision per-device trust, authenticate both parties, and prevent replay and downgrade over the direct connection? Is HTTPS with server certificate validation available on these builds?
- Please provide examples for PushProtVer negotiation, /iclock/exchange, session lifetime and cookies, protected GET requests, encrypted command responses, acknowledgments and test vectors without employee data.
- Is a Windows service required or is a Linux server API available?

Thank you.

## Integration checklist

1. Validate the vendor distribution and reproduce its published examples with test identities. Confirm request framing, cookies and ciphertext coverage before binding the interface. A version or public key does not authenticate a device.
2. Bind a session to a provisioned device and opaque session ID. Use vendor-supported session storage, expiry, replay checks and concurrency control across workers. Never serialize native handles or store credentials in logs.
3. Keep the channel off public routes until the adapter enforces peer verification and integrity, including endpoint, serial, request metadata and commands. Channel.handle is a body-level prototype. Adapt it to the exact SDK envelope. Only feed verified payloads to application code. Reserve outbound commands idempotently and record delivery separately after protected acknowledgments.
4. Keep existing authorization checks. Scope enrollment to manually approved requests for the authenticated roster only. Require separate approval for each distribution. Do not fall back to plaintext for protected operations. Verify legacy attendance behavior independently.
5. Check real vendor fixtures offline before any production activation. An endpoint with no supported secure path remains ineligible for protected commands.

References

- https://www.zkteco.com/en/PUSHSDK
- https://www.zkteco.me/public/contact-us
- Attendance PUSH Communication Protocol v4.0, sections 6 and 7 and appendix 6, https://www.scribd.com/document/1070055926/Attendance-PUSH-Communication-Protocol-4-0-20210118
