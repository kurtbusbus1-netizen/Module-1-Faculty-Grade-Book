<?php
declare(strict_types=1);

define('APP_NAME', 'Grade Book');
define('SCHOOL_NAME', 'Student Information System');
define('APP_TIMEZONE', 'Asia/Manila');
define('DEMO_MODE', true);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3407');
define('DB_NAME', 'gradebook_v2');
define('DB_USER', 'root');
define('DB_PASS', '');

define('LOG_FILE', __DIR__ . '/logs/app.log');
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_MINUTES', 15);

date_default_timezone_set(APP_TIMEZONE);
