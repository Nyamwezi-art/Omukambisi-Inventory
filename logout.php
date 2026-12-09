<?php
/**
 * logout.php — destroys the session and returns to the login page.
 */
require_once __DIR__ . '/includes/auth.php';

$_SESSION = [];
session_destroy();

header('Location: login.php');
exit;
