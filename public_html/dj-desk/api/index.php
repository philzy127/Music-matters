<?php
/**
 * DJ Live Request Desk & Event Manager
 * REST API Front Controller & Router (Standalone PHP)
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
// Never reuse an authenticated JSON response after a session changes.
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');

// Global exception handler ensuring all errors produce valid JSON
set_exception_handler(function (\Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    error_log('DJ Desk unhandled exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    echo json_encode(['error' => 'Something went wrong on the server. Please try again.']);
    exit;
});

// Fatal error handler
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => 'Fatal Error: ' . $err['message'] . ' in ' . basename($err['file']) . ':' . $err['line']]);
    }
});

// Load configurations and classes
$configFile = dirname(__DIR__) . '/config.php';
clearstatcache(true, $configFile);
if (function_exists('opcache_invalidate') && file_exists($configFile)) {
    @opcache_invalidate($configFile, true);
}
$config = file_exists($configFile) ? require $configFile : [];

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/RequestLifecycle.php';
require_once __DIR__ . '/RequestKiosk.php';
require_once __DIR__ . '/QRCode.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/GoogleCalendar.php';

// Initialize transactional email service
$mailConfig = $config['email'] ?? [];
$mailConfig['admin_email'] = $config['admin']['email'] ?? 'djgourmet@me.com';
$mailConfig['staging_test_inbox'] = $config['admin']['email'] ?? '';
$mailConfig['from_name'] = $mailConfig['from_name'] ?? ($config['brand']['name'] ?? 'DJ Jesse B');
DJ_Mailer::init($mailConfig);

// Check for explicit reset flag (e.g. 'reset' => true or 'configured' => false)
$isResetRequested = !empty($config['reset']) || !empty($config['reset_desk']) || (isset($config['configured']) && $config['configured'] === false);

// Try initializing DB if configured and reset not requested
$dbConnected = false;
$dbError = '';
if (!$isResetRequested && !empty($config['configured'])) {
    try {
        DJ_Database::init($config);
        $dbConnected = true;
    } catch (\Throwable $e) {
        $dbError = $e->getMessage();
    }
}


function save_config_file(array $cfg): array {
    $configFile = dirname(__DIR__) . '/config.php';
    $dir = dirname($configFile);
    if (file_exists($configFile) && !is_writable($configFile)) {
        @chmod($configFile, 0640);
    }
    if (!is_writable($dir) && !is_writable($configFile)) {
        return ['ok' => false, 'error' => "Cannot write to config.php. Please check write permissions on folder: $dir"];
    }
    $export = "<?php\n/**\n * DJ Live Request Desk & Event Manager - Active Configuration\n */\n\nreturn " . var_export($cfg, true) . ";\n";
    $tmpFile = is_writable($dir) ? @tempnam($dir, '.config-') : false;
    if ($tmpFile !== false && @file_put_contents($tmpFile, $export, LOCK_EX) !== false) {
        @chmod($tmpFile, 0640);
        if (!@rename($tmpFile, $configFile)) {
            @unlink($tmpFile);
            $bytes = @file_put_contents($configFile, $export, LOCK_EX);
            if ($bytes === false) {
                $lastErr = error_get_last();
                return ['ok' => false, 'error' => "Failed to write config.php: " . ($lastErr['message'] ?? 'Permission denied')];
            }
            @chmod($configFile, 0640);
        }
    } else {
        if ($tmpFile !== false) @unlink($tmpFile);
        $bytes = @file_put_contents($configFile, $export, LOCK_EX);
        if ($bytes === false) {
            $lastErr = error_get_last();
            return ['ok' => false, 'error' => "Failed to write config.php: " . ($lastErr['message'] ?? 'Permission denied')];
        }
        @chmod($configFile, 0640);
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($configFile, true);
    }
    clearstatcache(true, $configFile);
    return ['ok' => true];
}

function json_response($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function json_error(string $msg, int $code = 400, ?string $field = null): void {
    http_response_code($code);
    $res = ['error' => $msg];
    if ($field !== null) {
        $res['field'] = $field;
    }
    echo json_encode($res);
    exit;
}

// Check database connection before executing database routes
function require_db(): void {
    global $dbConnected, $dbError;
    if (!$dbConnected) {
        json_error("Database connection failed. Please check config.php: $dbError", 503);
    }
}

// Auth helpers
function current_session(): ?array {
    return DJ_Auth::get_current_session();
}

function require_auth(): array {
    $session = current_session();
    if (!$session) {
        json_error('Authentication required', 401);
    }
    return $session;
}

function require_admin(): array {
    $session = require_auth();
    if (($session['user']['role'] ?? '') !== 'admin') {
        json_error('Admin permission required', 403);
    }
    return $session;
}

require_once __DIR__ . '/ClientBooking.php';

// Method & Route parsing
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Support rewrite, PATH_INFO, and ?route=
$path = '';
if (!empty($_GET['route'])) {
    $path = trim($_GET['route'], '/');
} elseif (!empty($_SERVER['PATH_INFO'])) {
    $path = trim($_SERVER['PATH_INFO'], '/');
} else {
    $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if ($scriptDir !== '' && strpos($uri, $scriptDir) === 0) {
        $path = substr($uri, strlen($scriptDir));
    } else {
        $path = $uri;
    }
    $path = preg_replace('#^/index\.php#', '', $path);
    $path = trim($path, '/');
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];

// Global host & protocol helper for URLs
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (($_SERVER['SERVER_PORT'] ?? '') == 443)) ? 'https://' : 'http://';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$appRoot = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\');
$baseUrl = $protocol . $host . ($appRoot ? $appRoot : '');

DJ_GoogleCalendar::route($path, $method, $input);
require_once __DIR__ . '/RetainerCheckout.php';
DJ_RetainerCheckout::route($path, $method, $config);

// Private Social Media drafts, stored in the Desk database and never auto-published.
if (strpos($path, 'admin/social-posts') === 0) {
    require_db();
    require_admin();
    $posts = DJ_Database::get_table_name('social_posts');
    DJ_Database::pdo()->exec("CREATE TABLE IF NOT EXISTS $posts (
        id varchar(64) NOT NULL PRIMARY KEY,
        platform varchar(16) NOT NULL,
        planned_date date NOT NULL,
        title varchar(120) NOT NULL,
        caption text NULL,
        media text NULL,
        is_published integer NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL
    )");
    if ($path === 'admin/social-posts' && $method === 'GET') {
        json_response(DJ_Database::get_results("SELECT * FROM $posts ORDER BY planned_date ASC, created_at DESC"));
    }
    if ($path === 'admin/social-posts' && $method === 'POST') {
        $platform = (string)($input['platform'] ?? '');
        $plannedDate = (string)($input['planned_date'] ?? '');
        $title = trim((string)($input['title'] ?? ''));
        $validDate = static function($value) { $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value); return $d && $d->format('Y-m-d') === $value; };
        if (!in_array($platform, ['Facebook','TikTok','Both'], true)) json_error('Choose a valid platform', 400, 'platform');
        if (!$validDate($plannedDate)) json_error('Choose a valid planned date', 400, 'planned_date');
        if ($title === '' || mb_strlen($title) > 120) json_error('Enter a post idea (120 characters maximum)', 400, 'title');
        $id = DJ_Database::uuid();
        $now = DJ_Database::now();
        DJ_Database::insert($posts, [
            'id'=>$id, 'platform'=>$platform, 'planned_date'=>$plannedDate, 'title'=>$title,
            'caption'=>substr(trim((string)($input['caption'] ?? '')),0,10000),
            'media'=>substr(trim((string)($input['media'] ?? '')),0,2000),
            'is_published'=>0, 'created_at'=>$now, 'updated_at'=>$now
        ]);
        json_response(['id'=>$id, 'ok'=>true], 201);
    }
    if (preg_match('#^admin/social-posts/([a-f0-9-]+)$#', $path, $postMatch)) {
        $existing = DJ_Database::get_row("SELECT id FROM $posts WHERE id = ?", [$postMatch[1]]);
        if (!$existing) json_error('Post idea not found', 404);
        if ($method === 'PUT') {
            if (!array_key_exists('is_published', $input)) json_error('Post status is required');
            $published = filter_var($input['is_published'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($published === null) json_error('Invalid post status');
            DJ_Database::update($posts, ['is_published'=>$published ? 1 : 0, 'updated_at'=>DJ_Database::now()], ['id'=>$postMatch[1]]);
            json_response(['ok'=>true]);
        }
        if ($method === 'DELETE') {
            DJ_Database::delete($posts, ['id'=>$postMatch[1]]);
            json_response(['ok'=>true]);
        }
    }
    json_error('Unsupported social post request', 405);
}

// Private business ledger; created lazily so existing installations migrate safely.
if (strpos($path, 'admin/finance') === 0) {
    require_db();
    require_admin();
    $ledger = DJ_Database::get_table_name('finance_items');
    DJ_Database::pdo()->exec("CREATE TABLE IF NOT EXISTS $ledger (
        id varchar(64) NOT NULL PRIMARY KEY,
        kind varchar(16) NOT NULL,
        title varchar(255) NOT NULL,
        amount decimal(12,2) NOT NULL DEFAULT 0,
        category varchar(100) NOT NULL DEFAULT '',
        item_date date NOT NULL,
        frequency varchar(16) NOT NULL DEFAULT 'once',
        end_date date NULL,
        status varchar(32) NOT NULL DEFAULT '',
        notes text NULL,
        created_at datetime NOT NULL
    )");
    if ($path === 'admin/finance' && $method === 'GET') {
        json_response(DJ_Database::get_results("SELECT * FROM $ledger ORDER BY item_date DESC, created_at DESC"));
    }
    $editingFinance = preg_match('#^admin/finance/([a-f0-9-]+)$#', $path, $financeMatch) && $method === 'PUT';
    if (($path === 'admin/finance' && $method === 'POST') || $editingFinance) {
        if ($editingFinance && !DJ_Database::get_row("SELECT id FROM $ledger WHERE id = ?", [$financeMatch[1]])) json_error('Entry not found', 404);
        $kind = (string)($input['kind'] ?? '');
        $frequency = (string)($input['frequency'] ?? 'once');
        $title = trim((string)($input['title'] ?? ''));
        $amount = $input['amount'] ?? null;
        $dateValue = (string)($input['item_date'] ?? '');
        $endDate = (string)($input['end_date'] ?? '');
        if (!in_array($kind, ['income','expense','wish'], true) || !in_array($frequency, ['once','monthly','yearly'], true)) json_error('Invalid entry type or frequency');
        if ($kind !== 'expense') $frequency = 'once';
        if ($title === '' || mb_strlen($title) > 255) json_error('Enter a description (255 characters maximum)', 400, 'title');
        if (!is_numeric($amount) || !is_finite((float)$amount) || (float)$amount < 0 || (float)$amount > 99999999) json_error('Enter a valid positive amount', 400, 'amount');
        $validDate = static function($value) { $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value); return $d && $d->format('Y-m-d') === $value; };
        if (!$validDate($dateValue) || ($endDate !== '' && (!$validDate($endDate) || $endDate < $dateValue))) json_error('Enter a valid date range', 400, 'item_date');
        $status = (string)($input['status'] ?? '');
        if ($kind === 'wish' && !in_array($status, ['Considering','Saving','Ready to buy','Purchased'], true)) json_error('Invalid wish-list status');
        $data = ['kind'=>$kind,'title'=>$title,'amount'=>round((float)$amount,2),'category'=>substr(trim((string)($input['category'] ?? '')),0,100),'item_date'=>$dateValue,'frequency'=>$frequency,'end_date'=>$endDate ?: null,'status'=>$kind === 'wish' ? $status : '', 'notes'=>substr(trim((string)($input['notes'] ?? '')),0,2000)];
        if ($editingFinance) {
            DJ_Database::update($ledger, $data, ['id'=>$financeMatch[1]]);
            json_response(['id'=>$financeMatch[1], 'ok'=>true]);
        }
        $id = DJ_Database::uuid();
        DJ_Database::insert($ledger, ['id'=>$id] + $data + ['created_at'=>DJ_Database::now()]);
        json_response(['id'=>$id], 201);
    }
    if (preg_match('#^admin/finance/([a-f0-9-]+)$#', $path, $financeMatch) && $method === 'DELETE') {
        DJ_Database::delete($ledger, ['id'=>$financeMatch[1]]);
        json_response(['ok'=>true]);
    }
    json_error('Unsupported finance request', 405);
}

// -------------------------------------------------------------
// 1. SETUP & CONFIGURATION ROUTES
// -------------------------------------------------------------

if ($path === 'setup/status' && $method === 'GET') {
    $availableDrivers = PDO::getAvailableDrivers();

    $hasAdminUser = false;
    if ($dbConnected) {
        try {
            $users_table = DJ_Database::get_table_name('users');
            $hasAdminUser = ((int)DJ_Database::get_var("SELECT COUNT(*) FROM $users_table WHERE role = 'admin'") > 0);
        } catch (\Throwable $e) {
            $hasAdminUser = false;
        }
    }

    $configured = !$isResetRequested && !empty($config['configured']) && $dbConnected && $hasAdminUser;
    $configFile = dirname(__DIR__) . '/config.php';
    $writable = is_writable($configFile) || (!file_exists($configFile) && is_writable(dirname($configFile)));
    $db = $config['db'] ?? [
        'driver'  => in_array('mysql', $availableDrivers) ? 'mysql' : 'sqlite',
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => '',
        'user'    => '',
        'pass'    => '',
        'prefix'  => 'dj_'
    ];
    $safeDb = $db;
    unset($safeDb['pass']);
    $safeDb['hasPassword'] = !empty($db['pass']);

    json_response([
        'configured'       => $configured,
        'dbConnected'      => $dbConnected,
        'dbError'          => $dbError,
        'availableDrivers' => $availableDrivers,
        'db'               => $safeDb,
        'brand'            => $config['brand'] ?? [
            'name'             => 'DJ Jesse B',
            'tip_link'         => '',
            'standard_deposit' => 250,
            'deposit_percent'  => 20,
            'deposit_mode'     => 'higher',
            'deposit_policy'   => 'A non-refundable retainer reserves your event date once the agreement is signed and payment is verified. It is non-refundable, used for date reservation and administrative purposes, and credited toward your event total.'
        ],
        'admin'            => [
            'email' => $config['admin']['email'] ?? 'admin@example.com'
        ],
        'writable'         => $writable
    ]);
}

if ($path === 'setup/test-db' && $method === 'POST') {
    $dbData = $input['db'] ?? [];
    if (empty($dbData['pass']) && !empty($config['db']['pass']) && ($dbData['user'] ?? '') === ($config['db']['user'] ?? '')) {
        $dbData['pass'] = $config['db']['pass'];
    }
    $res = DJ_Database::test_connection($dbData);
    json_response($res);
}

if ($path === 'setup/save' && $method === 'POST') {
    try {
        $hasAdminUser = false;
        if ($dbConnected) {
            try {
                $users_table = DJ_Database::get_table_name('users');
                $hasAdminUser = ((int)DJ_Database::get_var("SELECT COUNT(*) FROM $users_table WHERE role = 'admin'") > 0);
            } catch (\Throwable $e) {
                $hasAdminUser = false;
            }
        }
        $isConfigured = !$isResetRequested && !empty($config['configured']) && $dbConnected && $hasAdminUser;
        // Installer lock: if the saved database already holds an admin account, never allow anonymous setup,
        // even when config.php was edited back to "unconfigured".
        $adminAlreadyExists = $hasAdminUser;
        if (!$adminAlreadyExists && !empty($config['db']['name'])) {
            try {
                DJ_Database::init($config);
                $users_table = DJ_Database::get_table_name('users');
                $adminAlreadyExists = ((int)DJ_Database::get_var("SELECT COUNT(*) FROM $users_table WHERE role = 'admin'") > 0);
            } catch (\Throwable $e) {
                $adminAlreadyExists = false;
            }
        }
        if ($isConfigured || $adminAlreadyExists) {
            require_admin();
        }

        $db = $input['db'] ?? [];
        if (empty($db['driver'])) {
            $db['driver'] = 'mysql';
        }
        if (empty($db['pass']) && !empty($config['db']['pass'])) {
            $db['pass'] = $config['db']['pass'];
        }
        $test = DJ_Database::test_connection($db);
        if (!$test['ok']) {
            json_error($test['error'] ?? 'Database connection test failed');
        }

        $workingHost = $test['workingHost'] ?? ($db['host'] ?? 'localhost');

        $adminEmail = strtolower(trim($input['admin']['email'] ?? ($config['admin']['email'] ?? 'admin@example.com')));
        $adminPassword = trim($input['admin']['password'] ?? '');
        if (!$isConfigured && empty($adminPassword)) {
            json_error('Admin password is required during initial setup');
        }

        $brand = [
            'name'             => trim($input['brand']['name'] ?? ($config['brand']['name'] ?? 'DJ Jesse B')),
            'tip_link'         => trim($input['brand']['tip_link'] ?? ($config['brand']['tip_link'] ?? '')),
            'standard_deposit' => (float)($input['brand']['standard_deposit'] ?? ($config['brand']['standard_deposit'] ?? 250)),
            'deposit_percent'  => (float)($input['brand']['deposit_percent'] ?? ($config['brand']['deposit_percent'] ?? 20)),
            'deposit_mode'     => $input['brand']['deposit_mode'] ?? ($config['brand']['deposit_mode'] ?? 'higher'),
            'deposit_policy'   => $input['brand']['deposit_policy'] ?? ($config['brand']['deposit_policy'] ?? 'A non-refundable retainer reserves your event date once the agreement is signed and payment is verified. It is non-refundable, used for date reservation and administrative purposes, and credited toward your event total.')
        ];

        $security = $config['security'] ?? [
            'rate_limit_seconds' => 15,
            'max_requests_hour'  => 30,
            'session_lifetime'   => 604800
        ];

        $stripe = $input['stripe'] ?? ($config['stripe'] ?? [
            'enabled'         => false,
            'mode'            => 'test',
            'publishable_key' => '',
            'secret_key'      => '',
            'webhook_secret'  => ''
        ]);

        $newConfig = [
            'configured' => true,
            'db' => [
                'driver'   => $db['driver'],
                'host'     => $workingHost,
                'port'     => (int)($db['port'] ?? 3306),
                'name'     => $db['name'] ?? '',
                'user'     => $db['user'] ?? '',
                'pass'     => $db['pass'] ?? '',
                'charset'  => $db['charset'] ?? 'utf8mb4',
                'prefix'   => $db['prefix'] ?? 'dj_'
            ],
            'admin' => [
                'email' => $adminEmail
            ],
            'brand' => $brand,
            'security' => $security,
            'stripe' => $stripe
        ];

        $saveRes = save_config_file($newConfig);
        if (!$saveRes['ok']) {
            json_error($saveRes['error'], 500);
        }

        // Initialize database with new configuration
        DJ_Database::reset();
        DJ_Database::init($newConfig);
        DJ_Database::create_tables();

        // Create or update admin user
        $users_table = DJ_Database::get_table_name('users');
        $existingAdmin = DJ_Database::get_row("SELECT * FROM $users_table WHERE email = ? OR role = 'admin' LIMIT 1", [$adminEmail]);
        if (!empty($adminPassword)) {
            $hashedPassword = DJ_Auth::hash_password($adminPassword);
            if ($existingAdmin) {
                DJ_Database::update($users_table, [
                    'email'    => $adminEmail,
                    'password' => $hashedPassword,
                    'role'     => 'admin'
                ], ['id' => $existingAdmin['id']]);
            } else {
                DJ_Database::insert($users_table, [
                    'id'       => DJ_Database::uuid(),
                    'email'    => $adminEmail,
                    'password' => $hashedPassword,
                    'role'     => 'admin'
                ]);
            }
        } elseif ($existingAdmin && $adminEmail !== $existingAdmin['email']) {
            DJ_Database::update($users_table, ['email' => $adminEmail], ['id' => $existingAdmin['id']]);
        }

        // Seed demo data only if requested and initial installation (never wipe an already configured desk)
        if (!empty($input['seed_demo']) && !$isConfigured) {
            DJ_Database::seed_initial_data(false);
        }

        // Auto-login
        $session = null;
        if (!empty($adminPassword)) {
            try {
                $session = DJ_Auth::login($adminEmail, $adminPassword);
            } catch (\Throwable $e) {}
        }
        if (!$session) {
            $session = DJ_Auth::get_current_session();
        }

        json_response([
            'ok'      => true,
            'message' => 'Configuration saved successfully.',
            'session' => $session
        ]);
    } catch (\Throwable $e) {
        json_error('Setup failed: ' . $e->getMessage(), 500);
    }
}

if ($path === 'admin/settings' && $method === 'GET') {
    require_db();
    $session = require_admin();
    $safeDb = $config['db'] ?? [];
    unset($safeDb['pass']);
    $safeDb['hasPassword'] = !empty($config['db']['pass']);

    $users_table = DJ_Database::get_table_name('users');
    $adminUsers = DJ_Database::get_results("SELECT id, email, role FROM $users_table WHERE role = 'admin' ORDER BY email ASC");

    json_response([
        'db'               => $safeDb,
        'availableDrivers' => PDO::getAvailableDrivers(),
        'admin'            => ['email' => $session['user']['email'] ?? ($config['admin']['email'] ?? 'admin@example.com')],
        'adminUsers'       => $adminUsers,
        'currentAdminId'   => $session['user']['id'] ?? '',
        'brand'            => $config['brand'] ?? [],
        'security'         => $config['security'] ?? [],
        'stripe'           => [
            'enabled'            => !empty($config['stripe']['enabled']),
            'mode'               => $config['stripe']['mode'] ?? 'test',
            'publishable_key'    => $config['stripe']['publishable_key'] ?? '',
            'has_secret_key'     => !empty($config['stripe']['secret_key']),
            'has_webhook_secret' => !empty($config['stripe']['webhook_secret'])
        ],
        'email'            => [
            'enabled'            => !empty($config['email']['enabled']),
            'provider'           => $config['email']['provider'] ?? 'resend',
            'has_api_key'        => !empty($config['email']['api_key']),
            'api_key'            => !empty($config['email']['api_key']) ? (substr($config['email']['api_key'], 0, min(7, strlen($config['email']['api_key']))) . '••••••••') : '',
            'from_name'          => $config['email']['from_name'] ?? ($config['brand']['name'] ?? 'DJ Jesse B'),
            'from_email'         => $config['email']['from_email'] ?? 'onboarding@resend.dev',
            'reply_to'           => $config['email']['reply_to'] ?? ($config['admin']['email'] ?? 'djgourmet@me.com'),
            'admin_copy'         => !empty($config['email']['admin_copy'])
        ]
    ]);
}

if ($path === 'admin/settings' && $method === 'PUT') {
    require_db();
    $session = require_admin();

    $newConfig = $config;
    if (isset($input['brand'])) {
        $newConfig['brand'] = array_merge($newConfig['brand'] ?? [], [
            'name'             => trim($input['brand']['name'] ?? ''),
            'tip_link'         => trim($input['brand']['tip_link'] ?? ''),
            'standard_deposit' => (float)($input['brand']['standard_deposit'] ?? 250),
            'deposit_percent'  => (float)($input['brand']['deposit_percent'] ?? 20),
            'deposit_mode'     => $input['brand']['deposit_mode'] ?? 'higher',
            'deposit_policy'   => $input['brand']['deposit_policy'] ?? ''
        ]);
    }
    if (isset($input['security'])) {
        $newConfig['security'] = array_merge($newConfig['security'] ?? [], [
            'rate_limit_seconds' => (int)($input['security']['rate_limit_seconds'] ?? 15),
            'max_requests_hour'  => (int)($input['security']['max_requests_hour'] ?? 30),
            'session_lifetime'   => (int)($input['security']['session_lifetime'] ?? 604800)
        ]);
    }
    if (isset($input['stripe'])) {
        $existingStripe = $newConfig['stripe'] ?? [];
        $newStripe = [
            'enabled'         => !empty($input['stripe']['enabled']),
            'mode'            => ($input['stripe']['mode'] ?? '') === 'live' ? 'live' : 'test',
            'publishable_key' => trim($input['stripe']['publishable_key'] ?? ''),
            'secret_key'      => !empty($input['stripe']['secret_key']) ? trim($input['stripe']['secret_key']) : ($existingStripe['secret_key'] ?? ''),
            'webhook_secret'  => !empty($input['stripe']['webhook_secret']) ? trim($input['stripe']['webhook_secret']) : ($existingStripe['webhook_secret'] ?? '')
        ];
        $newConfig['stripe'] = $newStripe;
    }
    if (isset($input['email'])) {
        $existingEmail = $newConfig['email'] ?? [];
        $rawKey = trim((string)($input['email']['api_key'] ?? ''));
        $apiKey = ($rawKey === '' || strpos($rawKey, '••••') !== false)
            ? ($existingEmail['api_key'] ?? '')
            : $rawKey;

        $newConfig['email'] = [
            'enabled'    => !empty($input['email']['enabled']),
            'provider'   => 'resend',
            'api_key'    => $apiKey,
            'from_name'  => trim((string)($input['email']['from_name'] ?? ($newConfig['brand']['name'] ?? 'DJ Jesse B'))),
            'from_email' => trim((string)($input['email']['from_email'] ?? 'onboarding@resend.dev')),
            'reply_to'   => trim((string)($input['email']['reply_to'] ?? ($newConfig['admin']['email'] ?? 'djgourmet@me.com'))),
            'admin_copy' => !empty($input['email']['admin_copy'])
        ];

        // Re-initialize mailer in active request
        $activeMailCfg = $newConfig['email'];
        $activeMailCfg['admin_email'] = $newConfig['admin']['email'] ?? 'djgourmet@me.com';
        DJ_Mailer::init($activeMailCfg);
    }
    if (!empty($input['admin']['email'])) {
        $newEmail = strtolower(trim($input['admin']['email']));
        $users_table = DJ_Database::get_table_name('users');
        $adminId = $session['user']['id'];
        $existing = DJ_Database::get_row("SELECT id FROM $users_table WHERE email = ? AND id != ?", [$newEmail, $adminId]);
        if ($existing) {
            json_error('Another user already exists with that email address.', 409, 'admin_email');
        }
        DJ_Database::update($users_table, ['email' => $newEmail], ['id' => $adminId]);
        if (($config['admin']['email'] ?? '') === $session['user']['email']) {
            $newConfig['admin']['email'] = $newEmail;
        }
    }
    if (!empty($input['admin']['password'])) {
        $users_table = DJ_Database::get_table_name('users');
        $adminId = $session['user']['id'];
        $hashed = DJ_Auth::hash_password($input['admin']['password']);
        DJ_Database::update($users_table, ['password' => $hashed], ['id' => $adminId]);
        DJ_Auth::revoke_user_sessions($adminId, true);
    }

    $saveRes = save_config_file($newConfig);
    if (!$saveRes['ok']) {
        json_error($saveRes['error'] ?? 'Unable to save settings to config.php', 500);
    }

    json_response(['ok' => true, 'message' => 'Settings saved successfully.']);
}

if ($path === 'admin/email/compose' && $method === 'POST') {
    require_db();
    $session = require_admin();
    if (empty($session['csrf']) || !hash_equals($session['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_error('Session validation failed. Refresh and try again.', 403);
    }
    $to = $input['to'] ?? null;
    $subject = $input['subject'] ?? null;
    $body = $input['body'] ?? null;
    $requestId = $input['requestId'] ?? null;
    if (($input['sendConfirmed'] ?? false) !== true) {
        json_error('Confirm sending before this email can be delivered.', 409);
    }
    if (!is_string($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        json_error('Enter a valid recipient address.', 422);
    }
    if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 1200 || preg_match('/[\r\n]/', $subject)
        || !is_string($body) || trim($body) === '' || strlen($body) > 32000
        || !is_string($requestId) || !preg_match('/\A[a-f0-9-]{36}\z/', $requestId)) {
        json_error('Enter a single-line subject and a message within the length limits.', 422);
    }

    $attachments = [];
    if (isset($input['attachment'])) {
        $file = $input['attachment'];
        $filename = $file['filename'] ?? null;
        $content = $file['content'] ?? null;
        if (!is_string($filename) || !preg_match('/\A[^\/\\\\\x00-\x1f]{1,150}\.pdf\z/i', $filename)
            || !is_string($content) || strlen($content) > 2796204) {
            json_error('Choose a PDF under 2 MB.', 422);
        }
        $decoded = base64_decode($content, true);
        if ($decoded === false || strlen($decoded) > 2097152 || substr($decoded, 0, 5) !== '%PDF-') {
            json_error('Choose a valid PDF under 2 MB.', 422);
        }
        $attachments[] = ['filename' => $filename, 'content' => base64_encode($decoded)];
    }

    $result = DJ_Mailer::sendDeskDraft($to, $subject, $body, $requestId, $attachments);
    if (empty($result['ok'])) {
        $code = (int)($result['httpCode'] ?? 0);
        if ($code) json_error('Resend did not confirm the send (HTTP ' . $code . '). Check Desk Settings or retry the same draft.', 502);
        if (strpos($result['error'], 'Network error') === 0) {
            json_error('Resend did not confirm the send. Retry the same draft before sending manually.', 502);
        }
        json_error($result['error'], 503);
    }
    json_response(['ok' => true, 'message' => 'Resend accepted the email.']);
}

if ($path === 'admin/email/test' && $method === 'POST') {
    require_db();
    $session = require_admin();

    $targetEmail = trim((string)($input['email'] ?? ($session['user']['email'] ?? '')));
    if (empty($targetEmail) || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
        json_error('Please specify a valid destination email address for the test.', 400);
    }

    // Support testing unsaved API key directly from form
    $rawKey = trim((string)($input['api_key'] ?? ''));
    if (!empty($rawKey) && strpos($rawKey, '••••') === false) {
        $tempEmailCfg = $config['email'] ?? [];
        $tempEmailCfg['api_key'] = $rawKey;
        if (!empty($input['from_name'])) $tempEmailCfg['from_name'] = trim((string)$input['from_name']);
        if (!empty($input['from_email'])) $tempEmailCfg['from_email'] = trim((string)$input['from_email']);
        if (!empty($input['reply_to'])) $tempEmailCfg['reply_to'] = trim((string)$input['reply_to']);
        $tempEmailCfg['enabled'] = true;
        DJ_Mailer::init(array_merge($tempEmailCfg, ['admin_email' => $session['user']['email'] ?? '']));
    }

    $res = DJ_Mailer::testConnection($targetEmail);
    if (!$res['ok']) {
        json_error($res['error'] ?? 'Email delivery test failed.', 400);
    }

    json_response([
        'ok'      => true,
        'message' => "Test email successfully sent to {$targetEmail} via Resend!",
        'id'      => $res['id'] ?? null
    ]);
}


if ($path === 'admin/users' && $method === 'GET') {
    require_db();
    $session = require_admin();
    $users_table = DJ_Database::get_table_name('users');
    $adminUsers = DJ_Database::get_results("SELECT id, email, role FROM $users_table WHERE role = 'admin' ORDER BY email ASC");
    json_response([
        'users'         => $adminUsers,
        'currentUserId' => $session['user']['id'] ?? ''
    ]);
}

if ($path === 'admin/users' && $method === 'POST') {
    require_db();
    require_admin();
    $users_table = DJ_Database::get_table_name('users');
    $email = strtolower(trim($input['email'] ?? ''));
    $password = trim($input['password'] ?? '');

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('A valid email address is required.', 400, 'email');
    }
    if (strlen($password) < 8) {
        json_error('Password must be at least 8 characters long.', 400, 'password');
    }

    $existing = DJ_Database::get_row("SELECT id FROM $users_table WHERE email = ?", [$email]);
    if ($existing) {
        json_error('A user with this email address already exists.', 409, 'email');
    }

    $id = DJ_Database::uuid();
    $hashed = DJ_Auth::hash_password($password);
    DJ_Database::insert($users_table, [
        'id'       => $id,
        'email'    => $email,
        'password' => $hashed,
        'role'     => 'admin'
    ]);

    json_response([
        'ok'      => true,
        'message' => "Administrator account for $email created successfully.",
        'user'    => [
            'id'    => $id,
            'email' => $email,
            'role'  => 'admin'
        ]
    ]);
}

if (preg_match('#^admin/users/([a-f0-9-]+)/reset-password$#', $path, $m) && $method === 'POST') {
    require_db();
    $session = require_admin();
    $targetId = $m[1];

    // Must only be triggered by ANOTHER admin
    if ($targetId === $session['user']['id']) {
        json_error('Password reset for this account must be triggered by another administrator. To change your own password, use the Change Your Password form.', 403);
    }

    $users_table = DJ_Database::get_table_name('users');
    $target = DJ_Database::get_row("SELECT * FROM $users_table WHERE id = ? AND role = 'admin'", [$targetId]);
    if (!$target) {
        json_error('Administrator user not found.', 404);
    }

    $newPassword = trim($input['password'] ?? '');
    if (empty($newPassword)) {
        // Automatically generate a secure 12-character temporary password
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%&*';
        $newPassword = '';
        $max = strlen($chars) - 1;
        for ($i = 0; $i < 12; $i++) {
            $newPassword .= $chars[random_int(0, $max)];
        }
    } elseif (strlen($newPassword) < 8) {
        json_error('Temporary password must be at least 8 characters long.', 400, 'password');
    }

    $hashed = DJ_Auth::hash_password($newPassword);
    DJ_Database::update($users_table, ['password' => $hashed], ['id' => $targetId]);

    // Sign the target user out of all active sessions
    $sessions_table = DJ_Database::get_table_name('sessions');
    DJ_Database::delete($sessions_table, ['user_id' => $targetId]);

    // Dispatch email notification to the administrator if mailer is active
    $emailSent = false;
    if (DJ_Mailer::isConfigured()) {
        $mailRes = DJ_Mailer::sendAdminPasswordReset($target['email'], $newPassword);
        $emailSent = !empty($mailRes['ok']);
    }

    json_response([
        'ok'                => true,
        'message'           => "Password successfully reset for {$target['email']}." . ($emailSent ? " Notification emailed to {$target['email']}." : ""),
        'email'             => $target['email'],
        'temporaryPassword' => $newPassword,
        'emailSent'         => $emailSent
    ]);
}


if (preg_match('#^admin/users/([a-f0-9-]+)$#', $path, $m)) {
    require_db();
    $session = require_admin();
    $targetId = $m[1];
    $users_table = DJ_Database::get_table_name('users');
    $target = DJ_Database::get_row("SELECT * FROM $users_table WHERE id = ? AND role = 'admin'", [$targetId]);
    if (!$target) {
        json_error('Administrator user not found.', 404);
    }

    if ($method === 'PUT') {
        $updates = [];
        $email = isset($input['email']) ? strtolower(trim($input['email'])) : null;
        $password = isset($input['password']) ? trim($input['password']) : null;

        if ($email !== null && $email !== $target['email']) {
            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                json_error('A valid email address is required.', 400, 'email');
            }
            $existing = DJ_Database::get_row("SELECT id FROM $users_table WHERE email = ? AND id != ?", [$email, $targetId]);
            if ($existing) {
                json_error('Another user with this email address already exists.', 409, 'email');
            }
            $updates['email'] = $email;
        }

        if ($password !== null && $password !== '') {
            if (strlen($password) < 8) {
                json_error('Password must be at least 8 characters long.', 400, 'password');
            }
            $updates['password'] = DJ_Auth::hash_password($password);
        }

        if (!empty($updates)) {
            DJ_Database::update($users_table, $updates, ['id' => $targetId]);
            if (isset($updates['password'])) {
                DJ_Auth::revoke_user_sessions($targetId, $targetId === ($session['user']['id'] ?? ''));
            }
            if (isset($updates['email']) && ($config['admin']['email'] ?? '') === $target['email']) {
                $config['admin']['email'] = $updates['email'];
                save_config_file($config);
            }
        }

        json_response([
            'ok'      => true,
            'message' => 'Administrator account updated successfully.',
            'user'    => [
                'id'    => $targetId,
                'email' => $updates['email'] ?? $target['email'],
                'role'  => 'admin'
            ]
        ]);
    }

    if ($method === 'DELETE') {
        if ($targetId === $session['user']['id']) {
            json_error('You cannot delete your own administrator account while logged in.', 400);
        }

        $totalAdmins = (int)DJ_Database::get_var("SELECT COUNT(*) FROM $users_table WHERE role = 'admin'");
        if ($totalAdmins <= 1) {
            json_error('Cannot delete the only remaining administrator account.', 400);
        }

        // Delete user sessions
        $sessions_table = DJ_Database::get_table_name('sessions');
        DJ_Database::delete($sessions_table, ['user_id' => $targetId]);

        // Delete user
        DJ_Database::delete($users_table, ['id' => $targetId]);

        // Update default email in config if needed
        if (($config['admin']['email'] ?? '') === $target['email']) {
            $anotherAdmin = DJ_Database::get_row("SELECT email FROM $users_table WHERE role = 'admin' LIMIT 1");
            if ($anotherAdmin) {
                $config['admin']['email'] = $anotherAdmin['email'];
                save_config_file($config);
            }
        }

        json_response([
            'ok'      => true,
            'message' => 'Administrator account removed successfully.'
        ]);
    }
}

// -------------------------------------------------------------
// 2. PUBLIC & AUTH ROUTES
// -------------------------------------------------------------

if ($path === 'options' && $method === 'GET') {
    $brand = $config['brand'] ?? [];
    json_response([
        'status' => ['Inquiry', 'Tentative', 'Confirmed', 'Completed', 'Canceled', 'Archived'],
        'type' => ['Wedding', 'School dance', 'Private party', 'Corporate', 'Other'],
        'plannerStatus' => ['Not started', 'In progress', 'Submitted for review', 'Ready'],
        'musicStatus' => ['Not started', 'In progress', 'Ready'],
        'contractStatus' => ['Not sent', 'Sent', 'Signed'],
        'standardDeposit' => (float)($brand['standard_deposit'] ?? 250),
        'depositPercent' => (float)($brand['deposit_percent'] ?? 20),
        'depositMode' => $brand['deposit_mode'] ?? 'higher',
        'depositPolicy' => $brand['deposit_policy'] ?? 'A non-refundable retainer reserves your event date once the agreement is signed and payment is verified. It is non-refundable, used for date reservation and administrative purposes, and credited toward your event total.'
    ]);
}

if ($path === 'auth/me' && $method === 'GET') {
    if (!$dbConnected) {
        json_response([
            'user' => null,
            'configured' => !empty($config['configured']),
            'dbConnected' => false,
            'dbError' => $dbError
        ]);
    }
    $session = current_session();
    json_response($session ? [
        'user' => ['email' => $session['user']['email'], 'role' => $session['user']['role']],
        'csrf' => $session['csrf'],
        'configured' => true,
        'dbConnected' => true
    ] : [
        'user' => null,
        'configured' => true,
        'dbConnected' => true
    ]);
}

if ($path === 'auth/login' && $method === 'POST') {
    require_db();
    if (DJ_RequestKiosk::credential($_COOKIE[DJ_RequestKiosk::COOKIE] ?? '')) {
        DJ_RequestKiosk::install();
        if (DJ_RequestKiosk::blocksSignIn()) json_error('End the request kiosk before signing in on this device.', 403);
    }
    $email = $input['email'] ?? '';
    $password = $input['password'] ?? '';
    try {
        $res = DJ_Auth::login($email, $password);
        json_response($res);
    } catch (\Throwable $e) {
        $code = (int)$e->getCode();
        if ($code === 401 || $code === 429) {
            json_error($e->getMessage(), $code);
        }
        error_log('DJ Desk login error: ' . $e->getMessage());
        json_error('Unable to sign in right now. Please try again.', 500);
    }
}

if ($path === 'auth/logout' && $method === 'POST') {
    require_db();
    DJ_Auth::logout();
    json_response(['ok' => true]);
}

if ($path === 'auth/accept' && $method === 'POST') {
    require_db();
    $token = $input['token'] ?? '';
    $password = $input['password'] ?? '';
    $name = $input['name'] ?? '';
    try {
        $res = DJ_Auth::accept_invitation($token, $password, $name);
        json_response($res);
    } catch (\Throwable $e) {
        $code = (int)$e->getCode();
        if (in_array($code, [400, 401, 429], true)) {
            json_error($e->getMessage(), $code);
        }
        error_log('DJ Desk invitation error: ' . $e->getMessage());
        json_error('Unable to accept this invitation right now. Please try again.', 500);
    }
}

// -------------------------------------------------------------
// 2. EVENTS CRUD
// -------------------------------------------------------------

if ($path === 'events' && $method === 'GET') {
    require_db();
    require_auth();
    json_response(DJ_Database::get_all_events());
}

if ($path === 'events' && $method === 'POST') {
    require_db();
    require_admin();
    $saved = DJ_Database::save_event($input);
    if (isset($saved['error'])) {
        json_error($saved['error'], $saved['code'] ?? 400);
    }
    $saved['_calendarSync'] = DJ_GoogleCalendar::onEventSaved($saved);
    json_response($saved, 201);
}

if (preg_match('#^events/([a-f0-9-]+)$#', $path, $m)) {
    require_db();
    $id = $m[1];
    if ($method === 'GET') {
        require_auth();
        $event = DJ_Database::get_event($id);
        if (!$event) json_error('Event not found', 404);
        json_response($event);
    } elseif ($method === 'PUT') {
        require_admin();
        $saved = DJ_RequestLifecycle::saveBooking($input, $id);
        if (isset($saved['error'])) {
            json_error($saved['error'], $saved['code'] ?? 400);
        }
        $saved['_calendarSync'] = DJ_GoogleCalendar::onEventSaved($saved);
        json_response($saved);
    }
}

if ($path === 'portal/events' && $method === 'GET') {
    require_db();
    $session = require_auth();
    $userId = $session['user']['id'];
    $role = $session['user']['role'];
    if ($role === 'admin') {
        json_response(DJ_Database::get_all_events());
    } else {
        $memberships = DJ_Database::get_table_name('memberships');
        $contract_memberships = DJ_Database::get_table_name('contract_memberships');
        $events = DJ_Database::get_table_name('events');
        $clients = DJ_Database::get_table_name('clients');
        $email = $session['user']['email'];

        $eIds = DJ_Database::get_col(
            "SELECT event_id FROM $memberships WHERE user_id = ?
             UNION
             SELECT event_id FROM $contract_memberships WHERE user_id = ?
             UNION
             SELECT e.id FROM $events e JOIN $clients c ON c.id = e.client_id WHERE c.email = ?",
            [$userId, $userId, $email]
        );
        $results = [];
        foreach ($eIds as $eid) {
            $ev = DJ_Database::get_event($eid);
            if ($ev) {
                $ev['accessMode'] = DJ_ClientBooking::access($session['user'], $ev);
                $ev['bookingStep'] = DJ_ClientBooking::step($ev, $ev['accessMode']);
                $results[] = $ev;
            }
        }
        usort($results, fn($a, $b) => strcmp($a['date'] ?? '', $b['date'] ?? ''));
        json_response($results);
    }
}

if ($method === 'POST' && preg_match('#^portal/events/([a-f0-9-]+)/message$#', $path, $m)) {
    require_db();
    $session = require_auth();
    if (($session['user']['role'] ?? '') !== 'client') {
        json_error('This messaging option is for client accounts.', 403);
    }
    if (empty($session['csrf']) || !hash_equals($session['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_error('Session validation failed. Refresh and try again.', 403);
    }

    $event = DJ_Database::get_event($m[1]);
    if (!$event) json_error('Event not found', 404);
    if (!DJ_ClientBooking::access($session['user'], $event)) {
        json_error('You do not have access to this event portal.', 403);
    }

    $body = $input['message'] ?? null;
    if (!is_string($body) || trim($body) === '' || mb_strlen(trim($body), 'UTF-8') > 4000) {
        json_error('Enter a message up to 4,000 characters.', 422, 'message');
    }
    $senderEmail = trim((string)($session['user']['email'] ?? ''));
    if (!filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
        json_error('Your account email is unavailable. Contact Jesse for help.', 422);
    }

    $recipient = trim((string)($config['email']['reply_to'] ?? ''));
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $recipient = trim((string)($config['admin']['email'] ?? ''));
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        json_error('Client messaging is not configured yet. Contact Jesse for help.', 503);
    }

    $sent = DJ_Mailer::sendPortalMessage(
        $recipient,
        $senderEmail,
        (string)($event['name'] ?? 'Event'),
        (string)($event['date'] ?? ''),
        trim($body)
    );
    if (empty($sent['ok'])) {
        error_log('Client portal message delivery failed for event ' . $m[1] . ': ' . (string)($sent['error'] ?? 'unknown delivery error'));
        json_error('Your message could not be sent right now. Please try again later.', 502);
    }
    json_response(['ok' => true]);
}

// -------------------------------------------------------------
// 3. EVENT PLANNING & ACCESS
// -------------------------------------------------------------

if (preg_match('#^(admin|portal)/events/([a-f0-9-]+)/plan$#', $path, $m)) {
    require_db();
    $session = $m[1] === 'admin' ? require_admin() : require_auth();
    $id = $m[2];
    $event = DJ_Database::get_event($id);
    if (!$event) json_error('Event not found', 404);

    if ($session['user']['role'] !== 'admin') {
        $access = DJ_ClientBooking::access($session['user'], $event);
        if ($access !== 'planner') json_error('Planner access required', 403);
        $step = DJ_ClientBooking::step($event, $access);
        if ($step['stage'] !== 'planning') {
            json_error('The planner opens after your contract is signed and your retainer is confirmed.', 403);
        }
    }

    $plans_table = DJ_Database::get_table_name('portal_plans');

    if ($method === 'GET') {
        $row = DJ_Database::get_row("SELECT * FROM $plans_table WHERE event_id = ?", [$id]);
        $plan = $row ? json_decode($row['body'], true) : [
            'answers' => (object)[],
            'mustPlay' => '',
            'doNotPlay' => '',
            'playlist' => '',
            'timeline' => [],
            'submitted' => false,
            'version' => 0
        ];
        $plan['version'] = $row ? (int)$row['version'] : 0;

        // Fetch music requests for event
        ensure_music_options();
        $reqs_table = DJ_Database::get_table_name('music_requests');
        $blocks_table = DJ_Database::get_table_name('music_request_blocks');
        $reqRows = DJ_Database::get_results(
            "SELECT r.*, 
                    (SELECT COUNT(*) FROM " . DJ_Database::get_table_name('music_request_votes') . " v WHERE v.request_id = r.id) AS votes,
                EXISTS(SELECT 1 FROM $blocks_table b WHERE b.event_id = r.event_id AND b.device_hash = r.device_hash AND b.blocked = 1) as requesterBlocked
             FROM $reqs_table r 
             WHERE r.event_id = ? 
             ORDER BY 
                CASE r.status WHEN 'Approved' THEN 0 WHEN 'Pending' THEN 1 WHEN 'Played' THEN 2 ELSE 3 END,
                r.created_at ASC",
            [$id]
        );
        $musicRequests = [];
        foreach ($reqRows as $r) {
            $musicRequests[] = [
                'id' => $r['id'],
                'eventId' => $r['event_id'],
                'title' => $r['title'],
                'artist' => $r['artist'],
                'status' => $r['status'],
                'version' => (int)$r['version'],
                'createdAt' => $r['created_at'],
                'updatedAt' => $r['updated_at'],
                'requesterBlocked' => !empty($r['requesterBlocked']),
            'votes' => (int)$r['votes']
            ];
        }

        $printPackage = [];
        if ($m[1] === 'admin' && ($_GET['view'] ?? '') === 'playbook') {
            $settingsTable = DJ_Database::get_table_name('music_request_settings');
            $token = DJ_Database::get_var("SELECT token FROM $settingsTable WHERE event_id = ?", [$id]);
            $qrImage = $token ? 'data:image/svg+xml;base64,' . base64_encode(dj_request_qr($baseUrl, $token)) : null;
            $schoolInvoice = null;
            if (($event['type'] ?? '') === 'School dance') {
                require_once __DIR__ . '/SchoolInvoices.php';
                [$invoiceTable] = dj_school_invoice_tables();
                $schoolInvoice = dj_school_current_invoice($invoiceTable, $id);
            }
            $printPackage = ['printPackage' => ['schoolInvoice' => $schoolInvoice, 'requestQr' => $qrImage]];
        }

        json_response([
            'event' => $event,
            'fields' => [
                'contacts' => 'Day-of contacts',
                'announcements' => 'Announcements',
                'logistics' => 'Venue logistics'
            ],
            'plan' => $plan,
            'musicRequests' => $musicRequests
        ] + $printPackage);
    } elseif ($method === 'PUT') {
        $row = DJ_Database::get_row("SELECT * FROM $plans_table WHERE event_id = ?", [$id]);
        $oldVersion = $row ? (int)$row['version'] : 0;
        if (isset($input['version']) && (int)$input['version'] !== $oldVersion) {
            json_error('This planner changed. Reload before saving.', 409);
        }

        $weddingValues = $input['wedding']['values'] ?? [];
        $hasWeddingMonogram = is_array($weddingValues) && array_key_exists('monogram', $weddingValues);
        $monograms = array_intersect_key($input, ['monogram' => true]);
        if ($hasWeddingMonogram) $monograms[] = $weddingValues['monogram'];
        foreach ($monograms as $monogram) {
            if ($monogram !== '') {
                if (!is_string($monogram) || strlen($monogram) > 2796230
                    || !preg_match('#^data:(image/(?:png|jpeg));base64,#D', $monogram, $format)) {
                    json_error('Choose a PNG or JPG monogram up to 2 MB.', 422);
                }
                $image = base64_decode(substr($monogram, strlen($format[0])), true);
                $info = $image === false ? false : @getimagesizefromstring($image);
                if ($info === false || strlen($image) > 2097152 || $info['mime'] !== $format[1]
                    || $info[0] > 4096 || $info[1] > 4096) {
                    json_error('Choose a valid PNG or JPG monogram up to 2 MB and 4096 pixels per side.', 422);
                }
            }
        }

        if ($row) {
            $previous = json_decode($row['body'], true);
            if (is_array($input['wedding']['values'] ?? null) && is_array($previous['wedding']['values'] ?? null)) {
                $input['wedding']['values'] += $previous['wedding']['values'];
            }
            if (!$hasWeddingMonogram && !array_key_exists('monogram', $input)) {
                $monogram = $previous['monogram'] ?? $previous['wedding']['values']['monogram'] ?? null;
                if ($monogram !== null) $input['monogram'] = $monogram;
            }
        }

        $input['savedAt'] = DJ_Database::now();
        $newVersion = $oldVersion + 1;

        if ($row) {
            DJ_Database::update($plans_table, [
                'body' => json_encode($input),
                'version' => $newVersion
            ], ['event_id' => $id]);
        } else {
            DJ_Database::insert($plans_table, [
                'event_id' => $id,
                'body' => json_encode($input),
                'version' => $newVersion
            ]);
        }

        json_response([
            'event' => DJ_Database::get_event($id),
            'plan' => array_merge($input, ['version' => $newVersion])
        ]);
    }
}

if (preg_match('#^admin/events/([a-f0-9-]+)/access$#', $path, $m)) {
    require_db();
    require_admin();
    $id = $m[1];
    if ($method === 'GET') {
        json_response(['members' => DJ_Auth::get_event_members($id)]);
    } elseif ($method === 'POST') {
        $email = strtolower(trim((string)($input['email'] ?? '')));
        if (!$email) json_error('Valid email required', 400);
        $scope = ($input['scope'] ?? '') === 'contract' ? 'contract' : 'planner';
        $name = trim((string)($input['name'] ?? ''));
        $token = DJ_Auth::create_invitation($id, $email, $scope, $name);

        $emailSent = false;
        if (DJ_Mailer::isConfigured()) {
            $event = DJ_Database::get_event($id);
            $evName = $event['name'] ?? 'Your Upcoming Event';
            $evDate = !empty($event['date']) ? date('F j, Y', strtotime($event['date'])) : 'TBD';
            $clientDisplayName = $name ?: ($event['client']['name'] ?? 'Valued Client');
            $mailRes = DJ_Mailer::sendClientInvitation($email, $clientDisplayName, $evName, $evDate, $token, $scope);
            $emailSent = !empty($mailRes['ok']);
        }

        json_response([
            'token'     => $token,
            'message'   => $emailSent ? 'Invitation created and emailed to client via Resend!' : 'Invitation valid for 24 hours.',
            'emailSent' => $emailSent
        ]);
    } elseif ($method === 'DELETE') {
        $email = strtolower(trim((string)($input['email'] ?? '')));
        DJ_Auth::revoke_access($id, $email);
        json_response(['ok' => true]);
    }
}

// Paper contract evidence is admin-only and stored in the database.
require_once __DIR__ . '/PaperContracts.php';
dj_paper_contract_route($path, $method, $input);

// Manual event payment records for non-school bookings.
require_once __DIR__ . '/EventPayments.php';
dj_event_payment_route($path,$method,$input);

// School business-office invoices and check payment lifecycle.
require_once __DIR__ . '/SchoolInvoices.php';
dj_school_portal_invoice_route($path, $method, $input);
dj_school_invoice_route($path,$method,$input);

// -------------------------------------------------------------
// 4. CONTRACTS & SIGNATURES
// -------------------------------------------------------------

if (preg_match('#^(admin|portal)/events/([a-f0-9-]+)/contracts$#', $path, $m)) {
    require_db();
    $id = $m[2];
    $contracts_table = DJ_Database::get_table_name('contracts');
    $signatures_table = DJ_Database::get_table_name('signatures');

    $acceptance = 'I agree to the terms of this contract and intend to sign it electronically.';
    $disclosure = 'Electronic signing is provided for your convenience. You may download a copy before and after signing.';

    if ($method === 'GET') {
        $session = $m[1] === 'admin' ? require_admin() : require_auth();
        $event = DJ_Database::get_event($id);
        if (!$event) json_error('Event not found', 404);
        if (!DJ_ClientBooking::access($session['user'], $event)) json_error('Contract access required', 403);
        $rows = DJ_Database::get_results(
            "SELECT * FROM $contracts_table WHERE event_id = ? ORDER BY revision DESC",
            [$id]
        );
        $records = [];
        foreach ($rows as $c) {
            $sig = DJ_Database::get_row("SELECT body FROM $signatures_table WHERE contract_id = ?", [$c['id']]);
            $records[] = [
                'id' => $c['id'],
                'revision' => (int)$c['revision'],
                'status' => $c['status'],
                'createdAt' => $c['created_at'],
                'hash' => $c['hash'],
                'snapshot' => json_decode($c['snapshot'], true),
                'signature' => $sig ? json_decode($sig['body'], true) : null
            ];
        }

        // Include contacts list for admin issue selector
        $event = DJ_Database::get_event($id);
        $contacts = [];
        if ($event && !empty($event['client']['email'])) {
            $contacts[] = ['name' => $event['client']['name'], 'email' => $event['client']['email']];
        }
        foreach (DJ_Auth::get_event_members($id) as $mem) {
            if ($mem['email'] !== ($event['client']['email'] ?? '')) {
                $contacts[] = ['name' => $mem['name'] ?? $mem['email'], 'email' => $mem['email']];
            }
        }

        json_response([
            'contracts' => $records,
            'canSign' => DJ_ClientBooking::canSign($session['user'], $records[0] ?? null),
            'acceptance' => $acceptance,
            'disclosure' => $disclosure,
            'contacts' => $contacts,
            'primaryEmail' => $event['client']['email'] ?? ''
        ]);
    } elseif ($method === 'POST') {
        require_admin();
        $event = DJ_Database::get_event($id);
        if (!$event) json_error('Event not found', 404);

        $terms = trim((string)($input['terms'] ?? ''));
        $signerEmail = strtolower(trim((string)($input['email'] ?? ($event['client']['email'] ?? ''))));
        $signerName = trim((string)($input['signerName'] ?? ($event['client']['name'] ?? '')));
        if (!filter_var($signerEmail, FILTER_VALIDATE_EMAIL)) json_error('Choose a signer with a valid email address.', 422);
        $deliveryMethod = (string)($input['deliveryMethod'] ?? 'electronic');
        if (!in_array($deliveryMethod, ['electronic','paper'], true)) json_error('Choose an available signing method.', 422);

        $lastRev = DJ_Database::get_var("SELECT MAX(revision) FROM $contracts_table WHERE event_id = ?", [$id]);
        $newRev = (int)$lastRev + 1;

        $snapshot = [
            'signerName' => $signerName,
            'signerEmail' => $signerEmail,
            'deliveryMethod' => $deliveryMethod,
            'event' => [
                'name' => $event['name'],
                'type' => $event['type'],
                'date' => $event['date'],
                'venue' => $event['venue'],
                'package' => $event['package'] ?? '',
                'startTime' => $event['startTime'] ?? '',
                'endTime' => $event['endTime'] ?? ''
            ],
            'financials' => [
                'amount' => $event['amount'],
                'subtotal' => $event['subtotal'] ?? $event['amount'],
                'discount' => $event['discount'] ?? 0,
                'depositRequired' => $event['depositRequired'] ?? 250,
                'depositDue' => $event['depositDue'] ?? '',
                'balanceDue' => $event['balanceDue'] ?? '',
                'paymentTerm' => 'retainer',
                'depositPolicy' => $event['depositPolicy'] ?? ($config['brand']['deposit_policy'] ?? '')
            ],
            'weddingPackage' => $event['weddingPackage'] ?? null,
            'schoolPackage' => $event['schoolPackage'] ?? null,
            'privatePackage' => $event['privatePackage'] ?? null,
            'terms' => $terms,
            'acceptance' => $acceptance,
            'disclosure' => $disclosure
        ];

        $school = ($event['type'] ?? '') === 'School dance';
        $users = DJ_Database::get_table_name('users');
        $schoolSigner = $school && $deliveryMethod === 'electronic'
            ? DJ_Database::get_row("SELECT id,role FROM $users WHERE email = ?", [$signerEmail])
            : null;
        if ($schoolSigner && $schoolSigner['role'] !== 'client') json_error('That email belongs to an administrator account and cannot be used as a client signer. Use "Add another signer" below with a non-admin email address.', 422);

        $content = json_encode($snapshot);
        $contractId = DJ_Database::uuid();
        $contractHash = hash('sha256', $content);

        // Mark previous as Superseded
        DJ_Database::update($contracts_table, ['status' => 'Superseded'], ['event_id' => $id, 'status' => 'Issued']);

        DJ_Database::insert($contracts_table, [
            'id' => $contractId,
            'event_id' => $id,
            'revision' => $newRev,
            'snapshot' => $content,
            'hash' => $contractHash,
            'recipient_id' => $event['client']['id'],
            'status' => 'Issued',
            'created_at' => DJ_Database::now()
        ]);

        $deliveries = [];
        $emailSent = false;
        if ($deliveryMethod === 'electronic') {
            $scope = $school ? 'planner' : 'contract';
            $portalBase = DJ_Mailer::portalBase();
            $token = '';
            if ($schoolSigner) {
                DJ_Database::replace(DJ_Database::get_table_name('memberships'), ['user_id' => $schoolSigner['id'], 'event_id' => $id]);
            } else {
                $token = DJ_Auth::create_invitation($id, $signerEmail, $scope, $signerName);
            }
            $portalUrl = $portalBase . ($token ? '#invite/' . rawurlencode($token) : '#portal/' . rawurlencode($id));
            $deliveries[] = [
                'email' => $signerEmail,
                'name' => $signerName,
                'token' => $token,
                'url' => $portalUrl,
                'signer' => true,
                'scope' => ($school || $signerEmail === strtolower($event['client']['email'])) ? 'both' : 'contract'
            ];
            if (empty($input['reviewEmail']) && DJ_Mailer::isConfigured()) {
                $evDate = !empty($event['date']) ? date('F j, Y', strtotime($event['date'])) : 'TBD';
                $mailRes = DJ_Mailer::sendClientInvitation(
                    $signerEmail, $signerName ?: 'Valued Client', $event['name'] ?? 'Your Upcoming Event',
                    $evDate, $token, $school ? 'school' : 'contract', $portalUrl
                );
                $emailSent = !empty($mailRes['ok']);
            }
        }

        json_response([
            'id'         => $contractId,
            'revision'   => $newRev,
            'status'     => 'Issued',
            'deliveries' => $deliveries,
            'emailSent'  => $emailSent
        ]);
    }
}

if ($method === 'POST' && preg_match('#^portal/events/([a-f0-9-]+)/contracts/([a-f0-9-]+)/sign$#', $path, $m)) {
    require_db();
    $session = require_auth();
    if (empty($session['csrf']) || !hash_equals($session['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_error('Session validation failed. Refresh and try again.', 403);
    }
    $id = $m[1];
    $event = DJ_Database::get_event($id);
    if (!$event) json_error('Event not found', 404);
    if (!DJ_ClientBooking::access($session['user'], $event)) json_error('Contract access required', 403);
    $contractId = $m[2];
    $contracts_table = DJ_Database::get_table_name('contracts');
    $signatures_table = DJ_Database::get_table_name('signatures');

    $c = DJ_Database::get_row("SELECT * FROM $contracts_table WHERE event_id = ? ORDER BY revision DESC LIMIT 1", [$id]);
    if (!$c || $c['id'] !== $contractId || $c['status'] !== 'Issued') {
        json_error('Contract is no longer awaiting signature', 409);
    }
    $c['snapshot'] = json_decode($c['snapshot'], true) ?: [];
    if (!DJ_ClientBooking::canSign($session['user'], $c)) json_error('Only the designated signer can sign this contract.', 403);
    if (!is_string($input['hash'] ?? null) || !hash_equals($c['hash'], $input['hash'])) {
        json_error('The contract has changed. Refresh to review the latest version.', 409);
    }
    $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
    if ($name === '' || strlen($name) > 800 || ($input['agree'] ?? null) !== true
        || ($input['electronicConsent'] ?? null) !== true || ($input['demoAcknowledged'] ?? null) !== true) {
        json_error('Enter your name and confirm the signing statements.', 422);
    }
    if (($c['snapshot']['event']['type'] ?? '') === 'School dance'
        && (empty($input['title']) || empty($input['organization']) || ($input['authority'] ?? null) !== true)) {
        json_error('Enter your title and organization and confirm your signing authority.', 422);
    }
    $signature = [
        'method' => 'electronic',
        'name' => $name,
        'email' => $session['user']['email'] ?? '',
        'signedAt' => DJ_Database::now(),
        'contractHash' => $c['hash']
    ];

    if (($c['snapshot']['event']['type'] ?? '') === 'School dance') {
        $signature['title'] = is_string($input['title']) ? trim($input['title']) : '';
        $signature['organization'] = is_string($input['organization']) ? trim($input['organization']) : '';
        if ($signature['title'] === '' || $signature['organization'] === ''
            || strlen($signature['title']) > 800 || strlen($signature['organization']) > 1200) {
            json_error('Enter a valid title and school organization.', 422);
        }
    }

    $pdo = DJ_Database::pdo();
    $pdo->beginTransaction();
    try {
        $updated = DJ_Database::update($contracts_table, ['status' => 'Signed'], [
            'id' => $contractId, 'event_id' => $id, 'status' => 'Issued'
        ]);
        if (!$updated) {
            $pdo->rollBack();
            json_error('Contract is no longer awaiting signature', 409);
        }
        if (!DJ_Database::insert($signatures_table, ['contract_id' => $contractId, 'body' => json_encode($signature, JSON_THROW_ON_ERROR)])) {
            throw new RuntimeException('Signature could not be saved.');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error('Your signature could not be saved. Refresh and try again.', 500);
    }
    json_response(['ok' => true]);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/contracts/([a-f0-9-]+)/void$#', $path, $m)) {
    require_db();
    require_admin();
    $id = $m[1];
    $contractId = $m[2];
    $contracts_table = DJ_Database::get_table_name('contracts');
    DJ_Database::update($contracts_table, ['status' => 'Voided'], ['id' => $contractId, 'event_id' => $id]);
    json_response(['ok' => true]);
}

if ($method === 'GET' && preg_match('#^(admin|portal)/events/([a-f0-9-]+)/contracts/([a-f0-9-]+)/download$#', $path, $m)) {
    require_db();
    $session = $m[1] === 'admin' ? require_admin() : require_auth();
    $id = $m[2];
    $event = DJ_Database::get_event($id);
    if (!$event) json_error('Event not found', 404);
    if (!DJ_ClientBooking::access($session['user'], $event)) json_error('Contract access required', 403);
    $contractId = $m[3];
    $contracts_table = DJ_Database::get_table_name('contracts');
    $signatures_table = DJ_Database::get_table_name('signatures');

    $c = DJ_Database::get_row("SELECT * FROM $contracts_table WHERE id = ? AND event_id = ?", [$contractId, $id]);
    if (!$c) json_error('Contract not found', 404);

    $sig = DJ_Database::get_row("SELECT body FROM $signatures_table WHERE contract_id = ?", [$c['id']]);
    $snap = json_decode($c['snapshot'], true) ?: [];

    $brandName = $config['brand']['name'] ?? 'DJ Jesse B';
    $rev = (int)($c['revision'] ?? 1);
    $statusSafe = htmlspecialchars((string)($c['status'] ?? ''), ENT_QUOTES, 'UTF-8');
    $issuedSafe = htmlspecialchars((string)($c['created_at'] ?? ''), ENT_QUOTES, 'UTF-8');
    $html = "<!doctype html><html><head><meta charset='utf-8'><title>Contract v{$rev}</title>"
          . "<style>body{font-family:sans-serif;max-width:800px;margin:40px auto;line-height:1.6;color:#1e293b;padding:0 20px;}h1,h2{color:#0f172a;}pre{background:#f1f5f9;padding:16px;border-radius:8px;white-space:pre-wrap;}</style></head><body>"
          . "<h1>" . htmlspecialchars((string)($snap['event']['name'] ?? ($brandName . ' Entertainment Agreement')), ENT_QUOTES, 'UTF-8') . "</h1>"
          . "<p><b>Version {$rev}</b> · Status: <b>{$statusSafe}</b> · Issued: {$issuedSafe}</p>"
          . "<hr>"
          . "<h3>Event Details</h3>"
          . "<p>Client: " . htmlspecialchars($snap['signerName'] ?? '') . " (" . htmlspecialchars($snap['signerEmail'] ?? '') . ")<br>"
          . "Event Date: " . htmlspecialchars($snap['event']['date'] ?? '') . " · Venue: " . htmlspecialchars($snap['event']['venue'] ?? 'To be arranged') . "<br>"
          . "Contract Total: $" . number_format($snap['financials']['amount'] ?? 0, 2) . " · Required Retainer: $" . number_format($snap['financials']['depositRequired'] ?? 250, 2) . "</p>"
          . "<h3>Terms & Conditions:</h3><pre>" . htmlspecialchars($snap['terms'] ?? '') . "</pre>"
          . "<h3>Electronic Signature:</h3><pre>" . htmlspecialchars($sig ? $sig['body'] : 'Unsigned') . "</pre>"
          . "</body></html>";

    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="contract-v' . $rev . '.html"');
    echo $html;
    exit;
}

// -------------------------------------------------------------
// 5. LIVE MUSIC / SONG REQUESTS (PUBLIC & BOOTH)
// -------------------------------------------------------------

function ensure_music_options(): void {
    DJ_RequestLifecycle::install();
    $options = DJ_Database::get_table_name('music_request_options');
    DJ_Database::pdo()->exec("CREATE TABLE IF NOT EXISTS $options (
        event_id varchar(64) NOT NULL PRIMARY KEY,
        show_approved tinyint NOT NULL DEFAULT 0
    )");
    $table = DJ_Database::get_table_name('music_request_votes');
    DJ_Database::pdo()->exec("CREATE TABLE IF NOT EXISTS $table (
        event_id varchar(64) NOT NULL,
        request_id varchar(64) NOT NULL,
        device_hash varchar(64) NOT NULL,
        submission_key varchar(64) NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY (request_id, device_hash),
        UNIQUE (event_id, submission_key)
    )");
}

function music_school_event(array $event): bool {
    return stripos($event['type'] ?? '', 'school') !== false
        || in_array(strtolower($event['type'] ?? ''), ['prom', 'homecoming'], true);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/music/kiosks$#', $path, $m) && $method === 'POST') {
    require_db();
    $admin = require_admin();
    DJ_RequestKiosk::install();
    DJ_RequestKiosk::admin($m[1], $input, $admin);
}

if (strncmp($path, 'kiosk/', 6) === 0) {
    if (($_SERVER['HTTP_X_DJ_KIOSK'] ?? '') !== '1') json_error('Open the request kiosk page.', 403);
    require_db();
    DJ_RequestKiosk::install();
    if ($path === 'kiosk/status' && $method === 'GET') DJ_RequestKiosk::status();
    if ($path === 'kiosk/pair' && $method === 'POST') {
        if ($protocol !== 'https://') json_error('The request kiosk requires HTTPS.', 403);
        DJ_RequestKiosk::pair($input);
    }
    if ($path === 'kiosk/exit' && $method === 'POST') DJ_RequestKiosk::exit($input);
    if ($path !== 'kiosk/requests' || $method !== 'POST') json_error('Unsupported kiosk request.', 405);
}

$fromKiosk = $path === 'kiosk/requests';
if ($fromKiosk || preg_match('#^music/([a-f0-9]{64})$#', $path, $m)) {
    require_db();
    ensure_music_options();
    $kiosk = $fromKiosk ? DJ_RequestKiosk::session() : null;
    if ($fromKiosk && !DJ_RequestKiosk::usable($kiosk)) json_error('This kiosk is unavailable.', 423);
    $token = $fromKiosk ? null : $m[1];
    $settings_table = DJ_Database::get_table_name('music_request_settings');
    $requests_table = DJ_Database::get_table_name('music_requests');
    $blocks_table = DJ_Database::get_table_name('music_request_blocks');
    $votes_table = DJ_Database::get_table_name('music_request_votes');
    $options_table = DJ_Database::get_table_name('music_request_options');

    $s = $fromKiosk
        ? DJ_Database::get_row("SELECT * FROM $settings_table WHERE event_id = ?", [$kiosk['event_id']])
        : DJ_Database::get_row("SELECT * FROM $settings_table WHERE token = ?", [$token]);
    $event = $s ? DJ_Database::get_event($s['event_id']) : null;
    if (!$event) json_error('Song request link not available or event not found', 404);
    $eventId = $s['event_id'];
    $lifecycle = DJ_RequestLifecycle::current($event, $s);
    $deviceId = $method === 'GET' ? ($_SERVER['HTTP_X_REQUEST_DEVICE'] ?? '') : ($input['deviceId'] ?? '');
    $deviceHash = is_string($deviceId) && preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $deviceId)
        ? hash('sha256', $eventId . ':' . $deviceId) : null;
    $school = music_school_event($event);
    $disclaimer = 'DJ Jesse B chooses which requests fit the event. Requests are not guaranteed.'
        . ($school ? ' Clean edits only.' : '');

    if ($method === 'GET') {
        $mine = $deviceHash ? DJ_Database::get_results(
            "SELECT r.title, r.artist, r.status FROM $requests_table r
             WHERE r.event_id = ? AND (r.device_hash = ? OR EXISTS
                (SELECT 1 FROM $votes_table v WHERE v.request_id = r.id AND v.device_hash = ?))
             ORDER BY r.created_at DESC", [$eventId, $deviceHash, $deviceHash]
        ) : [];
        $suggestions = [];
        if ($lifecycle['state'] === 'active' && DJ_Database::get_var("SELECT show_approved FROM $options_table WHERE event_id = ?", [$eventId])) {
            $suggestions = DJ_Database::get_results(
                "SELECT r.id, r.title, r.artist, (SELECT COUNT(*) FROM $votes_table v WHERE v.request_id = r.id) AS votes
                 FROM $requests_table r WHERE r.event_id = ? AND r.status = 'Approved'
                 ORDER BY votes DESC, r.created_at ASC LIMIT 50", [$eventId]
            );
        }
        json_response([
            'suggestions' => $suggestions,
            'school' => $school,
            'event' => ['name' => $event['name'], 'date' => $event['date'], 'type' => $event['type']],
            'open' => $lifecycle['state'] === 'active',
            'state' => $lifecycle['state'],
            'tipLink' => $config['brand']['tip_link'] ?? '',
            'disclaimer' => $disclaimer,
            'mine' => $mine
        ]);
    }
    if ($method !== 'POST') json_error('Method not allowed', 405);

    $title = trim(is_string($input['title'] ?? null) ? $input['title'] : '');
    $artist = trim(is_string($input['artist'] ?? null) ? $input['artist'] : '');
    $key = $input['key'] ?? '';
    $voteFor = !$fromKiosk && is_string($input['voteFor'] ?? null) ? $input['voteFor'] : '';
    if ($title === '' || $artist === '' || mb_strlen($title) > 160 || mb_strlen($artist) > 160) {
        json_error('Enter a song title and artist, up to 160 characters each.', 400);
    }
    if ((!$fromKiosk && !$deviceHash) || !is_string($key) || !preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $key)) {
        json_error('Reload the event link and try again.', 400);
    }
    if ($fromKiosk) {
        // A fresh submission represents a new student. Retries keep the same key.
        $key = hash('sha256', 'kiosk:' . $kiosk['id'] . ':' . $key);
        $deviceHash = hash('sha256', 'kiosk-submission:' . $key);
    }

    $pdo = DJ_Database::pdo();
    $pdo->beginTransaction();
    try {
        // Serialize event writes so paired submissions cannot create two active copies.
        $current = DJ_RequestKiosk::lockEvent($eventId);
        $fail = static function(string $message, int $code) use ($pdo) {
            $pdo->rollBack();
            json_error($message, $code);
        };
        $finish = static function(string $id, bool $consolidated) use ($pdo, $disclaimer) {
            $pdo->commit();
            json_response(['ok' => true, 'reference' => $id, 'consolidated' => $consolidated, 'disclaimer' => $disclaimer]);
        };
        $lockedEvent = DJ_RequestLifecycle::lockedEvent($eventId);
        if ($fromKiosk) {
            $locked = DJ_RequestKiosk::session(true);
            if (!DJ_RequestKiosk::usable($locked) || $locked['id'] !== $kiosk['id']) {
                $fail('This kiosk is unavailable.', 423);
            }
        } elseif (!$current || $current['token'] !== $token) {
            $fail('Scan the latest event QR code.', 404);
        }
        $existing = DJ_Database::get_var(
            "SELECT id FROM $requests_table WHERE event_id = ? AND submission_key = ? AND device_hash = ?",
            [$eventId, $key, $deviceHash]
        );
        if ($existing) $finish($existing, false);
        $existingVote = DJ_Database::get_var(
            "SELECT request_id FROM $votes_table WHERE event_id = ? AND submission_key = ? AND device_hash = ?",
            [$eventId, $key, $deviceHash]
        );
        if ($existingVote) $finish($existingVote, true);
        if (DJ_RequestLifecycle::current($lockedEvent, $current)['state'] !== 'active') {
            $fail('This event is not accepting song requests right now.', 423);
        }
        if (DJ_Database::get_var("SELECT 1 FROM $blocks_table WHERE event_id = ? AND device_hash = ? AND blocked = 1", [$eventId, $deviceHash])) {
            $fail('Requests from this browser have been disabled for this event.', 403);
        }

        $normalize = static fn(string $value): string => mb_strtolower(trim(preg_replace('/\\s+/u', ' ', $value)), 'UTF-8');
        $match = null;
        $active = DJ_Database::get_results(
            "SELECT id, title, artist, device_hash, status FROM $requests_table
             WHERE event_id = ? AND status IN ('Pending', 'Approved') ORDER BY created_at, id", [$eventId]
        );
        if ($voteFor && !DJ_Database::get_var("SELECT show_approved FROM $options_table WHERE event_id = ?", [$eventId])) {
            $fail('Guest voting on approved songs is unavailable.', 409);
        }
        foreach ($active as $row) {
            if ($voteFor && ($row['id'] !== $voteFor || $row['status'] !== 'Approved')) continue;
            if ($normalize($row['title']) === $normalize($title) && $normalize($row['artist']) === $normalize($artist)) {
                $match = $row;
                break;
            }
        }
        if ($voteFor && !$match) $fail('This song is no longer available to vote on.', 409);
        if ($match && ($match['device_hash'] === $deviceHash || DJ_Database::get_var(
            "SELECT 1 FROM $votes_table WHERE request_id = ? AND device_hash = ?", [$match['id'], $deviceHash]
        ))) $finish($match['id'], true);

        if (!$fromKiosk) {
            $recent = DJ_Database::get_col(
            "SELECT created_at FROM $requests_table WHERE event_id = ? AND device_hash = ? AND created_at >= ?
             UNION ALL SELECT created_at FROM $votes_table WHERE event_id = ? AND device_hash = ? AND created_at >= ?",
            [$eventId, $deviceHash, gmdate('Y-m-d H:i:s', time() - 3600),
             $eventId, $deviceHash, gmdate('Y-m-d H:i:s', time() - 3600)]
            );
            $cooldown = (int)($config['security']['rate_limit_seconds'] ?? 15);
            if ($cooldown < 1) $cooldown = 15;
            if ($recent) {
                $left = $cooldown - (time() - strtotime(max($recent) . ' UTC'));
                if ($left > 0) $fail("Please wait $left seconds before sending another song.", 429);
            }
            $hourlyMax = (int)($config['security']['max_requests_hour'] ?? 30);
            if ($hourlyMax > 0 && count($recent) >= $hourlyMax) $fail('Hourly song request limit reached for this device.', 429);
        }

        $now = DJ_Database::now();
        $reqId = $match['id'] ?? DJ_Database::uuid();
        if ($fromKiosk) {
            DJ_Database::insert(DJ_RequestKiosk::sources(), ['request_id' => $reqId, 'submission_key' => $key]);
        }
        if ($match) {
            DJ_Database::insert($votes_table, [
                'event_id' => $eventId, 'request_id' => $match['id'], 'device_hash' => $deviceHash,
                'submission_key' => $key, 'created_at' => $now
            ]);
            $finish($match['id'], true);
        }
        DJ_Database::insert($requests_table, [
            'id' => $reqId, 'event_id' => $eventId, 'submission_key' => $key,
            'title' => $title, 'artist' => $artist, 'status' => 'Pending', 'version' => 1,
            'created_at' => $now, 'updated_at' => $now, 'device_hash' => $deviceHash
        ]);
        $finish($reqId, false);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (in_array((string)$error->getCode(), ['23000', 'HY000'], true)) {
            json_error('The request could not be saved. Please try again.', 409);
        }
        throw $error;
    }
}

if ($path === 'admin/music/events' && $method === 'GET') {
    require_db();
    require_admin();
    $events = DJ_Database::get_all_events();
    DJ_RequestLifecycle::install();
    $settings_table = DJ_Database::get_table_name('music_request_settings');
    $requests_table = DJ_Database::get_table_name('music_requests');

    $out = [];
    foreach ($events as $e) {
        $s = DJ_Database::get_row("SELECT * FROM $settings_table WHERE event_id = ?", [$e['id']]);
        $counts = [
            'Pending' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Pending'", [$e['id']]),
            'Approved' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Approved'", [$e['id']]),
            'Played' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Played'", [$e['id']]),
            'Denied' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Denied'", [$e['id']])
        ];
        $state = DJ_RequestLifecycle::current($e, $s)['state'];
        $out[] = [
            'id' => $e['id'],
            'name' => $e['name'],
            'date' => $e['date'],
            'type' => $e['type'],
            'counts' => $counts,
            'enabled' => $state === 'active',
            'state' => $state,
            'hasLink' => (bool)$s
        ];
    }
    json_response($out);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/music$#', $path, $m)) {
    require_db();
    $admin = require_admin();
    $id = $m[1];
    $event = DJ_Database::get_event($id);
    if (!$event) json_error('Event not found', 404);

    $settings_table = DJ_Database::get_table_name('music_request_settings');
    $requests_table = DJ_Database::get_table_name('music_requests');
    $blocks_table = DJ_Database::get_table_name('music_request_blocks');

    ensure_music_options();
    DJ_RequestKiosk::install();
    $s = DJ_Database::get_row("SELECT * FROM $settings_table WHERE event_id = ?", [$id]);

    $options_table = DJ_Database::get_table_name('music_request_options');
    if (!in_array($method, ['GET', 'POST'], true)) json_error('Method not allowed', 405);
    if ($method === 'POST') {
        if (!hash_equals($admin['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) json_error('Reload the request desk and try again.', 403);
        $action = $input['action'] ?? '';
        if ($action === 'open') $action = $s ? 'resume' : 'setup';
        if (!in_array($action, ['setup', 'resume', 'pause', 'end', 'extend', 'schedule', 'rotate', 'preferences'], true)) {
            json_error('Invalid request setting.', 400);
        }

        $pdo = DJ_Database::pdo();
        $pdo->beginTransaction();
        try {
            $s = DJ_RequestKiosk::lockEvent($id);
            $event = DJ_RequestLifecycle::lockedEvent($id);
            $fail = static function(string $message, int $code = 409) use ($pdo): void {
                $pdo->rollBack();
                json_error($message, $code);
            };
            if (!$event) $fail('Event not found.', 404);
            if ((int)($input['version'] ?? 0) !== (int)($s['version'] ?? 1)) {
                $fail('Settings changed. Check the latest state and retry.');
            }
            if (!$s && !in_array($action, ['setup', 'schedule'], true)) $fail('Create the event link first.');
            $override = DJ_RequestLifecycle::settings($id);
            $now = time();
            $lifecycle = DJ_RequestLifecycle::status($event, $s, $override, $now);
            $state = $lifecycle['state'];
            if ($lifecycle['terminal'] || ($s && $state === 'archived')) $fail('This request session has ended.');
            if ($lifecycle['ended'] && in_array($action, ['pause', 'resume', 'extend', 'schedule', 'end'], true)) {
                $fail('Requests were ended for this event.');
            }
            $enabled = (int)($s['enabled'] ?? 1);
            $token = (!$s || $action === 'rotate') ? bin2hex(random_bytes(32)) : $s['token'];
            if ($action === 'pause' || $action === 'resume') {
                if ($state === 'closed') $fail('Extend the cutoff before resuming requests.');
                $enabled = $action === 'resume' ? 1 : 0;
            } elseif ($action === 'end') {
                $override['ended_at'] = min($now, $lifecycle['cutoffAt'] ?? $now);
            } elseif ($action === 'extend') {
                $minutes = $input['minutes'] ?? null;
                if (!is_int($minutes) || $minutes < 1 || $minutes > 240) $fail('Choose 1 to 240 minutes.', 400);
                if ($lifecycle['cutoffAt'] === null) $fail('Set an event schedule before extending requests.');
                $override['extension_minutes'] = (int)($override['extension_minutes'] ?? 0) + $minutes
                    + (int)ceil(max(0, $now - $lifecycle['cutoffAt']) / 60);
            } elseif ($action === 'schedule') {
                $timezone = $input['timezone'] ?? '';
                $zone = is_string($timezone) ? DJ_RequestLifecycle::timezone($timezone ?: ($event['timezone'] ?? 'America/New_York')) : null;
                if (!$zone) $fail('Enter a valid timezone, such as America/New_York.', 400);
                $override['timezone'] = $timezone ?: null;
                $override['extension_minutes'] = 0;
                foreach (['start' => 'start_at', 'cutoff' => 'cutoff_at'] as $field => $column) {
                    $value = $input[$field] ?? '';
                    $override[$column] = is_string($value) && $value !== '' ? DJ_RequestLifecycle::timestamp($value, $zone) : null;
                    if ($value !== '' && $override[$column] === null) $fail('Enter valid local request times.', 400);
                }
                $candidate = DJ_RequestLifecycle::status($event, $s, $override, $now);
                if ($candidate['cutoffAt'] === null && (isset($override['start_at']) || isset($override['cutoff_at']))) {
                    $fail('Request cutoff must be after the start time.', 400);
                }
            }
            if (in_array($action, ['end', 'extend', 'schedule'], true)) {
                DJ_Database::replace(DJ_RequestLifecycle::table(), array_merge($override, ['event_id' => $id]));
            }
            if ($action === 'preferences') {
                DJ_Database::replace($options_table, ['event_id' => $id, 'show_approved' => !empty($input['showApproved']) ? 1 : 0]);
            }
            $values = ['token' => $token, 'enabled' => $enabled, 'version' => $s ? (int)$s['version'] + 1 : 1];
            if ($s) DJ_Database::update($settings_table, $values, ['event_id' => $id]);
            else DJ_Database::insert($settings_table, $values + ['event_id' => $id]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $s = DJ_Database::get_row("SELECT * FROM $settings_table WHERE event_id = ?", [$id]);
    }

    $lifecycle = DJ_RequestLifecycle::current($event, $s);
    $guestUrl = $s ? "{$baseUrl}/#music/{$s['token']}" : null;

    $counts = [
        'Pending' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Pending'", [$id]),
        'Approved' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Approved'", [$id]),
        'Played' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Played'", [$id]),
        'Denied' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Denied'", [$id])
    ];

    // Get all requests
    $reqRows = DJ_Database::get_results(
        "SELECT r.*,
                (SELECT COUNT(*) FROM " . DJ_RequestKiosk::sources() . " k WHERE k.request_id = r.id) AS kiosk_count,
                EXISTS(SELECT 1 FROM " . DJ_RequestKiosk::sources() . " k WHERE k.request_id = r.id AND k.submission_key = r.submission_key) AS kiosk_origin,
                (SELECT COUNT(*) FROM " . DJ_Database::get_table_name('music_request_votes') . " v WHERE v.request_id = r.id) AS votes,
                EXISTS(SELECT 1 FROM $blocks_table b WHERE b.event_id = r.event_id AND b.device_hash = r.device_hash AND b.blocked = 1) as requesterBlocked
         FROM $requests_table r 
         WHERE r.event_id = ? 
         ORDER BY 
            CASE r.status WHEN 'Approved' THEN 0 WHEN 'Pending' THEN 1 WHEN 'Played' THEN 2 ELSE 3 END,
            r.created_at ASC",
        [$id]
    );
    $requests = [];
    foreach ($reqRows as $r) {
        $requests[] = [
            'id' => $r['id'],
            'eventId' => $r['event_id'],
            'title' => $r['title'],
            'artist' => $r['artist'],
            'status' => $r['status'],
            'version' => (int)$r['version'],
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
            'requesterBlocked' => !empty($r['requesterBlocked']),
            'votes' => (int)$r['votes'],
            'kioskCount' => (int)$r['kiosk_count'],
            'kioskOrigin' => (bool)$r['kiosk_origin']
        ];
    }

    json_response([
        'event' => [
            'id' => $event['id'],
            'name' => $event['name'],
            'date' => $event['date'],
            'type' => $event['type']
        ],
        'config' => [
            'enabled' => $lifecycle['state'] === 'active',
            'paused' => $s && empty($s['enabled']),
            'lifecycle' => $lifecycle,
            'url' => $guestUrl,
            'showApproved' => (bool)DJ_Database::get_var("SELECT show_approved FROM $options_table WHERE event_id = ?", [$id]),
            'version' => (int)($s['version'] ?? 1)
        ],
        'requests' => $requests,
        'kiosks' => DJ_RequestKiosk::summaries($id),
        'counts' => $counts
    ]);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/music/reset$#', $path, $m) && $method === 'POST') {
    require_db();
    $admin = require_admin();
    if (!hash_equals($admin['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) json_error('Reload the request desk and try again.', 403);
    if (($input['confirm'] ?? false) !== true) json_error('Confirm that you want to reset the request list.');
    $id = $m[1];
    if (!DJ_Database::get_event($id)) json_error('Event not found', 404);
    ensure_music_options();
    DJ_RequestKiosk::install();
    $requests = DJ_Database::get_table_name('music_requests');
    $pdo = DJ_Database::pdo();
    $pdo->beginTransaction();
    try {
        DJ_RequestLifecycle::guardHistory($id, DJ_RequestKiosk::lockEvent($id));
        foreach (['music_request_history', 'music_kiosk_submissions'] as $name) {
            $table = DJ_Database::get_table_name($name);
            DJ_Database::query("DELETE FROM $table WHERE request_id IN (SELECT id FROM $requests WHERE event_id = ?)", [$id]);
        }
        foreach (['music_request_votes', 'music_request_blocks', 'music_requests'] as $name) {
            DJ_Database::delete(DJ_Database::get_table_name($name), ['event_id' => $id]);
        }
        $pdo->commit();
        json_response(['ok' => true]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

if (preg_match('#^admin/events/([a-f0-9-]+)/music/requests/([a-f0-9-]+)$#', $path, $m)) {
    require_db();
    require_admin();
    $id = $m[1];
    if ($method !== 'PUT') json_error('Method not allowed', 405);
    ensure_music_options();
    DJ_RequestKiosk::install();
    $requestId = $m[2];
    $requests_table = DJ_Database::get_table_name('music_requests');
    $blocks_table = DJ_Database::get_table_name('music_request_blocks');
    $history_table = DJ_Database::get_table_name('music_request_history');

    $row = DJ_Database::get_row("SELECT * FROM $requests_table WHERE id = ? AND event_id = ?", [$requestId, $id]);
    if (!$row) json_error('Request not found', 404);

    $session = current_session();
    $actorId = $session['user']['email'] ?? 'admin';

    if (isset($input['action']) && in_array($input['action'], ['block', 'unblock'])) {
        $pdo = DJ_Database::pdo();
        $pdo->beginTransaction();
        DJ_RequestLifecycle::guardHistory($id, DJ_RequestKiosk::lockEvent($id));
        if (!DJ_Database::get_var("SELECT 1 FROM $requests_table WHERE id = ? AND event_id = ?", [$requestId, $id])) {
            $pdo->rollBack();
            json_error('Request not found', 404);
        }
        $kioskSources = DJ_RequestKiosk::sources();
        if (DJ_Database::get_var("SELECT 1 FROM $kioskSources WHERE request_id = ? AND submission_key = ?", [$requestId, $row['submission_key']])) {
            $pdo->rollBack();
            json_error('Use the kiosk controls to pause or revoke a kiosk.', 409);
        }
        $blocked = ($input['action'] === 'block') ? 1 : 0;
        DJ_Database::replace($blocks_table, [
            'event_id' => $id,
            'device_hash' => $row['device_hash'],
            'blocked' => $blocked,
            'updated_at' => DJ_Database::now(),
            'actor_id' => $actorId
        ]);
        DJ_Database::insert($history_table, [
            'request_id' => $row['id'],
            'status' => $blocked ? 'Requester blocked' : 'Requester unblocked',
            'actor_id' => $actorId,
            'changed_at' => DJ_Database::now()
        ]);
        $pdo->commit();
    } elseif (isset($input['status'])) {
        $status = trim((string)$input['status']);
        if (!in_array($status, ['Pending', 'Approved', 'Played', 'Denied'], true)) json_error('Invalid request status.', 400);
        if ((int)($input['version'] ?? 0) !== (int)$row['version']) json_error('This song changed. Check the queue and try again.', 409);
        $pdo = DJ_Database::pdo();
        $pdo->beginTransaction();
        DJ_RequestLifecycle::guardHistory($id, DJ_RequestKiosk::lockEvent($id));
        $changed = DJ_Database::update($requests_table, [
            'status' => $status,
            'version' => (int)$row['version'] + 1,
            'updated_at' => DJ_Database::now()
        ], ['id' => $requestId, 'version' => $row['version']]);
        if (!$changed) {
            $pdo->rollBack();
            json_error('This song changed. Check the queue and try again.', 409);
        }

        DJ_Database::insert($history_table, [
            'request_id' => $row['id'],
            'status' => $status,
            'actor_id' => $actorId,
            'changed_at' => DJ_Database::now()
        ]);
        $pdo->commit();
    }

    $counts = [
        'Pending' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Pending'", [$id]),
        'Approved' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Approved'", [$id]),
        'Played' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Played'", [$id]),
        'Denied' => (int)DJ_Database::get_var("SELECT COUNT(*) FROM $requests_table WHERE event_id = ? AND status = 'Denied'", [$id])
    ];

    $reqRows = DJ_Database::get_results(
        "SELECT r.*,
                (SELECT COUNT(*) FROM " . DJ_RequestKiosk::sources() . " k WHERE k.request_id = r.id) AS kiosk_count,
                EXISTS(SELECT 1 FROM " . DJ_RequestKiosk::sources() . " k WHERE k.request_id = r.id AND k.submission_key = r.submission_key) AS kiosk_origin,
                (SELECT COUNT(*) FROM " . DJ_Database::get_table_name('music_request_votes') . " v WHERE v.request_id = r.id) AS votes,
                EXISTS(SELECT 1 FROM $blocks_table b WHERE b.event_id = r.event_id AND b.device_hash = r.device_hash AND b.blocked = 1) as requesterBlocked
         FROM $requests_table r 
         WHERE r.event_id = ? 
         ORDER BY 
            CASE r.status WHEN 'Approved' THEN 0 WHEN 'Pending' THEN 1 WHEN 'Played' THEN 2 ELSE 3 END,
            r.created_at ASC",
        [$id]
    );
    $requests = [];
    foreach ($reqRows as $r) {
        $requests[] = [
            'id' => $r['id'],
            'eventId' => $r['event_id'],
            'title' => $r['title'],
            'artist' => $r['artist'],
            'status' => $r['status'],
            'version' => (int)$r['version'],
            'createdAt' => $r['created_at'],
            'updatedAt' => $r['updated_at'],
            'requesterBlocked' => !empty($r['requesterBlocked']),
            'votes' => (int)$r['votes'],
            'kioskCount' => (int)$r['kiosk_count'],
            'kioskOrigin' => (bool)$r['kiosk_origin']
        ];
    }

    json_response([
        'requests' => $requests,
        'counts' => $counts
    ]);
}

function dj_request_qr(string $baseUrl, string $token): string {
    return DJ_QRCode::svg("{$baseUrl}/#music/{$token}", 320, 4);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/music/qr$#', $path, $m)) {
    require_db();
    require_admin();
    if ($method !== 'GET') json_error('Method not allowed', 405);
    $id = $m[1];
    $settings_table = DJ_Database::get_table_name('music_request_settings');
    $s = DJ_Database::get_row("SELECT * FROM $settings_table WHERE event_id = ?", [$id]);
    if (!$s || !$s['token']) {
        json_error('QR not available', 404);
    }

    $svg = dj_request_qr($baseUrl, $s['token']);

    header('Content-Type: image/svg+xml');
    header('Content-Disposition: inline; filename="event-music-qr.svg"');
    echo $svg;
    exit;
}

// -------------------------------------------------------------
// 6. INTAKE & DATE REQUESTS
// -------------------------------------------------------------

function synthesize_quote(array $body): array {
    $type = $body['type'] ?? 'Wedding';
    $guests = (int)($body['guests'] ?? 120);
    $legacyPrivateQuote = $type === 'Private party' && ($body['quote']['catalogVersion'] ?? '') === '2026-11-private-v3';
    $selection = is_array($body['selection'] ?? null) ? $body['selection'] : (is_array($body['quote']['selection'] ?? null) ? $body['quote']['selection'] : []);
    $privateHours = (float)($selection['djHours'] ?? 4);
    if (!is_finite($privateHours) || $privateHours < 0 || $privateHours > 24) $privateHours = 4;
    $privateHours = round($privateHours * 2) / 2;
    $privateTotal = min(4, $privateHours) * 200 + max(0, $privateHours - 4) * 300;
    $hasSavedQuote = is_array($body['quote'] ?? null) && !empty($body['quote']['catalogVersion']) && !$legacyPrivateQuote;
    $total = (float)(($legacyPrivateQuote ? null : ($body['quote']['total'] ?? null)) ?? ($body['amount'] ?? ($type === 'Corporate' ? 2200 : ($type === 'School dance' ? 1800 : 800))));
    if ($type === 'Private party' && (!$hasSavedQuote || $legacyPrivateQuote)) $total = $privateTotal;

    if ($type === 'Wedding') {
        return [
            'catalogVersion' => '2026-11-11',
            'selection' => [
                'id' => 'full',
                'guestCount' => $guests,
                'additionalSound' => false,
                'extraSubwoofers' => 0,
                'booth' => 'White',
                'extraHalfHours' => 0,
                'lighting' => 'none',
                'bubbles' => false,
                'haze' => false,
                'bubblesApproval' => 'Pending',
                'hazeApproval' => 'Pending',
                'additionalCharge' => 0,
                'chargeNote' => '',
                'extraTopPairs' => 0
            ],
            'package' => [
                'id' => 'full',
                'name' => 'The Full Wedding Experience',
                'price' => $total,
                'hours' => 5.5,
                'ceremony' => true,
                'cocktail' => true,
                'features' => [
                    'DJ Jesse B. as your reception DJ and MC',
                    'A dedicated assistant',
                    'Wedding Planning App',
                    'Your choice of white or black DJ booth',
                    'Ceremony sound with wireless microphones',
                    'Cocktail-hour sound with custom mix',
                    'Premium reception sound system with wireless microphones',
                    'Advanced dance-floor lighting',
                    'Up to 5.5 hours total wedding coverage'
                ]
            ],
            'items' => [
                ['name' => 'The Full Wedding Experience', 'quantity' => 1, 'unitPrice' => $total, 'total' => $total]
            ],
            'total' => $total,
            'coverageHours' => 5.5,
            'ceremonyCondition' => 'Included ceremony coverage requires the ceremony to be at the same location as the reception.',
            'cocktailIncluded' => true,
            'soundCapacityNotice' => '',
            'soundReviewRequired' => false
        ];
    } elseif ($type === 'School dance') {
        return [
            'catalogVersion' => '2026-11-14-school-2-3-4-hours',
            'selection' => [
                'id' => 'prom',
                'guestCount' => $guests,
                'additionalSound' => false,
                'extraSubwoofers' => 0,
                'booth' => 'Premium',
                'extraHalfHours' => 0,
                'lighting' => 'none',
                'bubbles' => false,
                'haze' => false,
                'bubblesApproval' => 'Pending',
                'hazeApproval' => 'Approved',
                'glow' => false,
                'additionalCharge' => 0,
                'chargeNote' => '',
                'extraTopPairs' => 0
            ],
            'package' => [
                'id' => 'prom',
                'name' => 'The Total Prom Experience',
                'price' => $total,
                'hours' => 4,
                'features' => [
                    'DJ Jesse B. as your prom DJ and MC',
                    'A dedicated assistant',
                    'Custom Song Request / Planning App',
                    'Premium DJ booth',
                    'Mocktail-hour sound with custom mix',
                    'Premium event sound system with subwoofer(s)',
                    'Advanced dance-floor lighting',
                    'Up to 4 hours total coverage'
                ]
            ],
            'items' => [
                ['name' => 'The Total Prom Experience', 'quantity' => 1, 'unitPrice' => $total, 'total' => $total]
            ],
            'total' => $total,
            'coverageHours' => 4
        ];
    } else {
        $privateEvent = $type === 'Private party';
        $hours = $privateEvent ? $privateHours : 4;
        $firstHours = min(4, $hours);
        $extraHours = max(0, $hours - 4);
        $items = [];
        if ($privateEvent) {
            if ($firstHours > 0) $items[] = ['name' => 'DJ Jesse B. DJ and MC service', 'quantity' => $firstHours, 'unitPrice' => 200, 'total' => $firstHours * 200];
            if ($extraHours > 0) $items[] = ['name' => 'Additional DJ time booked in advance', 'quantity' => $extraHours * 2, 'unitPrice' => 150, 'total' => $extraHours * 300];
        } else {
            $items[] = ['name' => 'DJ Jesse B. DJ and MC service', 'quantity' => 4, 'unitPrice' => round($total / 4, 2), 'total' => $total];
        }
        return [
            'catalogVersion' => $privateEvent ? '2026-12-private-v10' : '2026-11-private-v3',
            'selection' => [
                'id' => ($type === 'Corporate' ? 'corporate' : 'private'),
                'guestCount' => $guests,
                'djHours' => $hours,
                'basicLighting' => $privateEvent,
                'lighting' => $selection['lighting'] ?? 'none',
                'glow' => !empty($selection['glow']),
                'bubbles' => !empty($selection['bubbles']),
                'haze' => !empty($selection['haze']),
                'additionalSound' => !empty($selection['additionalSound']),
                'extraSubwoofers' => (int)($selection['extraSubwoofers'] ?? 0)
            ],
            'package' => [
                'id' => ($type === 'Corporate' ? 'corporate' : 'private'),
                'name' => ($type === 'Corporate' ? 'Corporate event à la carte services' : 'Private event à la carte services'),
                'price' => $total,
                'hours' => $hours,
                'features' => [
                    'DJ Jesse B. as your DJ and MC',
                    'Premium sound system',
                    'Basic lighting',
                    'Custom DJ booth'
                ]
            ],
            'items' => $items,
            'total' => $total,
            'coverageHours' => $hours,
            'soundCapacityNotice' => ''
        ];
    }
}

require_once __DIR__ . '/InquiryReview.php';
require_once __DIR__ . '/InquiryReceipt.php';

if ($path === 'intake/requests' && $method === 'POST') {
    require_db();
    $reqs_table = DJ_Database::get_table_name('booking_requests');
    $key = trim((string)($input['key'] ?? DJ_Database::uuid()));

    $existing = DJ_Database::get_row("SELECT id FROM $reqs_table WHERE submission_key = ?", [$key]);
    if ($existing) {
        json_response(['reference' => $existing['id'], 'status' => 'Awaiting admin review']);
    }

    unset($input['inquiryHistory'], $input['informationRequest'], $input['travelReview'], $input['holdUntil'], $input['declineResponse']);
    // Client-supplied money fields are untrusted: require a sane, finite, non-negative amount before storing.
    // (Admins still review and approve every request; this stops junk/overflow values reaching contracts and Stripe.)
    foreach ([['quote', 'total'], ['amount', null]] as [$moneyKey, $moneySub]) {
        $holder = $moneySub === null ? $input : ($input[$moneyKey] ?? null);
        $raw = $moneySub === null ? ($input[$moneyKey] ?? null) : (is_array($holder) ? ($holder[$moneySub] ?? null) : null);
        if ($raw === null) continue;
        $clean = filter_var($raw, FILTER_VALIDATE_FLOAT);
        if ($clean === false || !is_finite($clean) || $clean < 0 || $clean > 250000) {
            json_error('Enter a valid quote amount.', 422, $moneyKey);
        }
        if ($moneySub === null) $input[$moneyKey] = round($clean, 2);
        else $input[$moneyKey][$moneySub] = round($clean, 2);
    }
    if (is_array($input['quote'] ?? null)) {
        if (isset($input['quote']['package']) && is_array($input['quote']['package']) && isset($input['quote']['package']['price'])) {
            $pkgPrice = filter_var($input['quote']['package']['price'], FILTER_VALIDATE_FLOAT);
            if ($pkgPrice === false || !is_finite($pkgPrice) || $pkgPrice < 0 || $pkgPrice > 250000) {
                json_error('Enter a valid package price.', 422, 'quote');
            }
            $input['quote']['package']['price'] = round($pkgPrice, 2);
        }
        if (isset($input['quote']['items']) && is_array($input['quote']['items'])) {
            foreach ($input['quote']['items'] as $idx => $item) {
                if (!is_array($item)) continue;
                foreach (['unitPrice', 'total'] as $mf) {
                    if (!isset($item[$mf])) continue;
                    $v = filter_var($item[$mf], FILTER_VALIDATE_FLOAT);
                    if ($v === false || !is_finite($v) || $v < 0 || $v > 250000) {
                        json_error('Enter a valid line item amount.', 422, 'quote');
                    }
                    $input['quote']['items'][$idx][$mf] = round($v, 2);
                }
                if (isset($item['quantity'])) {
                    $q = filter_var($item['quantity'], FILTER_VALIDATE_FLOAT);
                    if ($q === false || !is_finite($q) || $q < 0 || $q > 1000) {
                        json_error('Enter a valid line item quantity.', 422, 'quote');
                    }
                    $input['quote']['items'][$idx]['quantity'] = $q;
                }
            }
        }
    }
    foreach (['selection', 'quote'] as $selHost) {
        if ($selHost === 'selection' && is_array($input['selection'] ?? null)) {
            $selRef = &$input['selection'];
        } elseif ($selHost === 'quote' && is_array($input['quote']['selection'] ?? null)) {
            $selRef = &$input['quote']['selection'];
        } else {
            continue;
        }
        foreach (['hazeApproval', 'bubblesApproval'] as $apKey) {
            if (isset($selRef[$apKey]) && !in_array($selRef[$apKey], ['Pending', 'Approved', 'Declined'], true)) {
                $selRef[$apKey] = 'Pending';
            }
        }
        unset($selRef);
    }
    $input = array_replace($input, DJ_InquiryReview::details($input));
    $type = $input['type'] ?? 'Wedding';
    $sendReceipt = is_string($type) && isset(DJ_InquiryReceipt::EVENT_LABELS[$type]);
    if ($sendReceipt) {
        $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('Enter a valid email address.', 422, 'email');
        }
        $input['email'] = $email;
        $requiredNames = ['name' => 'contact name'];
        if ($type === 'School dance' || $type === 'Corporate') {
            $requiredNames['organization'] = $type === 'School dance' ? 'school or organization' : 'company or organization';
        }
        foreach ($requiredNames as $field => $label) {
            $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
            if ($value === '' || !preg_match('/^.{1,300}$/usD', $value)) {
                json_error("Enter your $label (up to 300 characters).", 422, $field);
            }
            $input[$field] = preg_replace('/\s+/u', ' ', $value);
        }
        $requestedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $input['date'])
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $input['date'])
            : false;
        if (!$requestedDate || $requestedDate->format('Y-m-d') !== $input['date']) {
            json_error('Enter a valid event date.', 422, 'date');
        }
        $guests = filter_var($input['guests'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($guests === false) {
            json_error('Enter the expected number of guests.', 422, 'guests');
        }
        $input['guests'] = $guests;
        if (($input['demo'] ?? false) !== true) {
            json_error('Confirm that your event details are accurate.', 422, 'demo');
        }
    }

    if (empty($input['quote']) || !is_array($input['quote'])) {
        $input['quote'] = synthesize_quote($input);
    }

    $id = DJ_Database::uuid();
    try {
        DJ_Database::insert($reqs_table, [
            'id' => $id,
            'submission_key' => $key,
            'body' => json_encode($input, JSON_THROW_ON_ERROR),
            'state' => DJ_InquiryReview::missing($input) ? 'Pending' : 'Ready for review',
            'event_id' => null,
            'version' => 1,
            'created_at' => DJ_Database::now()
        ]);
    } catch (PDOException $error) {
        // Another copy of this submission may have saved while validation was running.
        if ((string)$error->getCode() === '23000') {
            $existing = DJ_Database::get_row("SELECT id FROM $reqs_table WHERE submission_key = ?", [$key]);
            if ($existing) {
                json_response(['reference' => $existing['id'], 'status' => 'Awaiting admin review']);
            }
        }
        throw $error;
    }

    $response = ['reference' => $id, 'status' => 'Awaiting admin review'];
    if ($sendReceipt) {
        $response['receiptEmailAccepted'] = false;
        try {
            $response['receiptEmailAccepted'] = DJ_InquiryReceipt::send($id, $type, $input);
        } catch (Throwable $error) {
            error_log('Inquiry receipt error for ' . $id . ' (' . get_class($error) . ')');
        }
        if (!$response['receiptEmailAccepted']) {
            error_log('Inquiry receipt was not accepted for ' . $id);
        }
    }
    json_response($response);
}

if (preg_match('#^intake/requests/([a-f0-9-]+)/details$#D', $path, $match) && $method === 'POST') {
    require_db();
    $table = DJ_Database::get_table_name('booking_requests');
    $row = DJ_Database::get_row("SELECT * FROM $table WHERE id = ?", [$match[1]]);
    $body = json_decode($row['body'] ?? '', true) ?: [];
    $request = $body['informationRequest'] ?? [];
    $token = $input['token'] ?? '';
    if (($row['state'] ?? '') !== 'Awaiting information' || !is_string($token) ||
        !preg_match('/^[a-f0-9]{64}$/D', $token) || ($request['expiresAt'] ?? 0) <= time() ||
        !hash_equals($request['tokenHash'] ?? '', hash('sha256', $token))) {
        json_error('This update link is invalid or has expired. Contact DJ Jesse B for a new link.', 404);
    }
    if (!empty($input['preview'])) json_response(DJ_InquiryReview::details($body));
    $body = array_replace($body, DJ_InquiryReview::details(array_replace($body, $input)));
    unset($body['informationRequest'], $body['travelReview']);
    $body = DJ_InquiryReview::audit($body, 'Customer updated details', 'Customer');
    $state = DJ_InquiryReview::missing($body) ? 'Pending' : 'Ready for review';
    if (!DJ_Database::update($table, ['body' => json_encode($body, JSON_THROW_ON_ERROR), 'state' => $state, 'version' => (int)$row['version'] + 1], ['id' => $row['id'], 'version' => $row['version']])) {
        json_error('This inquiry changed. Contact DJ Jesse B for a new link.', 409);
    }
    json_response(['message' => 'Your information was saved for DJ review.']);
}

// Same-day commitments are treated conservatively: without reliable setup/travel
// times, a different event on the date is not proof that the slot is free.
function request_availability(array $request, string $requestId, array $events, array $pending): array {
    $date = $request['date'] ?? '';
    $conflicts = [];
    $otherRequests = [];
    if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['level' => 'review', 'events' => [], 'requests' => [], 'reasons' => ['A valid event date is required.']];
    }
    foreach ($events as $event) {
        if (($event['date'] ?? '') !== $date || in_array($event['status'] ?? '', ['Canceled', 'Archived'], true)) continue;
        $conflicts[] = [
            'name' => $event['name'] ?? 'Existing event',
            'status' => $event['status'] ?? 'Unknown',
            'startTime' => $event['startTime'] ?? '',
            'endTime' => $event['endTime'] ?? ''
        ];
    }
    foreach ($pending as $row) {
        if ($row['id'] === $requestId || !in_array($row['state'], ['Pending', 'Ready for review', 'Awaiting information', 'Approved for contract', 'Preliminarily approved'], true)) continue;
        $body = json_decode($row['body'], true) ?: [];
        if (($body['date'] ?? '') === $date) {
            $holdUntil = $row['state'] === 'Preliminarily approved' && !empty($body['holdUntil']) && strtotime($body['holdUntil']) > time() ? $body['holdUntil'] : null;
            $otherRequests[] = ['name' => $body['name'] ?? 'Other inquiry', 'holdUntil' => $holdUntil];
        }
    }
    $reasons = [];
    if ($conflicts) $reasons[] = 'Existing event on this date; verify commitments, setup and travel.';
    if ($otherRequests) $reasons[] = 'Another pending inquiry requests this date.';
    return ['level' => $reasons ? 'review' : 'available', 'events' => $conflicts, 'requests' => $otherRequests, 'reasons' => $reasons];
}

if ($path === 'admin/requests' && $method === 'GET') {
    require_db();
    require_admin();
    $reqs_table = DJ_Database::get_table_name('booking_requests');
    $rows = DJ_Database::get_results("SELECT * FROM $reqs_table ORDER BY created_at DESC");
    $eventsForReview = DJ_Database::get_all_events();
    $results = [];
    foreach ($rows as $r) {
        $b = json_decode($r['body'], true) ?: [];
        unset($b['informationRequest']);
        $legacyPrivateQuote = ($b['type'] ?? '') === 'Private party' && ($b['quote']['catalogVersion'] ?? '') === '2026-11-private-v3';
        if (empty($b['quote']) || empty($b['quote']['package']) || $legacyPrivateQuote) {
            $b['quote'] = synthesize_quote($b);
        }

        $workflow = null;
        if (!empty($r['event_id'])) {
            $ev = DJ_Database::get_event($r['event_id']);
            $workflow = [
                'stage' => ($ev && ($ev['status'] ?? '') === 'Confirmed') ? 'Confirmed booking' : 'Awaiting contract & retainer',
                'depositReceived' => (float)($ev['depositReceived'] ?? 0),
                'planningUnlocked' => ($ev && DJ_ClientBooking::step($ev, 'planner')['stage'] === 'planning' && ($ev['contractStatus'] ?? '') === 'Signed')
            ];
        }

        $results[] = array_merge($b, [
            'id' => $r['id'],
            'name' => $b['name'] ?? ($b['clientName'] ?? 'Event Request'),
            'email' => $b['email'] ?? ($b['clientEmail'] ?? ''),
            'phone' => $b['phone'] ?? ($b['clientPhone'] ?? ''),
            'venue' => $b['venue'] ?? '',
            'notes' => $b['notes'] ?? ($b['message'] ?? ''),
            'state' => $r['state'] === 'Pending' && !DJ_InquiryReview::missing($b) ? 'Ready for review' : $r['state'],
            'missingDetails' => DJ_InquiryReview::missing($b),
            'travelSettings' => DJ_InquiryReview::settings($config),
            'eventId' => $r['event_id'],
            'version' => (int)$r['version'],
            'createdAt' => $r['created_at'],
            'workflow' => $workflow
            ,'availability' => request_availability($b, $r['id'], $eventsForReview, $rows)
        ]);
    }
    json_response($results);
}

if ($method === 'POST' && preg_match('#^admin/requests/([a-f0-9-]+)/(approve|prepare-contract|reopen|withdraw|close|revise-quote|decline|response|request-information|details|travel-preview)$#', $path, $m)) {
    require_db();
    $admin = require_admin();
    if (!hash_equals((string)$admin['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) json_error('Refresh and try again.', 403);
    $id = $m[1];
    $action = $m[2];
    $reqs_table = DJ_Database::get_table_name('booking_requests');

    $row = DJ_Database::get_row("SELECT * FROM $reqs_table WHERE id = ?", [$id]);
    if (!$row) json_error('Request not found', 404);

    $b = json_decode($row['body'], true) ?: [];
    if (($b['type'] ?? '') === 'Private party' && ($b['quote']['catalogVersion'] ?? '') === '2026-11-private-v3') {
        $b['quote'] = synthesize_quote($b);
    }
    $active = in_array($row['state'], ['Pending', 'Ready for review', 'Awaiting information'], true) && empty($row['event_id']);
    if ((int)($input['version'] ?? 0) !== (int)$row['version']) json_error('This inquiry changed. Refresh the list.', 409);
    $actor = (string)($admin['user']['id'] ?? 'Admin');
    $approvedForContract = in_array($row['state'], ['Approved for contract', 'Preliminarily approved'], true) && empty($row['event_id']);
    $saveInquiry = function (array $body, string $state) use ($reqs_table, $id, $row): void {
        if (!DJ_Database::update($reqs_table, ['body' => json_encode($body, JSON_THROW_ON_ERROR), 'state' => $state, 'version' => (int)$row['version'] + 1], ['id' => $id, 'version' => $row['version']])) {
            json_error('This inquiry changed. Refresh the list.', 409);
        }
    };

    if ($action === 'travel-preview') {
        if (!$active) json_error('Only an open inquiry can be reviewed here.', 409);
        json_response(DJ_InquiryReview::travel($b, $input, DJ_InquiryReview::settings($config)));
    }

    if (in_array($action, ['reopen', 'withdraw', 'close', 'revise-quote'], true)) {
        if (!$approvedForContract && !in_array($action, ['revise-quote', 'close'], true) &&
            !($action === 'reopen' && in_array($row['state'], ['Declined', 'Withdrawn', 'Closed'], true) && empty($row['event_id']))) {
            json_error('This action requires an inquiry without a booking or contract.', 409);
        }
        if ($action === 'close' && !$active && !$approvedForContract) {
            json_error('Only an open or unbooked inquiry can be closed.', 409);
        }
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($action === 'close' && $reason === '') $reason = 'Closed before booking';
        if ($reason === '' || strlen($reason) > 1000) json_error('Enter a reason of up to 1,000 characters.', 422);
        if ($action === 'revise-quote') {
            $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($amount === false || !is_finite($amount) || $amount < 0 || $amount > 1000000 || round($amount, 2) !== $amount) {
                json_error('Enter a valid quote total with up to two decimal places.', 422);
            }
            $quote = $b['quote'] ?? synthesize_quote($b);
            $previous = (float)($quote['total'] ?? 0);
            $adjustment = round($amount - $previous, 2);
            if ($adjustment != 0) $quote['items'][] = ['name' => 'Quote adjustment', 'quantity' => 1, 'unitPrice' => $adjustment, 'total' => $adjustment];
            $quote['total'] = $amount;
            $b['quote'] = $quote;
            $reason = number_format($previous, 2) . ' → ' . number_format($amount, 2) . '. ' . $reason;
        }
        unset($b['informationRequest'], $b['travelReview'], $b['holdUntil']);
        $labels = ['reopen' => 'Reopened', 'withdraw' => 'Approval withdrawn', 'close' => 'Inquiry closed', 'revise-quote' => 'Quote revised'];
        $nextState = $action === 'close' ? 'Closed' : ($action === 'withdraw' ? 'Withdrawn' : (DJ_InquiryReview::missing($b) ? 'Pending' : 'Ready for review'));
        $saveInquiry(DJ_InquiryReview::audit($b, $labels[$action], $actor, $reason), $nextState);
        json_response(['message' => $labels[$action] . '.']);
    }

    if ($action === 'request-information' || $action === 'details') {
        if (!$active) json_error('Only an open inquiry can be updated here.', 409);
        if ($action === 'request-information') {
            $token = bin2hex(random_bytes(32));
            $b['informationRequest'] = ['tokenHash' => hash('sha256', $token), 'expiresAt' => time() + 7 * 86400];
            $state = 'Awaiting information';
            $b = DJ_InquiryReview::audit($b, 'Prepared information request', $actor);
        } else {
            $b = array_replace($b, DJ_InquiryReview::details(array_replace($b, $input)));
            unset($b['informationRequest'], $b['travelReview']);
            $state = DJ_InquiryReview::missing($b) ? 'Pending' : 'Ready for review';
            $b = DJ_InquiryReview::audit($b, 'Admin updated details', $actor);
        }
        $saveInquiry($b, $state);
        json_response(['token' => $token ?? null, 'message' => $action === 'request-information' ? 'Update link created.' : 'Inquiry details saved.']);
    }
    if ($action === 'approve') {
        if (!$active) json_error('This request has already been reviewed. Refresh the list.', 409);
        $missing = DJ_InquiryReview::missing($b);
        $travel = DJ_InquiryReview::travel($b, is_array($input['travel'] ?? null) ? $input['travel'] : [], DJ_InquiryReview::settings($config));
        if ($missing) json_error('Required details are missing: ' . implode(', ', $missing) . '. Request the missing information before approving.', 422);
        if ($travel['lodging'] === 'Decline') json_error('Use Decline request to record this lodging decision.', 422);
        $availability = request_availability($b, $id, DJ_Database::get_all_events(), DJ_Database::get_results("SELECT * FROM $reqs_table WHERE state IN ('Pending', 'Ready for review', 'Awaiting information', 'Approved for contract', 'Preliminarily approved')"));
        if ($availability['level'] !== 'available' && empty($input['acknowledgeReview'])) {
            json_error('Availability review is required before approving this date. Refresh and review the conflicts.', 409);
        }
        unset($b['informationRequest'], $b['holdUntil']);
        $b['travelReview'] = $travel;
        $saveInquiry(DJ_InquiryReview::audit($b, 'Request approved', $actor), 'Approved for contract');
        json_response(['message' => 'Request approved. Prepare the contract when you are ready. The date is not confirmed until the contract is signed and the retainer is paid.']);
    } elseif ($action === 'prepare-contract') {
        if (!$approvedForContract) json_error('Admin approval is required before preparing the contract.', 409);
        if (!empty($b['holdUntil']) && strtotime($b['holdUntil']) <= time()) json_error('The hold has expired. Reopen and review the inquiry.', 409);
        if (DJ_InquiryReview::missing($b)) json_error('Complete the venue and schedule before preparing a contract. Reopen the inquiry to edit details.', 422);
        $availability = request_availability($b, $id, DJ_Database::get_all_events(), DJ_Database::get_results("SELECT * FROM $reqs_table WHERE state IN ('Pending', 'Ready for review', 'Awaiting information', 'Approved for contract', 'Preliminarily approved')"));
        if ($availability['level'] !== 'available' && empty($input['acknowledgeReview'])) json_error('Review the current availability warnings first.', 409);
        $eventInput = [
            'name' => ($b['name'] ?? 'Client') . ' • ' . ($b['type'] ?? 'Event'),
            'type' => $b['type'] ?? 'Wedding',
            'date' => $b['date'] ?? '',
            'status' => 'Tentative',
            'venue' => $b['venue'] ?? '',
            'address' => $b['address'] ?? '',
            'startTime' => $b['startTime'] ?? '',
            'endTime' => $b['endTime'] ?? '',
            'client' => [
                'name' => $b['name'] ?? '',
                'email' => $b['email'] ?? '',
                'phone' => $b['phone'] ?? '',
                'organization' => $b['organization'] ?? ''
            ],
            'amount' => (float)($b['quote']['total'] ?? 1800),
            'subtotal' => (float)($b['quote']['total'] ?? 1800),
            'depositRequired' => (function () use ($b, $config) {
                $total = max(0, (float)($b['quote']['total'] ?? 1800));
                $brand = $config['brand'] ?? [];
                $flat = max(0, (float)($brand['standard_deposit'] ?? 250));
                $percent = round($total * max(0, (float)($brand['deposit_percent'] ?? 20)) / 100, 2);
                $mode = $brand['deposit_mode'] ?? 'higher';
                return $mode === 'percent' ? $percent : ($mode === 'flat' ? $flat : max($flat, $percent));
            })(),
            'notes' => 'Website intake booking: ' . ($b['notes'] ?? '')
        ];
        unset($b['holdUntil']);
        $b = DJ_InquiryReview::audit($b, 'Opened tentative booking for contract preparation', $actor);
        $pdo = DJ_Database::pdo();
        $pdo->beginTransaction();
        try {
        if (!DJ_Database::update($reqs_table, [
            'body' => json_encode($b, JSON_THROW_ON_ERROR),
            'state' => 'Approved',
            'version' => (int)$row['version'] + 1
        ], ['id' => $id, 'version' => $row['version']])) {
            $pdo->rollBack();
            json_error('This inquiry changed. Refresh the list.', 409);
        }
        $saved = DJ_Database::save_event($eventInput);
        if (empty($saved['id'])) {
            $pdo->rollBack();
            json_error($saved['error'] ?? 'Could not create the tentative event.', $saved['code'] ?? 422);
        }
        DJ_Database::update($reqs_table, ['event_id' => $saved['id']], ['id' => $id]);

        $workflows_table = DJ_Database::get_table_name('booking_workflows');
        DJ_Database::replace($workflows_table, [
            'event_id' => $saved['id'],
            'request_id' => $id,
            'approved_at' => DJ_Database::now()
        ]);

        $token = DJ_Auth::create_invitation($saved['id'], $saved['client']['email'], 'planner', $saved['client']['name']);
        $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        json_response([
            'eventId' => $saved['id'],
            'token' => $token,
            'message' => 'Tentative booking created for contract preparation.'
        ]);
    } elseif ($action === 'decline' || $action === 'response') {
        if (($action === 'decline' && !$active) || ($action === 'response' && $row['state'] !== 'Declined')) {
            json_error('This inquiry is no longer eligible for this action.', 409);
        }
        $reason = ($input['reason'] ?? '') === 'travel' ? 'travel' : 'unavailable';
        $subject = is_string($input['subject'] ?? null) ? trim($input['subject']) : '';
        $responseBody = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($subject === '' || strlen($subject) > 300 || preg_match('/[\r\n]/', $subject) || $responseBody === '' || strlen($responseBody) > 8000) {
            json_error('Enter a single-line subject and a response of up to 8,000 characters.', 422);
        }
        unset($b['informationRequest']);
        $b['declineResponse'] = ['reason' => $reason, 'to' => $b['email'] ?? $b['clientEmail'] ?? '', 'subject' => $subject,
            'body' => $responseBody, 'offerPartner' => !empty($input['offerPartner']), 'offerAlternateDate' => !empty($input['offerAlternateDate'])];
        $saveInquiry(DJ_InquiryReview::audit($b, $action === 'decline' ? 'Declined' : 'Decline response edited', $actor, $reason), 'Declined');
        json_response(['ok' => true, 'message' => $action === 'decline' ? 'Inquiry declined. Response draft saved.' : 'Response draft saved.']);
    }
}

// -------------------------------------------------------------
// 7. FOLLOW-UPS & CLOSE EVENT
// -------------------------------------------------------------

if ($path === 'admin/followups' && $method === 'GET') {
    require_db();
    require_admin();
    $drafts_table = DJ_Database::get_table_name('followup_drafts');
    $events_table = DJ_Database::get_table_name('events');
    $rows = DJ_Database::get_results(
        "SELECT d.*, e.body as event_body FROM $drafts_table d LEFT JOIN $events_table e ON e.id = d.event_id WHERE d.status = 'Needs review' ORDER BY d.created_at DESC"
    );
    $out = [];
    foreach ($rows as $r) {
        $draftBody = json_decode($r['body'], true) ?: [];
        $evBody = json_decode($r['event_body'] ?? '', true) ?: [];
        $out[] = [
            'id' => $r['id'],
            'eventId' => $r['event_id'],
            'eventName' => $evBody['name'] ?? ($draftBody['eventName'] ?? 'Event'),
            'kind' => $draftBody['kind'] ?? 'deposit',
            'status' => $r['status'],
            'subject' => $draftBody['subject'] ?? '',
            'message' => $draftBody['body'] ?? ($draftBody['message'] ?? ''),
            'body' => $draftBody['body'] ?? '',
            'createdAt' => $r['created_at'],
            'to' => $draftBody['to'] ?? '',
            'from' => $draftBody['from'] ?? 'admin@example.com'
        ];
    }
    json_response($out);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/followups$#', $path, $m)) {
    require_db();
    require_admin();
    $id = $m[1];
    $drafts_table = DJ_Database::get_table_name('followup_drafts');
    $settings_table = DJ_Database::get_table_name('followup_settings');

    $settingsRow = DJ_Database::get_row("SELECT body FROM $settings_table WHERE event_id = ?", [$id]);
    $settings = $settingsRow ? json_decode($settingsRow['body'], true) : [
        'enabled' => false,
        'kind' => 'auto',
        'afterDays' => 3,
        'repeatDays' => 5,
        'maxReminders' => 3,
        'details' => ''
    ];

    if ($method === 'PUT') {
        $settings = array_merge($settings, $input);
        DJ_Database::replace($settings_table, [
            'event_id' => $id,
            'body' => json_encode($settings)
        ]);
    }

    $draftRows = DJ_Database::get_results("SELECT * FROM $drafts_table WHERE event_id = ? ORDER BY created_at DESC", [$id]);
    $drafts = [];
    foreach ($draftRows as $dr) {
        $b = json_decode($dr['body'], true) ?: [];
        $drafts[] = array_merge($b, [
            'id' => $dr['id'],
            'status' => $dr['status'],
            'createdAt' => $dr['created_at']
        ]);
    }

    json_response([
        'settings' => $settings,
        'drafts' => $drafts,
        'closeouts' => array_reverse(DJ_Database::get_event($id, true)['_closeouts'] ?? [])
    ]);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/followups/([a-f0-9-]+)$#', $path, $m)) {
    require_db();
    require_admin();
    $id = $m[1];
    $draftId = $m[2];
    $drafts_table = DJ_Database::get_table_name('followup_drafts');

    $draft = DJ_Database::get_row("SELECT * FROM $drafts_table WHERE id = ? AND event_id = ?", [$draftId, $id]);
    if (!$draft) json_error('Draft not found', 404);

    $body = json_decode($draft['body'], true) ?: [];
    if (isset($input['subject'])) $body['subject'] = $input['subject'];
    if (isset($input['body'])) $body['body'] = $input['body'];
    $newStatus = $input['status'] ?? $draft['status'];

    DJ_Database::update($drafts_table, [
        'status' => $newStatus,
        'body' => json_encode($body),
        'handled_at' => DJ_Database::now()
    ], ['id' => $draftId]);

    json_response(['ok' => true]);
}

if (preg_match('#^admin/events/([a-f0-9-]+)/close$#', $path, $m)) {
    require_db();
    $session = require_admin();
    if ($method !== 'POST') json_error('Use POST to close an event.', 405);
    if (empty($session['csrf']) || !hash_equals($session['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_error('Session validation failed. Refresh and try again.', 403);
    }
    $id = $m[1];
    $status = $input['status'] ?? 'Completed';
    if (!in_array($status, ['Canceled', 'Archived', 'Completed'], true)) json_error('Choose a valid close-out status.', 422);
    $version = $input['version'] ?? null;
    if (!is_int($version) || $version < 1) json_error('Reload this booking before closing it.', 422);
    $reason = $input['reason'] ?? '';
    if (!is_string($reason) || mb_strlen($reason) > 1000) json_error('Enter a close-out note of up to 1,000 characters.', 422);

    $event = DJ_Database::get_event($id);
    if (!$event) json_error('Event not found', 404);
    $event['status'] = $status;
    $event['version'] = $version;
    $saved = DJ_RequestLifecycle::saveBooking($event, $id, [
        'status' => $status, 'reason' => trim($reason), 'at' => gmdate(DATE_ATOM),
    ]);
    if (isset($saved['error'])) json_error($saved['error'], $saved['code'] ?? 400);
    if (empty($saved['id'])) json_error('The saved booking could not be loaded. Refresh to verify its status.', 500);
    json_response(['event' => $saved, 'calendarSync' => DJ_GoogleCalendar::onEventSaved($saved)]);
}

// -------------------------------------------------------------
// 8. STRIPE PAYMENTS
// -------------------------------------------------------------

function get_stripe_data(string $eventId): array {
    global $config;
    $stripeCfg = $config['stripe'] ?? [];
    $enabled = !empty($stripeCfg['enabled']);
    $secKey = trim((string)($stripeCfg['secret_key'] ?? ''));

    $invoices_table = DJ_Database::get_table_name('stripe_invoices');
    $receipts_table = DJ_Database::get_table_name('stripe_receipts');

    $invoices = [];
    $rows = DJ_Database::get_results("SELECT * FROM $invoices_table WHERE event_id = ? ORDER BY created_at DESC", [$eventId]);
    foreach ($rows as $r) {
        $invoices[] = [
            'id' => $r['id'],
            'kind' => $r['kind'],
            'payer' => $r['payer'],
            'amount' => (int)$r['amount'],
            'status' => $r['status'],
            'url' => $r['url'],
            'number' => $r['number'],
            'error' => null,
            'reviewRequired' => false
        ];
    }

    $receipts = [];
    $rRows = DJ_Database::get_results(
        "SELECT r.* FROM $receipts_table r JOIN $invoices_table i ON i.id = r.invoice_id WHERE i.event_id = ?",
        [$eventId]
    );
    foreach ($rRows as $r) {
        $receipts[] = [
            'id' => $r['payment_id'],
            'invoiceId' => $r['invoice_id'],
            'amount' => (int)$r['amount'],
            'refunded' => (int)$r['refunded'],
            'disputed' => !empty($r['disputed']),
            'createdAt' => $r['created_at']
        ];
    }

    return [
        'configured' => $enabled && !empty($secKey),
        'publishableKey' => $stripeCfg['publishable_key'] ?? '',
        'invoices' => $invoices,
        'receipts' => $receipts
    ];
}

if (preg_match('#^(admin|portal)/events/([a-f0-9-]+)/stripe$#', $path, $m)) {
    require_db();
    $session = $m[1] === 'admin' ? require_admin() : require_auth();
    $id = $m[2];
    $event = DJ_Database::get_event($id);
    if (!$event) json_error('Event not found', 404);

    if ($method === 'GET') {
        if ($session['user']['role'] !== 'admin') {
            $access = DJ_ClientBooking::access($session['user'], $event);
            if ($access !== 'planner') json_error('Payment access required', 403);
            if (DJ_ClientBooking::step($event, $access)['stage'] === 'contract') {
                json_error('The retainer is available after your contract is signed.', 403);
            }
        }
        $data = get_stripe_data($id);
        $data['retainerCheckout'] = DJ_RetainerCheckout::available($config['stripe'] ?? []);
        $data['event'] = ['paid' => $event['paid'] ?? 0, 'depositReceived' => $event['depositReceived'] ?? 0];
        json_response($data);
    } elseif ($method === 'POST') {
        require_admin();
        $kind = $input['kind'] ?? 'retainer';
        $depositDue = (float)($event['depositRequired'] ?? 250);
        $amountDue = ($kind === 'retainer') ? max(0, $depositDue - ($event['depositReceived'] ?? 0)) : max(0, $event['amount'] - ($event['paid'] ?? 0));
        $amountCents = (int)round($amountDue * 100);

        $invId = DJ_Database::uuid();
        $invoices_table = DJ_Database::get_table_name('stripe_invoices');
        DJ_Database::insert($invoices_table, [
            'id' => $invId,
            'event_id' => $id,
            'kind' => $kind,
            'payer' => $event['client']['email'] ?? '',
            'amount' => $amountCents,
            'status' => 'open',
            'url' => '',
            'number' => 'inv_' . substr($invId, 0, 8),
            'body' => json_encode(['amount' => $amountCents, 'kind' => $kind]),
            'created_at' => DJ_Database::now()
        ]);

        json_response(get_stripe_data($id));
    }
}

if (preg_match('#^admin/events/([a-f0-9-]+)/stripe/([^/]+)/([^/]+)$#', $path, $m)) {
    require_db();
    require_admin();
    $id = $m[1];
    $invoiceId = $m[2];
    $action = $m[3];

    $invoices_table = DJ_Database::get_table_name('stripe_invoices');
    if ($action === 'void') {
        $row = DJ_Database::get_row("SELECT kind FROM $invoices_table WHERE id = ? AND event_id = ?", [$invoiceId, $id]);
        if (!$row) json_error('Invoice not found.', 404);
        if ($row['kind'] === 'retainer_checkout') json_error('Manage this Checkout payment in Stripe.', 409);
        DJ_Database::update($invoices_table, ['status' => 'void'], ['id' => $invoiceId, 'event_id' => $id]);
        json_response(['ok' => true]);
    }
    json_response(['ok' => true]);
}

// -------------------------------------------------------------
// 9. DEMO DATA RESET & SEED CONTROLS
// -------------------------------------------------------------

if ($path === 'admin/clear-staging-event-data' && $method === 'POST') {
    if (strtolower($_SERVER['HTTP_HOST'] ?? '') !== 'staging.music-matters.me') {
        json_error('This action is available only on Staging.', 404);
    }
    require_db();
    $session = require_admin();
    if (empty($session['csrf']) || !hash_equals($session['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        json_error('Session validation failed. Refresh and try again.', 403);
    }
    if (($input['confirm'] ?? false) !== true) {
        json_error('Confirm that you want to clear Staging event data.', 422);
    }
    DJ_Database::clear_staging_event_data();
    json_response(['ok' => true, 'message' => 'Staging event data cleared. Your setup and admin sign-in are ready to use.']);
}

if ($path === 'admin/clear-demo' && $method === 'POST') {
    require_db();
    require_admin();
    DJ_Database::clear_sample_data();
    json_response(['ok' => true, 'message' => 'Sample events and requests removed.']);
}

if ($path === 'admin/seed-demo' && $method === 'POST') {
    require_db();
    require_admin();
    DJ_Database::seed_initial_data(true);
    json_response(['ok' => true, 'message' => 'Sample events and requests are ready.']);
}

if ($path === 'admin/reset-desk' && $method === 'POST') {
    require_db();
    require_admin();

    $wipeTables = !empty($input['wipe_data']);
    if ($wipeTables) {
        DJ_Database::wipe_all_data();
    }

    $resetConfig = $config;
    $resetConfig['configured'] = false;
    $resetConfig['db']['name'] = '';
    $resetConfig['db']['user'] = '';
    $resetConfig['db']['pass'] = '';
    $saveRes = save_config_file($resetConfig);

    if (!$saveRes['ok']) {
        json_error($saveRes['error'] ?? 'Failed to reset config.php', 500);
    }

    setcookie('dj_desk_session', '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    json_response([
        'ok'      => true,
        'message' => 'DJ-Desk configuration reset. Redirecting to Setup Wizard...'
    ]);
}

// 404 Route Not Found

json_error("Route not found: $path", 404);
