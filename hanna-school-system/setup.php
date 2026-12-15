<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
require __DIR__ . '/database.php';
start_app_session();

$message = '';
$finished = false;
try {
    $pdo = database();
    $finished = (int) $pdo->query('SELECT COUNT(*) FROM staff_users')->fetchColumn() > 0;
} catch (Throwable $error) {
    error_log('Hanna SRS setup check failed: ' . $error->getMessage());
    $message = 'Database connection failed. Check database.php.local and import schema.sql.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$finished && $message === '') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $message = 'Your session expired. Reload this page and try again.';
    } else {
        $name = trim((string) ($_POST['name'] ?? ''));
        $username = strtolower(trim((string) ($_POST['username'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $role = (string) ($_POST['role'] ?? 'registrar');
        if ($name === '' || strlen($name) > 120 || !preg_match('/^[a-z0-9._-]{3,40}$/', $username)
            || mb_strlen($password) < 12 || strlen($password) > 72
            || !in_array($role, ['director', 'manager', 'registrar'], true)) {
            $message = 'Enter a name, a valid username, and a password of 12–72 bytes with at least 12 characters.';
        } else {
            try {
                $statement = $pdo->prepare(
                    'INSERT INTO staff_users (username, password_hash, full_name, role)
                     VALUES (:username, :password_hash, :full_name, :role)'
                );
                $statement->execute([
                    'username' => $username,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'full_name' => $name,
                    'role' => $role,
                ]);
                $finished = true;
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            } catch (Throwable $error) {
                error_log('Hanna SRS account setup failed: ' . $error->getMessage());
                $message = 'Could not create the account. Check the database and try a different username.';
            }
        }
    }
}
?><!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Initial setup · Hanna SRS</title>
<style>
body{margin:0;background:#f1f4fa;color:#14213d;font:16px/1.5 system-ui,sans-serif;display:grid;min-height:100vh;place-items:center}.card{width:min(440px,calc(100% - 40px));background:white;border:1px solid #dbe3f2;border-radius:18px;padding:28px;box-shadow:0 18px 50px #14213d12}h1{font-size:24px;margin:0 0 8px}p{color:#5b6785}label{display:block;font-weight:700;font-size:14px;margin:14px 0 5px}input,select{width:100%;padding:11px 12px;border:1px solid #ccd6e8;border-radius:9px;font:inherit;box-sizing:border-box}button{margin-top:20px;padding:12px 18px;border:0;border-radius:9px;background:#1e4fb0;color:white;font:700 15px system-ui;cursor:pointer}.error{color:#a12727;background:#fff0f0;padding:10px;border-radius:8px}.ok{color:#14633a;background:#e8f7ed;padding:12px;border-radius:8px}
</style><link rel="stylesheet" href="school-theme.css"><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;700&display=swap" rel="stylesheet"></head>
<body><main class="card"><h1>Hanna SRS · First-time setup</h1>
<?php if ($finished): ?>
<p class="ok">The first staff account is ready. Initial setup is now locked.</p><a href="admin.php">Open the staff sign-in page</a>
<?php else: ?>
<p>Create the first director, manager, or registrar account. Use a unique password with at least 12 characters.</p>
<?php if ($message !== ''): ?><p class="error"><?= escape_html($message) ?></p><?php endif; ?>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
<label for="name">Staff name</label><input id="name" name="name" required maxlength="120">
<label for="username">Username</label><input id="username" name="username" required minlength="3" maxlength="40" pattern="[a-zA-Z0-9._-]+">
<label for="role">Role</label><select id="role" name="role"><option value="director">Director</option><option value="manager">Manager</option><option value="registrar">Registrar</option></select>
<label for="password">Password</label><input id="password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
<button type="submit">Create first account</button></form>
<?php endif; ?></main></body></html>
