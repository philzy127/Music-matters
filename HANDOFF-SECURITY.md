# Handoff notes: security hardening batch 1

Read this before merging `Staging` into your fork or deploying.

## Do these on the server (the deploy does NOT delete files)
1. Delete over FTP: `dj-desk/api/reset.php` and `dj-desk/api/emergency-reset.php`. `reset.php` is an unauthenticated page that can wipe the database; the deploy only uploads, it never removes old files.
2. Delete `dj-desk/api/php_errorlog` if present (it contains server paths) and consider clearing `error_log` files elsewhere.

## Before you pull/merge into a working copy that has a real config
`public_html/dj-desk/config.php` is no longer tracked (it is in `.gitignore`; `config.sample.php` is the template). Git may delete or conflict on your local copy when you merge.
- Copy `config.php` somewhere safe first, merge, then copy it back.
- The FTPS deploy already excludes `config.php` and `data/`, so the server copy is unaffected by deploys.
- If you update a server with `git pull`, back up `config.php` first or the site will fall back to setup mode.

## Behaviour changes
- The `emergency_password` / `admin.password` login override in `config.php` is removed. Use the recovery file instead (see `public_html/dj-desk/README.md`: upload `data/recovery.txt` containing the SHA-256 of a passphrase).
- After an admin exists in the database, `setup/save` requires an admin session even if `config.php` is edited or reset. First installs and fresh/empty databases still open setup.
- Failed sign-ins are throttled (8 per email, 30 per IP, per 15 minutes) using a new `login_attempts` table created automatically.
- New passwords use PHP `password_hash`; old PBKDF2 hashes keep working and are upgraded at next sign-in.
- API errors no longer return raw exception text; details go to the PHP error log.
- Demo credentials were removed from the sign-in page (they were display text only). Seed data and the admin Sample Data tools are unchanged.

## Not changed on purpose
- `.github/workflows/deploy-website.yml` is unchanged except one added test line (`php tests/auth-hardening.php`).

## Security hardening batch 2 (pricing validation & XSS pass)
- **Inquiry pricing bounds (`api/index.php`):** client-supplied `amount`, `quote.total`, `quote.package.price`, and `quote.items` (`unitPrice`, `total`, `quantity`) are now validated server-side as finite, non-negative, bounded numbers before storing. `hazeApproval` and `bubblesApproval` are allowlisted to `Pending` / `Approved` / `Declined`. (Admins still review and approve every inquiry before a contract is created.)
- **XSS hardening:**
  - `dj-desk/index.php`: `window.djDeskConfig` is now emitted with `json_encode(..., JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)` instead of `addslashes()`, preventing `</script>` injection.
  - `dj-desk/api/index.php`: contract download HTML escapes `revision`, `status`, and `created_at` with `ENT_QUOTES`, and casts `revision` to `(int)` in the `Content-Disposition` filename.
  - `package-ui.js`, `service-controls.js`, `guided-planner.js`: escaped stored quote/selection fields (`guestCount`, `quantity`, `hazeApproval`, `bubblesApproval`, section headings) and coerced numeric input attributes via `Number(...) || 0`.

## Still open from the audit
Schema/DDL consolidation, `faq-question.php` spam/rate-limit hardening, and duplicate asset cleanup.
