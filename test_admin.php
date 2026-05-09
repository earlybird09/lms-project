<?php
require_once 'includes/db.php';

$user = db_fetch_one($conn, "SELECT * FROM users WHERE email=? AND role='admin'", "s", ['admin@lms.com']);
if ($user) {
    echo "Admin user found: " . $user['name'] . " - " . $user['email'] . "\n";
    echo "Password hash: " . $user['password'] . "\n";
    echo "Verify 'password': " . (password_verify('password', $user['password']) ? 'YES' : 'NO') . "\n";
} else {
    echo "Admin user not found.\n";
}
?>