# Security audit – SMNP Printer

Audit scope: source at PR #2 head before this commit. This is a focused application security review, not a certification or penetration test.

## Transport security – GLPI REST API V1

HTTP and HTTPS are both supported because SMNP Printer is intended to operate in isolated LANs where GLPI may not have Internet access or a publicly trusted certificate.

- **HTTP:** accepted only when the administrator explicitly configures an `http://` endpoint. No TLS is provided; User Token, optional App-Token and Session-Token are transmitted without transport encryption. Use only on a trusted, segmented network. Prefer HTTPS whenever practical.
- **HTTPS:** remains supported with cURL peer verification (`CURLOPT_SSL_VERIFYPEER=true`) and hostname verification (`CURLOPT_SSL_VERIFYHOST=2`). A private CA may be configured through the application's CA-bundle setting. Certificate verification must not be disabled to work around trust errors.
- **Redirects:** remain disabled, preventing authenticated requests from silently following a redirect to a different origin or protocol.
- **URL validation:** continues to reject unsupported schemes, embedded credentials, query strings and fragments. Only HTTP and HTTPS are accepted.
- **Regression coverage:** `tests/glpi-api-modes-test.php` covers HTTP LAN endpoints, HTTPS endpoints, HTTP warning diagnostics and rejection of non-HTTP schemes.

### SEC-01 – Credentials sent over plain HTTP (context-dependent transport risk)
- **Severity:** High when HTTP is used across an untrusted network; accepted deployment risk for a trusted isolated LAN.
- **Impact:** a network observer on the path can capture reusable GLPI tokens because HTTP does not encrypt headers or payloads.
- **Mitigation:** configure HTTPS with a trusted certificate where possible. When HTTP is required for an offline LAN, isolate the application and GLPI on trusted network segments, restrict administrative access and avoid routing this traffic over untrusted networks.

## Confirmed or plausible findings retained for follow-up

These items are recorded as audit findings, not as corrected vulnerabilities. They require separate implementation and regression coverage.

| ID | Severity | Finding | Status / next action |
|---|---|---|---|
| SEC-02 | Medium | Login throttling is stored in the PHP session (`login_attempts`, `login_locked_until`). A new session can obtain a fresh counter. | Open. Implement persistent, time-windowed throttling keyed by normalized account and source address, with bounded retention and no permanent account lockout. |
| SEC-03 | Medium | First-administrator setup is exposed whenever the users table is empty. | Open. Ensure setup is race-safe and restrict initial provisioning (for example, a one-time setup secret or controlled deployment-only provisioning). |
| SEC-04 | Medium | Session cookie Secure detection relies on the direct HTTPS server variables. Reverse-proxy deployments need an explicit trusted-proxy design; forwarded headers must not be trusted from arbitrary clients. | Open. Document supported IIS termination topology and test secure-cookie behavior. Enable HSTS only when HTTPS is guaranteed for the host. |
| SEC-05 | Medium / context-dependent | Administrators can configure a GLPI destination URL; there is no explicit destination allowlist. | Needs threat-model validation. The application legitimately connects to private GLPI servers, so blanket blocking of private IP ranges would break supported deployments. Restrict configuration access and consider an administrator-managed allowlist if deployment topology permits. |
| SEC-06 | Deployment risk | Encryption-key confidentiality depends on NTFS ACLs for `storage/.application-key`; PHP chmod does not enforce Windows ACLs. | Open. Verify the deployed directory is outside the web root and grant Modify only to the dedicated IIS Application Pool identity and authorized administrators. |
| SEC-07 | Low / Medium | GitHub Actions dependencies use mutable action tags. | Open. Pin third-party actions to reviewed full commit SHAs and keep workflow permissions minimal. |

## Existing controls observed during source review

- Passwords are hashed with Argon2id where available.
- CSRF tokens are checked with `hash_equals`.
- Session cookies are HttpOnly and SameSite=Lax; strict session mode and cookie-only sessions are enabled.
- The application emits a restrictive Content-Security-Policy in its front controller.
- GLPI cURL requests verify TLS peer and hostname and do not follow redirects.
- SQLite statements inspected in the login and settings flows use prepared statements.
- The deployment ZIP uses an explicit file allowlist and excludes runtime databases and the encryption key.

## Validation status and limitations

- HTTP/HTTPS URL validation and diagnostic warning regression assertions are added to the PHP test suite.
- This commit does not claim that Semgrep, Gitleaks, Trivy, OWASP ZAP, or a penetration test has been run.
- No live GLPI, IIS, reverse-proxy, or printer environment was available for this source review.
- The open findings above must not be interpreted as resolved. Reassess them after their individual fixes and tests are merged.
