<?php
declare(strict_types=1);

/**
 * Smart Building Management - Application Configuration
 */

define('APP_NAME', 'Smart Building Management');
define('APP_TAGLINE', 'Building Operations & Resident Portal');
define('APP_VERSION', '1.0.0');
define('DEFAULT_BUILDING_ID', 1);
define('CURRENCY_SYMBOL', 'BDT');
define('TIMEZONE', 'Asia/Dhaka');

define('ROOT_PATH', dirname(__DIR__));
define('UPLOAD_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'uploads');
define('UPLOAD_MAX_BYTES', 5 * 1024 * 1024); // 5 MB

date_default_timezone_set(TIMEZONE);

// Auto-detect BASE_URL relative to the web server document root or Apache Alias
if (!defined('BASE_URL')) {
    $appRoot = realpath(ROOT_PATH);
    $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;

    $baseUrl = '';
    if ($docRoot !== false && $appRoot !== false) {
        $docRootNorm = rtrim(str_replace('\\', '/', $docRoot), '/');
        $appRootNorm = rtrim(str_replace('\\', '/', $appRoot), '/');

        if (stripos($appRootNorm, $docRootNorm) === 0) {
            $relative = substr($appRootNorm, strlen($docRootNorm));
            $baseUrl = $relative === '' ? '' : '/' . trim($relative, '/');
        } elseif (!empty($_SERVER['SCRIPT_FILENAME']) && !empty($_SERVER['SCRIPT_NAME'])) {
            // Fallback for Apache Alias / symlinked directories
            $scriptFileNorm = str_replace('\\', '/', realpath($_SERVER['SCRIPT_FILENAME']) ?: '');
            if ($scriptFileNorm !== '' && stripos($scriptFileNorm, $appRootNorm) === 0) {
                $relScript = str_replace('\\', '/', substr($scriptFileNorm, strlen($appRootNorm)));
                $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
                if (str_ends_with($scriptName, $relScript)) {
                    $prefix = substr($scriptName, 0, strlen($scriptName) - strlen($relScript));
                    $baseUrl = rtrim($prefix, '/');
                }
            }
        }
    }
    define('BASE_URL', $baseUrl);
}
