<?php
/** Create the first administrator from a local terminal only. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Run this tool from a local terminal.\n");
}

require_once __DIR__ . '/../../config/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
$conn->set_charset('utf8mb4');

$count = (int)$conn->query('SELECT COUNT(*) AS total FROM users')->fetch_assoc()['total'];
if ($count !== 0) {
    fwrite(STDERR, "An account already exists. No changes were made.\n");
    exit(1);
}

$name = trim((string)readline('Your full name: '));
$username = trim((string)readline('Choose a username: '));
$password = (string)readline('Choose a password (12+ characters): ');
$confirmation = (string)readline('Type the password again: ');

if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
    fwrite(STDERR, "Enter a name and a username of 3–50 letters, numbers, dots, underscores, or hyphens.\n");
    exit(1);
}
if (strlen($password) < 12 || !hash_equals($password, $confirmation)) {
    fwrite(STDERR, "Passwords must match and contain at least 12 characters. No account was created.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $conn->prepare("INSERT INTO users (full_name, username, password_hash, role, status) VALUES (?, ?, ?, 'admin', 'active')");
$stmt->bind_param('sss', $name, $username, $hash);
$stmt->execute();
fwrite(STDOUT, "First administrator created. Sign in at http://localhost/omukambisi/login.php.\n");
