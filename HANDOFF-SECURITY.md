# Final Security & Hardening Handoff Report (`staging-hardening`)

> ## 🚦 CURRENT STATUS: TESTING PHASE — DO NOT PULL OR MERGE YET
>
> - **The live Staging site already has all of these changes deployed for testing.**
> - **Keep your `Staging` branch intact** until you have walked through the full test checklist below on the live Staging site.
> - **If anything looks off or needs adjustment:** report it back so it can be fixed here first — do **not** pull or merge yet.
> - **Once every item gets a thumbs-up:** *then* pull/sync your fork from this branch and follow Section 1 (server FTP cleanup + `config.php` backup) before publishing to Production.
> - **Workflow going forward:** *You build features → I harden & polish → you test on Staging & publish. Wash, rinse, repeat.*

This report summarizes the security audit, code hardening, stability fixes, UI spacing/alignment polish, and Mix Lounge removal completed on branch `staging-hardening` (branched from `Staging` at `c68f11d`). All core features, user-facing workflows, seed data, and visual intent were preserved.

---

## 1. Mandatory Action Items Before Merging / Going Live

> **Important:** The FTPS deploy workflow (`lftp mirror --reverse`) **only uploads files — it does not delete old files from the server.** You must perform steps 1–2 manually over FTP/SFTP or your hosting file manager.

1. **Delete legacy reset scripts from the live/staging server:**
   - `public_html/dj-desk/api/reset.php` *(critical: unauthenticated web page that can wipe all database tables and reset `config.php`)*
   - `public_html/dj-desk/api/emergency-reset.php`
   - `public_html/dj-desk/api/php_errorlog` *(contains server paths and database name)*
   - Mix Lounge files (removed for copyright/licensing compliance): `public_html/dj-desk/mix-lounge.php`, `public_html/dj-desk/mix-lounge-data.php`, `public_html/dj-desk/mix-lounge.js`, `public_html/dj-desk/mix-lounge.css`, `public_html/mix-lounge-mini.js`, `public_html/mix-lounge-mini.css`, and any `staging-mix-lounge-private/` directory outside `public_html`.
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
| **Missing vertical spacing between stacked form fields/cards** | Added a systemic CSS vertical-rhythm layer in `style.css` (`?v=236`) for `.manual-coverage`, `.addon-approval-card`, stacked `.card`s, and standalone `label`/`input`/`select`/`textarea` elements outside `.grid`. | `dj-desk/style.css`, `dj-desk/index.php`, `dj-desk/index.html` |
| **Jagged DJ Desk sidebar menu alignment** | Wrapped sidebar icons in fixed-width centered `<span class="nav-icon">` elements with flexbox alignment so all menu labels align on the exact same vertical edge. | `dj-desk/app.js`, `dj-desk/style.css`, `dj-desk/index.php`, `dj-desk/index.html` |

---

## 3. Content & Compliance Recommendations (Action Needed Before Production)

### Mix Lounge — Removed
- **Decision:** Removed completely from `staging-hardening` due to copyright/DMCA licensing risk of self-hosting commercial DJ mixes (and deleted all 6 Mix Lounge files, nav links, mini-player script tags, CSP entry, and CSS rules).
- **Future option:** If demo mixes are desired later, host them on **Mixcloud** (which holds DJ-mix licensing deals) and embed the Mixcloud player instead of self-hosting MP3 files.
- **Server cleanup:** Because FTPS deploys do not delete remote files, remove the old Mix Lounge files and any `staging-mix-lounge-private/` folder from the server over FTP (see Section 1).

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

---

## 6. Handoff Test Checklist (Manual Verification & AI Assistant Instructions)

> **Note for any AI assistant (e.g., ChatGPT) reviewing or continuing work on this repo:**
> 1. **We are currently in the TESTING PHASE on the live Staging site.** Instruct the owner to **keep their `Staging` branch intact** until every item below is tested and approved on Staging. Only *after* full approval should they perform a fork pull/sync. If anything fails or needs changes, report it back for fixing first.
> 2. **Walk the owner through every unchecked item below** before pulling the fork or merging to `main` / `Production`.
> 3. **Do not revert the security hardening** in batches 1–3: do not re-add `reset.php`, `emergency-reset.php`, `emergency_password` in `config.php`, or Mix Lounge; do not re-track `config.php` or `php_errorlog` in git; do not remove the `setup/save` admin lock, login throttling, or server-side inquiry pricing bounds.
> 4. **Run the automated checks first** after any further edits: `php -l` on all PHP files plus `php tests/staging-client-booking.php`, `php tests/staging-retainer-checkout.php`, `php tests/staging-kiosk-sign-in.php`, `php tests/auth-hardening.php`, `php tests/request-lifecycle.php`, `php tests/staging-calendar-storage.php <tmp-dir>`, and `node --test tests/request-kiosk.test.mjs`.

### DJ Desk — UI Layout, Login, Auth & Recovery (`public_html/dj-desk/`)
- [ ] **Sidebar menu alignment (`app.js`, `style.css`):** Confirm all DJ Desk sidebar menu labels (`Dashboard`, `Events`, `New booking`, `Date requests`, `Song requests`, `Financial Center`, `Social Media`, `Insurance`, `Settings`) align flush on the exact same vertical line with centered icons.
- [ ] **Vertical form spacing (`style.css`):** Confirm stacked fields, inputs, cards, and **Manual coverage — admin only** (`Custom wedding base price ($)` → `Add ceremony coverage` / cocktail coverage checkboxes) have clean breathing room with no touching borders.
- [ ] **Login page UI (`portal-ui.js`, `style.css`):** Load `/dj-desk/` while signed out. Confirm the *"Explore the local demo"* dropdown and hardcoded demo credentials are gone and layout looks clean.
- [ ] **Existing admin & client sign-in (`Auth.php`):** Sign in with an existing admin account (verifies legacy PBKDF2 password upgrades seamlessly to `password_hash`). Sign out and sign back in to confirm the upgraded hash works.
- [ ] **Login throttling (`Auth.php`):** Enter a wrong password 8 times for a test email and confirm the 9th attempt returns `429`.
- [ ] **Session revocation on password change (`Auth.php`, `api/index.php`):** Sign in as the same admin in two browsers (or normal + incognito), change the password in **Settings** in Browser A, and confirm Browser A stays signed in while Browser B is signed out on its next request.
- [ ] **Invitation acceptance (`Auth.php`):** Accept a client invite and confirm sign-in works cleanly.
- [ ] **Host-independent recovery (`Auth.php` — optional smoke test):** Upload `dj-desk/data/recovery.txt` with the 64-char SHA-256 of a test phrase, sign in as admin with that phrase, and confirm login succeeds and `recovery.txt` is deleted automatically.

### DJ Desk — Setup Wizard & Settings (`dj-desk/index.php`, `api/index.php`)
- [ ] **Desk boot & config (`dj-desk/index.php`):** Open `/dj-desk/` with DevTools Console open; confirm zero JS errors and that `window.djDeskConfig` loads cleanly.
- [ ] **Saving Settings (`api/index.php`):** Save a minor setting in **Settings** and confirm no permission errors (`config.php` written atomically with `0640`).
- [ ] **Setup lock (`api/index.php`):** While signed out, send a `POST` to `/dj-desk/api/setup/save` and confirm it returns `401 Authentication required`.
- [ ] **Sample Data controls:** In **Settings → Sample Data**, verify **Load Sample Events** and **Remove Sample Events** still work (and run **Remove Sample Events** before going live).

### DJ Desk — Inquiry Forms, Package Editor & Contracts (`package-ui.js`, `service-controls.js`, `api/index.php`)
- [ ] **Wedding inquiry (`#inquire`):** Submit a test wedding request with package & add-ons; confirm it appears properly in Admin **Date Requests**.
- [ ] **School dance inquiry:** Submit a test school dance request with add-ons; confirm all `.webp` preview images load with no broken icons.
- [ ] **Private & Corporate inquiry (`service-controls.js`):** Submit a test private party and corporate inquiry; confirm services, DJ hours, and add-on previews render and save cleanly.
- [ ] **Admin Event HQ package editor (`package-ui.js`, `service-controls.js`):** Open Wedding, School Dance, and Private/Corporate events in Event HQ; edit extra speakers/subwoofers, additional charge, manual coverage prices, and venue approval dropdowns (`Pending`/`Approved`/`Declined`); save and reload to verify persistence.
- [ ] **Contract download (`api/index.php`):** Download an issued contract (`contract-v*.html`) and confirm event details, version, status, and terms render cleanly.

### DJ Desk — Client Guided Planner (`guided-planner.js`)
- [ ] **Planner review step:** Open a client planner, enter values across sections, and step to **Review**; confirm section headings and answers display cleanly.

### Public Website Pages
- [ ] **Home page (`/`):** Check layout, desktop preview styling, and navigation (`style.css`, `desktop-preview.css`).
- [ ] **Gig Log (`/gig-log/`):** Confirm gallery grid, thumbnails, and lightbox work (`gig-log.css`, `gig-log.js`).
- [ ] **FAQ page (`/faq/`) & Question form (`faq-question.php`):** Submit a test question and confirm the email arrives with proper `From` and `Reply-To` headers. Submit a second question within 20 seconds (even with a different email) and confirm `429` cooldown triggers.

### Server-Side / FTP Verification (Post-Deploy)
- [ ] `/dj-desk/api/reset.php` returns **404** (deleted over FTP).
- [ ] `/dj-desk/api/emergency-reset.php` returns **404** (deleted over FTP).
- [ ] `/dj-desk/api/php_errorlog` returns **404** (deleted over FTP).
- [ ] `/dj-desk/config.php` cannot be read in a browser (returns 403/blank).
- [ ] **Mix Lounge removed:** `/dj-desk/mix-lounge.php` and `/mix-lounge-mini.js` return **404** on both Staging and Production, and no `Mix Lounge` link appears in the site header or DJ Desk sidebar.
