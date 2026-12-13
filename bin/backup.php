<?php
declare(strict_types=1);

/**
 * Save a database backup into storage/backups/ and delete old ones.
 *
 *   php bin/backup.php            (keeps the newest 14 backups)
 *   php bin/backup.php --keep=30
 *
 * Schedule it daily (Windows: Task Scheduler running  C:\xampp\php\php.exe  C:\xampp\htdocs\...\bin\backup.php ;
 * Linux: a cron job). Copy the files to a flash drive or cloud storage now and then: a backup that lives only on
 * the same computer is lost if that computer is.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
spl_autoload_register(function (string $c): void {
    if (strncmp($c, 'App\\', 4) === 0) {
        $f = APP_PATH . '/' . str_replace('\\', '/', substr($c, 4)) . '.php';
        if (is_file($f)) require $f;
    }
});
require APP_PATH . '/Helpers/functions.php';
require_once APP_PATH . '/Helpers/constants.php';
date_default_timezone_set(config('app.timezone', 'Africa/Lagos'));

$keep = 14;
foreach ($argv as $a) {
    if (preg_match('/^--keep=(\d+)$/', $a, $m)) {
        $keep = max(1, (int) $m[1]);
    }
}

$dir = BASE_PATH . '/storage/backups';
if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(1);
}

$file = $dir . '/backup_' . date('Y-m-d_His') . '.sql';
$fh = fopen($file, 'wb');
\App\Services\BackupService::dump(function (string $chunk) use ($fh): void {
    fwrite($fh, $chunk);
});
fclose($fh);
echo 'Backup saved: ' . $file . ' (' . round(filesize($file) / 1024) . " KB)\n";

// Keep only the newest $keep backups
$all = glob($dir . '/backup_*.sql') ?: [];
rsort($all);
foreach (array_slice($all, $keep) as $old) {
    @unlink($old);
    echo 'Removed old backup: ' . basename($old) . "\n";
}
