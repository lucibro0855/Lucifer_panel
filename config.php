<?php
declare(strict_types=1);
define('APP_NAME', 'MultiBot SaaS');
define('BASE_URL', ''); 
define('APP_KEY', 'b38de29885197ddf787fd4d405c12d40a730c963390ac9b774de6ab4be3ae740');
define('STORAGE_DIR', __DIR__ . '/storage');
define('UPLOAD_DIR', __DIR__ . '/uploads');
define('DEFAULT_PLANS', [
  'day1' => ['name'=>'1 Day', 'price'=>99, 'days'=>1],
  'day7' => ['name'=>'7 Days', 'price'=>299, 'days'=>7],
  'day15'=> ['name'=>'15 Days','price'=>549,'days'=>15],
  'month'=> ['name'=>'1 Month','price'=>899,'days'=>30],
]);
date_default_timezone_set('Asia/Kolkata');
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ini_set('session.cookie_secure', '1');
    session_start();
}
require_once __DIR__.'/lib.php';