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

## Security & stability batch 3
- **`faq-question.php`:** fixed fallback `mail()` header formatting (previously `implode` dropped `From:` / `Reply-To:` / `Content-Type:` header names), added `X-Content-Type-Options: nosniff`, and added a secondary per-IP cooldown so rotating email addresses cannot bypass rate limiting.
- **Session revocation on password change (`Auth.php`, `api/index.php`):** changing an admin password or accepting an invitation now revokes other active sessions for that user.
- **Database prefix & atomic config writes (`Database.php`, `api/index.php`):** validated `db.prefix` against `/^[a-zA-Z0-9_]{0,32}$/` and made `save_config_file()` write atomically via temp file + `rename()`.
- **Dead asset cleanup:** removed 16 unreferenced `.png` previews in `public_html/dj-desk/` and 4 unreferenced hashed CSS/JS files (~30 MB). All UI views use the `.webp` previews and current unhashed files.

## Remaining optional refactoring (non-blocking)
- Consolidating lazy `CREATE TABLE IF NOT EXISTS` statements into a single schema file, and splitting `api/index.php` into smaller route files if future feature work warrants it.
