<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\{Database, Model};

/**
 * Database backup (pure PHP, so it works on XAMPP without mysqldump) and CSV exports for Excel.
 */
class BackupService extends Model
{
    protected static string $table = 'jobs';

    /* ---------------------------------------------------------------------------------
     * Full SQL backup: structure + data of every table and view. Restore by importing the file
     * (phpMyAdmin > Import, or: mysql -u root -p valour_empire < backup.sql).
     * $write receives chunks of SQL text so it can be streamed to the browser or a file.
     * ------------------------------------------------------------------------------- */
    public static function dump(callable $write): void
    {
        $db = Database::connection();
        $dbName = (string) config('database.name');

        $tables = [];
        $views = [];
        $res = $db->query('SHOW FULL TABLES');
        while ($row = $res->fetch_row()) {
            if (strtoupper((string) $row[1]) === 'VIEW') {
                $views[] = $row[0];
            } else {
                $tables[] = $row[0];
            }
        }
        $res->free();

        $write("-- " . company_name() . " database backup\n");
        $write("-- Database: {$dbName}\n-- Created: " . date('Y-m-d H:i:s') . "\n-- Restore by importing this file (phpMyAdmin > Import).\n\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

        foreach ($tables as $t) {
            $write("-- ----------------------------\n-- Table: {$t}\n-- ----------------------------\n");
            $write("DROP TABLE IF EXISTS `{$t}`;\n");
            $create = $db->query("SHOW CREATE TABLE `{$t}`")->fetch_row();
            $write($create[1] . ";\n\n");

            $rows = $db->query("SELECT * FROM `{$t}`", MYSQLI_USE_RESULT);   // streamed, so big tables do not exhaust memory
            $cols = null;
            $batch = [];
            while ($r = $rows->fetch_assoc()) {
                if ($cols === null) {
                    $cols = '`' . implode('`,`', array_keys($r)) . '`';
                }
                $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string) $v) . "'", array_values($r));
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= 200) {
                    $write("INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            $rows->free();
            if ($batch) {
                $write("INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            $write("\n");
        }

        foreach ($views as $v) {
            $write("-- View: {$v}\nDROP VIEW IF EXISTS `{$v}`;\n");
            $create = $db->query("SHOW CREATE VIEW `{$v}`")->fetch_row();
            $sql = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', (string) $create[1]);   // so it restores under any MySQL user
            $write($sql . ";\n\n");
        }

        $write("SET FOREIGN_KEY_CHECKS = 1;\n-- End of backup\n");
    }

    /* ---------------------------------------------------------------------------------
     * CSV exports
     * ------------------------------------------------------------------------------- */

    /** key => [label, description, usesDates] */
    public static function datasets(): array
    {
        return [
            'customers' => ['Customers',   'Names, phones, birthdays and what each has been billed, paid and still owes.', false],
            'jobs'      => ['Jobs',        'Every submitted job with customer, service, status, totals and balance.', true],
            'items'     => ['Job items',   'Each clothing line on each job: type, colour, length, quantity, price.', true],
            'payments'  => ['Payments',    'Every payment received: date, invoice, method, reference, amount.', true],
            'expenses'  => ['Expenses',    'Every expense: category, paid from cash or bank, amount, who recorded it.', true],
            'activity'  => ['Activity log', 'Who did what and when.', true],
        ];
    }

    /** @return array{0:array<int,string>,1:array<int,array<int,mixed>>} header row and data rows */
    public static function csvRows(string $dataset, string $from, string $to): array
    {
        switch ($dataset) {
            case 'customers':
                $rows = self::all("SELECT c.id, c.full_name, c.phone_number, c.email, c.address, c.birthday, c.notes, c.created_at,
                                          COALESCE(s.job_count,0) jobs, COALESCE(s.total_billed,0) billed, COALESCE(s.total_paid,0) paid,
                                          GREATEST(COALESCE(s.total_billed,0) - COALESCE(s.total_paid,0), 0) receivable
                                   FROM customers c LEFT JOIN customer_spending s ON s.customer_id = c.id
                                   WHERE c.deleted_at IS NULL ORDER BY c.full_name");
                return [['ID', 'Name', 'Phone', 'Email', 'Address', 'Birthday', 'Notes', 'Added', 'Jobs', 'Billed', 'Paid', 'Receivable'], array_map('array_values', $rows)];

            case 'jobs':
                $rows = self::all("SELECT j.invoice_number, j.job_date, c.full_name, c.phone_number, sv.name, j.status, j.payment_status, j.total_clothes, j.total_kg, j.duration_minutes,
                                          j.subtotal, j.discount_amount, j.total, j.amount_paid, (j.total - j.amount_paid) AS balance, u.name AS created_by, j.created_at
                                   FROM jobs j LEFT JOIN customers c ON c.id = j.customer_id LEFT JOIN services sv ON sv.id = j.service_id LEFT JOIN users u ON u.id = j.created_by
                                   WHERE j.deleted_at IS NULL AND j.is_draft = 0 AND j.job_date BETWEEN ? AND ? ORDER BY j.job_date, j.id", [$from, $to]);
                foreach ($rows as &$r) {
                    $r['status'] = job_label((string) $r['status']);
                }
                unset($r);
                return [['Invoice', 'Date', 'Customer', 'Phone', 'Service', 'Status', 'Payment', 'Pieces', 'Kg', 'Minutes', 'Subtotal', 'Discount', 'Total', 'Paid', 'Balance', 'Created by', 'Created'], array_map('array_values', $rows)];

            case 'items':
                $rows = self::all("SELECT j.invoice_number, j.job_date, c.full_name, COALESCE(ct.display_name, ct.name) AS item, ji.color, ji.length, ji.quantity, ji.price_per_unit, ji.amount
                                   FROM job_items ji JOIN jobs j ON j.id = ji.job_id LEFT JOIN customers c ON c.id = j.customer_id LEFT JOIN clothing_types ct ON ct.id = ji.clothing_type_id
                                   WHERE j.deleted_at IS NULL AND j.is_draft = 0 AND j.job_date BETWEEN ? AND ? ORDER BY j.job_date, j.id, ji.id", [$from, $to]);
                return [['Invoice', 'Date', 'Customer', 'Item', 'Colour', 'Length', 'Qty', 'Price each', 'Amount'], array_map('array_values', $rows)];

            case 'payments':
                $rows = self::all("SELECT p.paid_at, j.invoice_number, c.full_name, p.method, p.reference, p.amount, u.name
                                   FROM payments p JOIN jobs j ON j.id = p.job_id LEFT JOIN customers c ON c.id = j.customer_id LEFT JOIN users u ON u.id = p.received_by
                                   WHERE DATE(p.paid_at) BETWEEN ? AND ? ORDER BY p.paid_at", [$from, $to]);
                return [['Paid at', 'Invoice', 'Customer', 'Method', 'Reference', 'Amount', 'Received by'], array_map('array_values', $rows)];

            case 'expenses':
                $rows = self::all("SELECT e.expense_date, COALESCE(c.name,'Uncategorised') AS category, IF(c.is_direct_cost = 1, 'Direct cost', 'Operating') AS kind, e.paid_from, e.description, e.amount, u.name
                                   FROM expenses e LEFT JOIN expense_categories c ON c.id = e.category_id LEFT JOIN users u ON u.id = e.created_by
                                   WHERE e.expense_date BETWEEN ? AND ? ORDER BY e.expense_date, e.id", [$from, $to]);
                return [['Date', 'Category', 'Type', 'Paid from', 'Description', 'Amount', 'Recorded by'], array_map('array_values', $rows)];

            case 'activity':
                $rows = self::all("SELECT l.created_at, u.name, l.action, l.details, l.ip_address
                                   FROM activity_logs l LEFT JOIN users u ON u.id = l.user_id WHERE DATE(l.created_at) BETWEEN ? AND ? ORDER BY l.id", [$from, $to]);
                return [['When', 'Who', 'Action', 'Details', 'IP address'], array_map('array_values', $rows)];
        }
        throw new \InvalidArgumentException('Unknown export.');
    }

    /** Write a dataset as CSV (UTF-8 with BOM so Excel shows ₦ and accents correctly) to an open stream. */
    public static function writeCsv($stream, string $dataset, string $from, string $to): void
    {
        [$header, $rows] = self::csvRows($dataset, $from, $to);
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $header);
        foreach ($rows as $r) {
            fputcsv($stream, array_map(fn($v) => is_string($v) ? self::neutralise($v) : $v, $r));
        }
    }

    /** Stops spreadsheet "formula injection": a text value starting with = + - @ is prefixed so Excel treats it as text. */
    private static function neutralise(string $v): string
    {
        return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) ? "'" . $v : $v;
    }
}
