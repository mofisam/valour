<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Models\ActivityLog;
use App\Services\BackupService;

/** Admin-only: download a database backup or export data to CSV/Excel. */
class BackupController extends Controller
{
    public function index(): void
    {
        $this->view('backup/index', [
            'title'    => 'Backup & export',
            'datasets' => BackupService::datasets(),
            'canZip'   => class_exists(\ZipArchive::class),
            'from'     => date('Y-01-01'),
            'to'       => date('Y-m-d'),
            'saved'    => $this->savedBackups(),
        ]);
    }

    /** Full database backup as a .sql file, streamed to the browser. */
    public function database(): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $name = 'backup_' . preg_replace('/[^a-z0-9]+/i', '-', strtolower(company_name())) . '_' . date('Y-m-d_His') . '.sql';

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: no-store');

        BackupService::dump(function (string $chunk): void {
            echo $chunk;
            flush();
        });
        ActivityLog::log('backup.downloaded', 'settings', null, "Database backup downloaded ($name)");
        exit;
    }

    /** One dataset as CSV. */
    public function export(): void
    {
        $dataset = (string) $this->request->input('dataset', '');
        if (!isset(BackupService::datasets()[$dataset])) {
            abort(404);
        }
        [$from, $to] = $this->range();

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $dataset . '_' . $from . '_to_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        BackupService::writeCsv($out, $dataset, $from, $to);
        fclose($out);
        ActivityLog::log('export.downloaded', 'settings', null, BackupService::datasets()[$dataset][0] . " exported ($from to $to)");
        exit;
    }

    /** Every dataset as CSV files inside one ZIP. */
    public function exportAll(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->flash('error', 'ZIP is not available on this server. Download the files one at a time instead.');
            $this->redirect('/backup');
        }
        [$from, $to] = $this->range();
        $tmp = tempnam(sys_get_temp_dir(), 've_zip_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach (array_keys(BackupService::datasets()) as $key) {
            $mem = fopen('php://temp', 'w+');
            BackupService::writeCsv($mem, $key, $from, $to);
            rewind($mem);
            $zip->addFromString($key . '.csv', (string) stream_get_contents($mem));
            fclose($mem);
        }
        $zip->close();

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="data-export_' . $from . '_to_' . $to . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        ActivityLog::log('export.downloaded', 'settings', null, "All data exported as ZIP ($from to $to)");
        exit;
    }

    private function range(): array
    {
        $valid = fn($d) => is_string($d) && \DateTime::createFromFormat('Y-m-d', $d) !== false;
        $from = $this->request->input('from');
        $to = $this->request->input('to');
        $from = $valid($from) ? $from : date('Y-01-01');
        $to = $valid($to) ? $to : date('Y-m-d');
        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /** Backups created by the scheduled script (bin/backup.php), newest first. */
    private function savedBackups(): array
    {
        $files = glob(BASE_PATH . '/storage/backups/*.sql') ?: [];
        rsort($files);
        return array_map(fn($f) => ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)], array_slice($files, 0, 10));
    }
}
