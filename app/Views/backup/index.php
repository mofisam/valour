<?php
$size = fn(int $b) => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB';
?>
<div class="mb-6">
    <h1 class="flex items-center gap-2 font-display text-2xl font-bold"><?= icon('shield', 'h-6 w-6 text-sea') ?> Backup &amp; export</h1>
    <p class="mt-1 max-w-3xl text-sm text-muted">Keep a copy of your data safe, or take it into Excel. Only admins can see this page.</p>
</div>

<div class="grid gap-6 lg:grid-cols-2">
    <section class="card card-pad">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h2 class="panel-title">Database backup</h2>
                <p class="mt-1 text-sm text-muted">One file (.sql) with everything: customers, jobs, payments, expenses, prices, settings and staff accounts. Use it to restore the system after a computer problem or to move to another computer.</p>
            </div>
            <?= icon_chip('shield', 'green') ?>
        </div>
        <form method="post" action="<?= url('/backup/database') ?>" data-download class="mt-4">
            <?= csrf_field() ?>
            <button class="btn-primary" type="submit"><?= icon('download', 'h-4 w-4') ?> Download backup now</button>
        </form>
        <div class="alert-warning mt-4 text-xs">
            The backup contains staff password hashes and all customer details. Store it somewhere private, such as an encrypted flash drive, and never email it or share it publicly.
        </div>
        <details class="mt-4 text-sm">
            <summary class="cursor-pointer font-semibold">How to restore a backup</summary>
            <ol class="mt-2 list-decimal space-y-1 pl-5 text-muted">
                <li>Open phpMyAdmin (http://localhost/phpmyadmin on XAMPP) and select your database.</li>
                <li>Click <strong>Import</strong>, choose the .sql file and click <strong>Import</strong>. Existing tables are replaced by the ones in the file.</li>
                <li>Or from a command line: <code class="rounded bg-canvas2 px-1">mysql -u root -p <?= e(config('database.name')) ?> &lt; backup.sql</code></li>
            </ol>
        </details>
    </section>

    <section class="card card-pad">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h2 class="panel-title">Automatic daily backups</h2>
                <p class="mt-1 text-sm text-muted">Run <code class="rounded bg-canvas2 px-1">php bin/backup.php</code> on a schedule and backups are saved in <code class="rounded bg-canvas2 px-1">storage/backups</code> (the newest 14 are kept).</p>
            </div>
            <?= icon_chip('clock', 'brass') ?>
        </div>
        <details class="mt-3 text-sm">
            <summary class="cursor-pointer font-semibold">Set it up on Windows (XAMPP)</summary>
            <ol class="mt-2 list-decimal space-y-1 pl-5 text-muted">
                <li>Open <strong>Task Scheduler</strong> and choose <strong>Create Basic Task</strong>, set to run daily.</li>
                <li>Action: <strong>Start a program</strong>. Program: <code class="rounded bg-canvas2 px-1">C:\xampp\php\php.exe</code></li>
                <li>Arguments: <code class="rounded bg-canvas2 px-1">bin\backup.php</code> and set "Start in" to the project folder.</li>
            </ol>
        </details>
        <h3 class="mt-4 text-sm font-semibold">Saved on this computer</h3>
        <?php if (!$saved): ?>
            <p class="mt-1 text-sm text-muted">No scheduled backups yet.</p>
        <?php else: ?>
            <ul class="mt-2 divide-y divide-line text-sm">
                <?php foreach ($saved as $f): ?>
                    <li class="flex justify-between py-1.5"><span class="truncate"><?= e($f['name']) ?></span><span class="num shrink-0 text-muted"><?= e($size($f['size'])) ?> · <?= e(date('j M, g:i A', $f['time'])) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <p class="mt-2 text-xs text-muted">These files are in the project's <code>storage/backups</code> folder. Copy them to a flash drive or cloud storage now and then.</p>
        <?php endif; ?>
    </section>
</div>

<section class="card mt-6">
    <div class="px-5 pt-5">
        <h2 class="panel-title">Export to Excel (CSV)</h2>
        <p class="text-sm text-muted">Pick the dates, then download the data you need. CSV files open in Excel and Google Sheets.</p>
    </div>
    <form method="get" action="<?= url('/backup/export') ?>" id="export-form" data-download class="flex flex-wrap items-end gap-3 px-5 py-4">
        <div><label class="label" for="from">From</label><input class="input" type="date" id="from" name="from" value="<?= e($from) ?>"></div>
        <div><label class="label" for="to">To</label><input class="input" type="date" id="to" name="to" value="<?= e($to) ?>"></div>
        <p class="pb-2 text-xs text-muted">Dates apply to everything except Customers.</p>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Data</th><th>What it contains</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($datasets as $key => [$label, $desc, $dated]): ?>
                <tr>
                    <td class="font-medium"><?= e($label) ?></td>
                    <td class="text-muted"><?= e($desc) ?></td>
                    <td class="whitespace-nowrap text-right"><button class="btn-ghost btn-sm" type="submit" form="export-form" name="dataset" value="<?= e($key) ?>"><?= icon('download', 'h-4 w-4') ?> CSV</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($canZip): ?>
        <form method="get" action="<?= url('/backup/export-all') ?>" data-download class="flex flex-wrap items-end gap-3 border-t border-line p-5" id="zip-form">
            <input type="hidden" name="from" value="<?= e($from) ?>"><input type="hidden" name="to" value="<?= e($to) ?>">
            <button class="btn-primary" type="submit"><?= icon('download', 'h-4 w-4') ?> Download everything as one ZIP</button>
            <span class="text-xs text-muted">Uses the dates chosen above.</span>
        </form>
        <script>
            // keep the ZIP button's dates in step with the date boxes
            (function () {
                var f = document.getElementById('from'), t = document.getElementById('to'), z = document.getElementById('zip-form');
                function sync() { z.elements.from.value = f.value; z.elements.to.value = t.value; }
                f.addEventListener('change', sync); t.addEventListener('change', sync);
            })();
        </script>
    <?php endif; ?>
</section>
