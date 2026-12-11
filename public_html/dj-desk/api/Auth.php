<?php
/**
 * DJ Live Request Desk & Event Manager
 * Authentication, Sessions, and Permissions
 */

require_once __DIR__ . '/Database.php';

class DJ_Auth {

    public static function hash_password(string $password): string {
        // Native bcrypt/argon (whatever PASSWORD_DEFAULT is on this PHP build); salted and tunable.
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verify_password(string $password, string $stored): bool {
        // Legacy format written by earlier builds: "salt:pbkdf2hash". Still verified, then upgraded on login.
        if (strpos($stored, ':') !== false) {
            list($salt, $hash) = explode(':', $stored, 2);
            $computed = hash_pbkdf2('sha256', $password, $salt, 10000, 64);
            return hash_equals($hash, $computed);
        }
        return password_verify($password, $stored);
    }

    private static function is_legacy_hash(string $stored): bool {
        return strpos($stored, ':') !== false;
    }

    /**
     * Failed-login throttle. Host independent (stored in the database, keyed by email and client IP).
     */
    private const LOGIN_WINDOW = 900;      // 15 minutes
    private const LOGIN_MAX_EMAIL = 8;
    private const LOGIN_MAX_IP = 30;

    private static function throttle_keys(string $email): array {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
        return [
            [hash('sha256', 'email|' . $email), self::LOGIN_MAX_EMAIL],
            [hash('sha256', 'ip|' . $ip), self::LOGIN_MAX_IP],
        ];
    }

    private static function throttle_table(): string {
        $table = DJ_Database::get_table_name('login_attempts');
        DJ_Database::pdo()->exec("CREATE TABLE IF NOT EXISTS $table (
            bucket_key VARCHAR(64) NOT NULL PRIMARY KEY,
            window_start BIGINT NOT NULL,
            attempts INT NOT NULL
        )");
        return $table;
    }

    private static function throttle_assert(string $email): void {
        $table = self::throttle_table();
        foreach (self::throttle_keys($email) as [$key, $max]) {
            $row = DJ_Database::get_row("SELECT window_start, attempts FROM $table WHERE bucket_key = ?", [$key]);
            if ($row && (time() - (int)$row['window_start']) < self::LOGIN_WINDOW && (int)$row['attempts'] >= $max) {
                throw new Exception('Too many sign-in attempts. Please wait 15 minutes and try again.', 429);
            }
        }
    }

    private static function throttle_fail(string $email): void {
        $table = self::throttle_table();
        foreach (self::throttle_keys($email) as [$key]) {
            $row = DJ_Database::get_row("SELECT window_start, attempts FROM $table WHERE bucket_key = ?", [$key]);
            if (!$row) {
                DJ_Database::insert($table, ['bucket_key' => $key, 'window_start' => time(), 'attempts' => 1]);
            } elseif ((time() - (int)$row['window_start']) >= self::LOGIN_WINDOW) {
                DJ_Database::update($table, ['window_start' => time(), 'attempts' => 1], ['bucket_key' => $key]);
            } else {
                DJ_Database::update($table, ['attempts' => (int)$row['attempts'] + 1], ['bucket_key' => $key]);
            }
        }
    }

    private static function throttle_clear(string $email): void {
        $table = self::throttle_table();
        // Only the per-email bucket is cleared; the per-IP bucket keeps limiting guessing across many emails.
        DJ_Database::delete($table, ['bucket_key' => self::throttle_keys($email)[0][0]]);
    }

    /**
     * Owner recovery without terminal or host-specific tools: upload data/recovery.txt over FTP/SFTP/file manager
     * containing ONLY the SHA-256 hex digest of a passphrase you choose. Signing in as the admin email with that
     * passphrase works once, within 15 minutes; the file is then deleted (and refused if it cannot be deleted).
     * The file holds a hash, never a password, so it is harmless even if a host serves it over the web.
     */
    private static function consume_recovery(string $password): bool {
        $file = dirname(__DIR__) . '/data/recovery.txt';
        if ($password === '' || !is_file($file)) {
            return false;
        }
        if (time() - (int)@filemtime($file) > 900) {
            @unlink($file);
            return false;
        }
        $stored = strtolower(trim((string)@file_get_contents($file)));
        if (!preg_match('/^[a-f0-9]{64}$/', $stored) || !hash_equals($stored, hash('sha256', $password))) {
            return false;
        }
        if (!@unlink($file)) {
            return false;
        }
        error_log('DJ Desk: admin recovery file used for sign-in.');
        return true;
    }

    public static function get_current_session(): ?array {
        $cookieToken = $_COOKIE['dj_desk_session'] ?? '';
        if (!$cookieToken) {
            $cookieToken = $_SERVER['HTTP_X_DJ_SESSION'] ?? '';
        }
        if (!$cookieToken) {
            return null;
        }

        $sessions_table = DJ_Database::get_table_name('sessions');
        $users_table = DJ_Database::get_table_name('users');
        $tokenHash = hash('sha256', $cookieToken);

        $row = DJ_Database::get_row(
            "SELECT s.*, u.id as user_id, u.email, u.role 
             FROM $sessions_table s 
             JOIN $users_table u ON u.id = s.user_id 
             WHERE s.token = ? AND s.expires > ?",
            [$tokenHash, time() * 1000]
        );

        if (!$row) {
            return null;
        }

        return [
            'user' => [
                'id' => $row['user_id'],
                'email' => $row['email'],
                'role' => $row['role']
            ],
            'csrf' => $row['csrf']
        ];
    }

    public static function login(string $email, string $password): array {
        $users_table = DJ_Database::get_table_name('users');
        $sessions_table = DJ_Database::get_table_name('sessions');

        $email = strtolower(trim($email));
        self::throttle_assert($email);
        $user = DJ_Database::get_row("SELECT * FROM $users_table WHERE email = ?", [$email]);

        $recovered = $user && ($user['role'] ?? '') === 'admin' && self::consume_recovery($password);
        if (!$recovered && (!$user || !self::verify_password($password, (string)$user['password']))) {
            self::throttle_fail($email);
            throw new Exception('Invalid email or password', 401);
        }
        self::throttle_clear($email);
        if (!$recovered && self::is_legacy_hash((string)$user['password'])) {
            DJ_Database::update($users_table, ['password' => self::hash_password($password)], ['id' => $user['id']]);
        }

        $rawToken = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expires = (time() + 604800) * 1000; // 7 days

        DJ_Database::insert($sessions_table, [
            'token' => $tokenHash,
            'user_id' => $user['id'],
            'csrf' => $csrf,
            'expires' => $expires
        ]);

        $cookiePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\') ?: '/';
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443);
        setcookie('dj_desk_session', $rawToken, [
            'expires' => time() + 604800,
            'path' => $cookiePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);

        return [
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'role' => $user['role']
            ],
            'csrf' => $csrf
        ];
    }

    public static function logout(): void {
        $cookieToken = $_COOKIE['dj_desk_session'] ?? ($_SERVER['HTTP_X_DJ_SESSION'] ?? '');
        if ($cookieToken) {
            $sessions_table = DJ_Database::get_table_name('sessions');
            DJ_Database::delete($sessions_table, ['token' => hash('sha256', $cookieToken)]);
        }
        $cookiePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\') ?: '/';
        setcookie('dj_desk_session', '', [
            'expires' => time() - 3600,
            'path' => $cookiePath,
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        unset($_COOKIE['dj_desk_session']);
    }

    public static function revoke_user_sessions(string $userId, bool $keepCurrent = false): void {
        $sessions_table = DJ_Database::get_table_name('sessions');
        if ($keepCurrent) {
            $cookieToken = $_COOKIE['dj_desk_session'] ?? ($_SERVER['HTTP_X_DJ_SESSION'] ?? '');
            if ($cookieToken !== '') {
                DJ_Database::query(
                    "DELETE FROM $sessions_table WHERE user_id = ? AND token <> ?",
                    [$userId, hash('sha256', $cookieToken)]
                );
                return;
            }
        }
        DJ_Database::delete($sessions_table, ['user_id' => $userId]);
    }

    public static function create_invitation(string $eventId, string $email, string $scope = 'planner', string $name = ''): string {
        $inv_table = DJ_Database::get_table_name('invitations');
        $token = bin2hex(random_bytes(32));
        $expires = (time() + 86400) * 1000; // 24 hours

        DJ_Database::insert($inv_table, [
            'token' => $token,
            'event_id' => $eventId,
            'email' => strtolower(trim($email)),
            'expires' => $expires,
            'access_scope' => $scope,
            'contact_name' => $name
        ]);

        return $token;
    }

    public static function accept_invitation(string $token, string $password, string $name = ''): array {
        $inv_table = DJ_Database::get_table_name('invitations');
        $users_table = DJ_Database::get_table_name('users');
        $memberships = DJ_Database::get_table_name('memberships');
        $contract_memberships = DJ_Database::get_table_name('contract_memberships');

        $inv = DJ_Database::get_row(
            "SELECT * FROM $inv_table WHERE token = ? AND expires > ?",
            [$token, time() * 1000]
        );

        if (!$inv) {
            throw new Exception('Invalid or expired invitation token', 400);
        }

        $email = $inv['email'];
        $user = DJ_Database::get_row("SELECT * FROM $users_table WHERE email = ?", [$email]);
        $hashed = self::hash_password($password);

        if (!$user) {
            $userId = DJ_Database::uuid();
            DJ_Database::insert($users_table, [
                'id' => $userId,
                'email' => $email,
                'password' => $hashed,
                'role' => 'client'
            ]);
        } else {
            $userId = $user['id'];
            DJ_Database::update($users_table, ['password' => $hashed], ['id' => $userId]);
            self::revoke_user_sessions($userId, false);
        }

        if ($inv['access_scope'] === 'contract') {
            DJ_Database::replace($contract_memberships, [
                'user_id' => $userId,
                'event_id' => $inv['event_id'],
                'name' => $name ?: $inv['contact_name']
            ]);
        } else {
            DJ_Database::replace($memberships, [
                'user_id' => $userId,
                'event_id' => $inv['event_id']
            ]);
        }

        // Delete invitation
        DJ_Database::delete($inv_table, ['token' => $token]);

        $session = self::login($email, $password);
        $session['eventId'] = $inv['event_id'];
        return $session;
    }

    public static function get_event_members(string $eventId): array {
        $memberships = DJ_Database::get_table_name('memberships');
        $contract_memberships = DJ_Database::get_table_name('contract_memberships');
        $users = DJ_Database::get_table_name('users');

        $members = [];
        $rows = DJ_Database::get_results(
            "SELECT u.email, 'planner' as accessMode FROM $memberships m JOIN $users u ON u.id = m.user_id WHERE m.event_id = ?",
            [$eventId]
        );
        foreach ($rows as $r) {
            $members[] = $r;
        }

        $cRows = DJ_Database::get_results(
            "SELECT u.email, 'contract' as accessMode, cm.name FROM $contract_memberships cm JOIN $users u ON u.id = cm.user_id WHERE cm.event_id = ?",
            [$eventId]
        );
        foreach ($cRows as $r) {
            $members[] = $r;
        }

        return $members;
    }

    public static function revoke_access(string $eventId, string $email): void {
        $users = DJ_Database::get_table_name('users');
        $memberships = DJ_Database::get_table_name('memberships');
        $contract_memberships = DJ_Database::get_table_name('contract_memberships');

        $user = DJ_Database::get_row("SELECT id FROM $users WHERE email = ?", [strtolower(trim($email))]);
        if ($user) {
            DJ_Database::delete($memberships, ['event_id' => $eventId, 'user_id' => $user['id']]);
            DJ_Database::delete($contract_memberships, ['event_id' => $eventId, 'user_id' => $user['id']]);
        }
    }
}
