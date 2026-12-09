<?php
/**
 * config.php — central settings for Omukambisi ISMS
 * XAMPP defaults: user "root" with empty password. Change here if different.
 */

// ---- Database credentials (XAMPP defaults) ----
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'omukambisi_isms');
define('DB_PORT', 3308); // Dedicated Omukambisi database instance (kept separate from other local apps)

// ---- Company identity (shown on headers & receipts) ----
define('APP_NAME', 'Omukambisi ISMS');
define('COMPANY_NAME', 'Omukambisi Logistics');
define('COMPANY_LOCATION', 'Bungoma Town');
define('COMPANY_TEL', 'Tel: 0724 109 344 / 0741 518 542');
define('COMPANY_ADDRESS', 'P.O. Box 1644-50200, Bungoma');
define('COMPANY_EMAIL', 'omukambisicbo@gmail.com');

// ---- Business rules ----
define('VAT_RATE', 0.16);        // 16% Kenyan VAT
define('CURRENCY', 'KES');

date_default_timezone_set('Africa/Nairobi');
