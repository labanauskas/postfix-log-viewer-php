<?php
declare(strict_types=1);

/*
 * Long-running loop:
 *  - sends daily / weekly / monthly reports when due
 *  - once an hour: indexes yesterday (so weekly/monthly reports keep data after the log is rotated)
 *    and purges old cache
 */

require __DIR__ . '/../src/bootstrap.php';

fwrite(STDOUT, date('c') . " scheduler started\n");
$lastPurge = 0;

while (true) {
    try {
        run_due_report();
        if (time() - $lastPurge > 3600) {
            $s = settings();
            ensure_day(date('Y-m-d', strtotime('yesterday')));
            purge_old_data(max((int)$s['retention_days'], report_retention_needed($s)));
            $lastPurge = time();
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('c') . ' scheduler error: ' . $e->getMessage() . "\n");
    }
    sleep(30);
}
