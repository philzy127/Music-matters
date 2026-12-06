<?php
// Verifies login throttle, legacy-hash upgrade, and one-time recovery file. Usage: php tests/auth-hardening.php
declare(strict_types=1);
$root = __DIR__ . '/../public_html/dj-desk';
require $root . '/api/Auth.php';
$dbfile = tempnam(sys_get_temp_dir(), 'djauth');
DJ_Database::init(['configured' => true, 'db' => ['driver' => 'sqlite', 'path' => $dbfile, 'prefix' => 'dj_']]);
DJ_Database::create_tables();
$users = DJ_Database::get_table_name('users');
DJ_Database::insert($users, ['id' => 'u1', 'email' => 'a@x.test', 'password' => 'salt:' . hash_pbkdf2('sha256', 'correct horse battery', 'salt', 10000, 64), 'role' => 'admin']);
function fails(callable $fn, int $code): bool { try { $fn(); } catch (Throwable $e) { return $e->getCode() === $code; } return false; }
function check(bool $ok, string $label): void { if (!$ok) { fwrite(STDERR, "FAIL: $label\n"); exit(1); } }

DJ_Auth::login('a@x.test', 'correct horse battery');
$stored = DJ_Database::get_row("SELECT password FROM $users WHERE id='u1'")['password'];
check(strpos($stored, ':') === false && password_verify('correct horse battery', $stored), 'legacy hash upgraded');
for ($i = 0; $i < 8; $i++) check(fails(fn() => DJ_Auth::login('a@x.test', 'wrong'), 401), 'wrong password 401');
check(fails(fn() => DJ_Auth::login('a@x.test', 'correct horse battery'), 429), 'locked after 8 failures');

$rec = $root . '/data/recovery.txt';
file_put_contents($rec, hash('sha256', 'my recovery phrase'));
DJ_Database::query('DELETE FROM ' . DJ_Database::get_table_name('login_attempts'));
check(fails(fn() => DJ_Auth::login('a@x.test', 'not the phrase'), 401) && is_file($rec), 'bad phrase rejected, file kept');
check(!empty(DJ_Auth::login('a@x.test', 'my recovery phrase')['csrf']), 'recovery login works');
check(!is_file($rec), 'recovery file consumed');
check(fails(fn() => DJ_Auth::login('a@x.test', 'my recovery phrase'), 401), 'recovery is one-time');
unlink($dbfile);
echo "Auth hardening checks passed\n";
