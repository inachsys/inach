<?php
// Reset an account's password: php bin/resetpw.php admin   (asks for the new password without showing it)
$login = $argv[1] ?? 'admin';
$config = require dirname(__DIR__) . '/config.php';
$pdo = new PDO($config['db']['dsn'], $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$st = $pdo->prepare('SELECT login, global_role FROM users WHERE login = ?'); $st->execute([$login]);
$u = $st->fetch(PDO::FETCH_ASSOC);
if (!$u) { exit("No account called '$login'.\n"); }
echo "New password for $login: "; system('stty -echo'); $p1 = trim((string) fgets(STDIN)); system('stty echo'); echo "\n";
echo "Type it again: "; system('stty -echo'); $p2 = trim((string) fgets(STDIN)); system('stty echo'); echo "\n";
if ($p1 !== $p2) { exit("The two passwords don't match. Nothing changed.\n"); }
if (strlen($p1) < 8) { exit("Use at least 8 characters. Nothing changed.\n"); }
$pdo->prepare('UPDATE users SET password_hash = ? WHERE login = ?')->execute([password_hash($p1, PASSWORD_DEFAULT), $login]);
echo "Password changed for $login (role {$u['global_role']}). Log in at /login.html\n";
