# Final Security & Hardening Handoff Report (`staging-hardening`)

This report summarizes the security audit, code hardening, stability fixes, and pre-production recommendations completed on branch `staging-hardening` (branched from `Staging` at `c68f11d`). All features, user-facing workflows, seed data, and UI design were preserved.

---

## 1. Mandatory Action Items Before Merging / Going Live

> **Important:** The FTPS deploy workflow (`lftp mirror --reverse`) **only uploads files — it does not delete old files from the server.** You must perform steps 1–2 manually over FTP/SFTP or your hosting file manager.

1. **Delete legacy reset scripts from the live/staging server:**
   - `public_html/dj-desk/api/reset.php` *(critical: unauthenticated web page that can wipe all database tables and reset `config.php`)*
   - `public_html/dj-desk/api/emergency-reset.php`
   - `public_html/dj-desk/api/php_errorlog` *(contains server paths and database name)*
2. **Back up `config.php` before pulling/merging into a working copy:**
   - `public_html/dj-desk/config.php` was removed from git tracking and added to `.gitignore` (`config.sample.php` remains the template).
   - If you merge into a local working copy that holds real credentials, copy `config.php` aside first, merge, then copy it back.
   - The FTPS workflow already excludes `config.php` and `data/`, so automated deploys will not overwrite the server's `config.php`.
3. **Clear sample/demo records before production launch:**
   - Seed data and the admin **Settings → Sample Data** controls were intentionally preserved for Staging testing. Run **Remove Sample Events** in Settings before going live (this also removes seeded client accounts and sessions).
4. **Check git history for previously committed secrets:**
   - `config.php` was tracked in earlier commits (currently empty in recent history). If real DB, Stripe, or Resend credentials were ever committed in an older commit, rotate those keys.

---

## 2. Audit Findings & How They Were Remedied

### Critical Security
| Issue Found | Risk | Remedy Applied | Files Changed |
|---|---|---|---|
| **Unauthenticated web reset tool (`reset.php`)** | Anyone guessing the URL could wipe all events, users, and sessions via `GET ?confirm=yes&wipe=1`. | Deleted `reset.php` and `emergency-reset.php` from the repo (server copies must still be deleted over FTP). | `api/reset.php`, `api/emergency-reset.php` |
| **Setup takeover chain (`setup/save`)** | `setup/save` skipped admin auth whenever `config.php` looked unconfigured. | Locked `setup/save`: if the configured database already contains an admin user, an authenticated admin session is required even if `config.php` is edited or reset. Fresh installs and empty databases remain open. | `dj-desk/api/index.php` |
| **Plaintext `emergency_password` backdoor** | `Auth::login()` checked a plaintext password in `config.php` using `===` and overwrote the admin password hash. | Removed the backdoor. Replaced it with a host-independent, one-time recovery file (`data/recovery.txt` containing only a SHA-256 hash, expiring after 15 minutes, deleted on use). | `dj-desk/api/Auth.php`, `dj-desk/README.md` |
| **No login rate limiting & weak password hashing** | Unlimited brute-force attempts on `auth/login`; PBKDF2 used only 10,000 iterations. | Added DB-backed throttling (8 failures/email, 30/IP per 15 minutes) in `login_attempts`. Switched new hashes to PHP `password_hash(PASSWORD_DEFAULT)` with automatic upgrade of legacy PBKDF2 hashes on sign-in. | `dj-desk/api/Auth.php`, `tests/auth-hardening.php` |
| **Secrets & error logs tracked in git** | `config.php` risked committing live secrets; `api/php_errorlog` leaked server paths and DB name. | Untracked both files and added a root `.gitignore` covering `config.php`, `config-google-calendar.php`, `data/*`, `php_errorlog`, `*.sqlite*`, and `*.log`. | `.gitignore`, `dj-desk/config.php`, `api/php_errorlog` |
| **Demo credentials displayed on public login page** | Public sign-in UI showed `admin@example.com` and demo passwords. | Removed the demo credentials block and its CSS from the UI; moved admin/staging notes into `dj-desk/README.md`. Kept seed data and Sample Data admin tools intact. | `dj-desk/portal-ui.js`, `dj-desk/style.css`, `dj-desk/index.php`, `dj-desk/README.md` |
| **Raw exception text returned to clients** | Unhandled exceptions, login errors, and invitation errors leaked internal PDO/SQL messages. | Global exception handler and auth routes now log full details via `error_log()` and return generic messages to clients. | `dj-desk/api/index.php` |
| **Client-supplied pricing & selection values** | `intake/requests` accepted arbitrary/negative/NaN numbers in `amount`, `quote.total`, `quote.package.price`, and `quote.items`, and arbitrary strings in `hazeApproval` / `bubblesApproval`. | Added server-side validation enforcing finite, non-negative, bounded amounts (`0`–`250000`, quantity `0`–`1000`, rounded to 2 decimals) and allowlisting venue approvals to `Pending`/`Approved`/`Declined`. | `dj-desk/api/index.php` |
| **XSS sinks in PHP & JS** | `dj-desk/index.php` used `addslashes()` inside `<script>`; contract download left `revision`/`status`/`created_at` unescaped; several JS templates interpolated stored quote/selection fields without escaping. | Replaced `djDeskConfig` output with `json_encode(..., JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT)`; escaped contract download metadata and cast `revision` to `(int)`; escaped/coerced stored fields in `package-ui.js`, `service-controls.js`, and `guided-planner.js`. | `dj-desk/index.php`, `dj-desk/api/index.php`, `dj-desk/package-ui.js`, `dj-desk/service-controls.js`, `dj-desk/guided-planner.js` |
| **Sessions survived password changes** | Updating an admin password or accepting an invite left older sessions active. | Added `DJ_Auth::revoke_user_sessions()` and called it on password changes and invite acceptance (keeping the current tab signed in when an admin changes their own password). | `dj-desk/api/Auth.php`, `dj-desk/api/index.php` |

### Logic, Stability & Cleanup
| Issue Found | Remedy Applied | Files Changed |
|---|---|---|
| **Broken fallback `mail()` headers in `faq-question.php`** | `implode("\r\n", $headers)` dropped associative keys (`From`, `Reply-To`, `Content-Type`). Fixed header formatting, added `X-Content-Type-Options: nosniff`, and added a 20s per-IP throttle alongside the 60s per-sender throttle. | `public_html/faq-question.php` |
| **World-writable non-atomic `config.php` writes** | Changed `chmod` from `0666` to `0640` and updated `save_config_file()` to write to a temp file and atomically `rename()`. | `dj-desk/api/index.php` |
| **Unvalidated DB table prefix** | Added `/^[a-zA-Z0-9_]{0,32}$/` validation in `DJ_Database::init()`. | `dj-desk/api/Database.php` |
| **~30 MB of unused duplicate assets** | Removed 16 unreferenced `.png` previews in `dj-desk/` (UI uses `.webp`) and 4 unreferenced hashed CSS/JS files. | `dj-desk/*.png`, 4 hashed CSS/JS files |

---

## 3. Content & Compliance Recommendations (Action Needed Before Production)

### Mix Lounge (`public_html/dj-desk/mix-lounge.php` & `public_html/mix-lounge-mini.js`)
- **Current behavior:** Right now Mix Lounge is gated to `HTTP_HOST === 'staging.music-matters.me'` (so it returns `404` on production). However, once an admin checks *"Enable public listening on Staging"*, the audio stream (`?action=audio`), player, cover, and tracklist are **publicly accessible without a login**, and `mix-lounge-mini.js` mounts a public player on the main site.
- **Copyright / DMCA risk:** Self-hosting MP3 mixes containing commercial copyrighted songs on a business website is generally **not legal without direct master-recording and publishing licenses** — even if it is free, even if it is placed behind a private client login (prospective clients are still the public under US copyright law, and promotional demos for a paid DJ business are commercial use), and even with timecoded artist credits. Allowing listeners to jump to specific timecodes makes it an interactive/on-demand stream, which is excluded from statutory webcasting licenses. The most immediate operational risk is a **DMCA takedown notice causing the web host to suspend the entire site/account**.
- **Recommended content change:**
  1. **Best option:** Host mixes on **Mixcloud** (which holds DJ-mix licensing deals and handles royalty reporting from tracklists) and embed the Mixcloud player inside the Mix Lounge UI instead of self-hosting MP3s.
  2. **Alternative:** Only upload 100% original productions or explicitly cleared/royalty-free audio to self-hosted Mix Lounge.
  3. **Until decided:** Keep public listening disabled on Staging and do not remove the `staging.music-matters.me` host gate.

### Intentionally Left Unchanged
- **`.github/workflows/deploy-website.yml`:** Left intact for the upstream maintainer's FTPS deployment setup (only added `php tests/auth-hardening.php` to the Staging test step). Note that Staging FTPS currently sets `ssl:check-hostname false` for the provider's Staging certificate alias; production keeps full hostname verification on.
- **Non-blocking future refactors:** Consolidating lazy `CREATE TABLE IF NOT EXISTS` statements into a single schema/migration file and splitting `api/index.php` (~3,000 lines) into smaller route modules can be done later without blocking production launch.

---

## 4. Admin Recovery Reference (No Terminal / Host-Independent)

If the admin password is ever lost (since `emergency_password` and `emergency-reset.php` were removed):
1. Pick a long passphrase and generate its 64-character lowercase SHA-256 hex digest locally.
2. Upload a file named `public_html/dj-desk/data/recovery.txt` containing **only** that digest.
3. Within 15 minutes, sign in at DJ Desk with the admin email and the passphrase itself. The file is deleted automatically on use (if deletion fails, sign-in is refused).
4. Immediately set a new password in **Settings**.

---

## 5. Verification Performed
- `php -l` passed on every PHP file in `public_html/` and `tests/`.
- `node --check` passed on all modified JS files.
- All 7 test suites passed:
  - `tests/staging-client-booking.php`
  - `tests/staging-retainer-checkout.php`
  - `tests/staging-kiosk-sign-in.php`
  - `tests/staging-calendar-storage.php`
  - `tests/request-lifecycle.php`
  - `tests/auth-hardening.php` *(new — verifies throttling, PBKDF2 → `password_hash` upgrade, and one-time recovery)*
  - `tests/request-kiosk.test.mjs`
