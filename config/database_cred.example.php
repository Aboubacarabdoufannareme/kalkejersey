<?php

// Template for production database credentials.
//
// Copy this file to config/database_cred.php and fill in the real
// values assigned by your hosting provider. NEVER commit
// database_cred.php — it is excluded by .gitignore (config/*_cred.php)
// and denied over HTTP by config/.htaccess.
//
// Resolution order in app/config/database.php:
//   1. DB_HOST / DB_NAME / DB_USER / DB_PASS environment variables
//   2. The entries below
//   3. Local XAMPP defaults (local development only — never used
//      when APP_ENV=production)

return [
    'host' => 'localhost',
    'name' => 'ecommerce_2026A_fannareme_abdou',
    'user' => 'fannareme.abdou',
    'pass' => 'fa88903305',
];
