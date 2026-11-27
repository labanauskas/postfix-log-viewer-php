<?php
declare(strict_types=1);

function rep_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalize_reason(string $s): string
{
    $s = preg_replace('/<[^<>\s]+@[^<>\s]+>/', '<addr>', $s);
    $s = preg_replace('/[\w.+-]+@[\w.-]+\.\w+/', '<addr>', (string)$s);
    $s = preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '<ip>', (string)$s);
    $s = preg_replace('/\b[0-9A-F]{9,}\b/', '<id>', (string)$s);
    return trim(mb_substr((string)$s, 0, 160));
}

const REPORT_KINDS = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'];

/** Every date from $from to $to (inclusive), Y-m-d. */
function date_range(string $from, string $to): array
{
    $out = [];
    for ($t = strtotime($from . ' 12:00:00'), $end = strtotime($to . ' 12:00:00'); $t <= $end; $t = strtotime('+1 day', $t)) {
        $out[] = date('Y-m-d', $t);
    }
    return $out;
}

/**
 * Period covered by a report of $kind, given a reference date:
 *  daily   - that day
 *  weekly  - the 7 days ending on $ref
 *  monthly - the calendar month of $ref (up to yesterday if it is the current month)
 */
function report_period(string $kind, string $ref): array
{
    if ($kind === 'weekly') {
        return [date('Y-m-d', strtotime($ref . ' -6 days')), $ref];
    }
    if ($kind === 'monthly') {
        $from = date('Y-m-01', strtotime($ref));
        $to = date('Y-m-t', strtotime($ref));
        $yesterday = date('Y-m-d', strtotime('yesterday'));
        if ($to > $yesterday) {
            $to = max($from, min($ref, $yesterday));
        }
        return [$from, $to];
    }
    return [$ref, $ref];
}

function period_label(string $from, string $to): string
{
    return $from === $to ? $from : $from . ' – ' . $to;
}

function range_stats(string $from, string $to): array
{
    $st = db()->prepare('SELECT status, COUNT(*) AS c FROM messages WHERE date BETWEEN ? AND ? GROUP BY status');
    $st->execute([$from, $to]);
    $out = array_fill_keys(array_keys(STATUS_LABELS), 0);
    $total = 0;
    foreach ($st as $r) {
        $out[$r['status']] = (int)$r['c'];
        $total += (int)$r['c'];
    }
    $out['total'] = $total;
    return $out;
}

function report_data(string $from, string $to, int $maxItems): array
{
    $pdo = db();
    $q = static function (string $sql, array $p) use ($pdo): array {
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    };
    $r2 = [$from, $to];

    $stats = range_stats($from, $to);

    $rc = $q("SELECT status, COUNT(*) c FROM recipients WHERE date BETWEEN ? AND ? GROUP BY status", $r2);
    $rcpt = ['sent' => 0, 'deferred' => 0, 'bounced' => 0, 'other' => 0];
    foreach ($rc as $r) {
        isset($rcpt[$r['status']]) ? $rcpt[$r['status']] += (int)$r['c'] : $rcpt['other'] += (int)$r['c'];
    }
    $attempted = $rcpt['sent'] + $rcpt['deferred'] + $rcpt['bounced'];
    $rate = $attempted > 0 ? round($rcpt['sent'] * 100 / $attempted, 1) : null;

    $senders = $q("SELECT sender, COUNT(*) c FROM messages WHERE date BETWEEN ? AND ? AND kind = 'msg' AND sender <> ''
        GROUP BY sender ORDER BY c DESC LIMIT 10", $r2);

    $domains = $q("SELECT domain, COUNT(*) total, SUM(status = 'sent') sent, SUM(status = 'deferred') deferred,
        SUM(status = 'bounced') bounced FROM recipients WHERE date BETWEEN ? AND ? AND domain <> ''
        GROUP BY domain ORDER BY total DESC LIMIT 10", $r2);

    $reasons = [];
    $rows = array_merge(
        $q("SELECT status, reason FROM recipients WHERE date BETWEEN ? AND ? AND status <> 'sent' AND reason <> ''", $r2),
        $q("SELECT status, reason FROM messages WHERE date BETWEEN ? AND ? AND kind = 'event' AND reason <> ''", $r2)
    );
    foreach ($rows as $r) {
        $k = $r['status'] . '|' . normalize_reason((string)$r['reason']);
        $reasons[$k] = ($reasons[$k] ?? 0) + 1;
    }
    arsort($reasons);
    $topReasons = [];
    foreach (array_slice($reasons, 0, 10, true) as $k => $n) {
        [$status, $text] = explode('|', $k, 2);
        $topReasons[] = ['status' => $status, 'reason' => $text, 'count' => $n];
    }

    $problems = $q("SELECT date, ts, id, status, sender, rcpt, rcpt_count, reason FROM messages
        WHERE date BETWEEN ? AND ? AND status IN ('bounced','rejected','error','deferred')
        ORDER BY CASE status WHEN 'bounced' THEN 0 WHEN 'rejected' THEN 1 WHEN 'deferred' THEN 2 ELSE 3 END, date, ts
        LIMIT " . max(0, $maxItems), $r2);
    $problemTotal = $stats['bounced'] + $stats['rejected'] + $stats['error'] + $stats['deferred'];

    // per-day breakdown (weekly / monthly)
    $days = [];
    if ($from !== $to) {
        foreach (date_range($from, $to) as $d) {
            $days[$d] = ['total' => 0, 'sent' => 0, 'deferred' => 0, 'failed' => 0, 'indexed' => false];
        }
        foreach ($q("SELECT date, status, COUNT(*) c FROM messages WHERE date BETWEEN ? AND ? GROUP BY date, status", $r2) as $r) {
            $d =& $days[$r['date']];
            $c = (int)$r['c'];
            $d['total'] += $c;
            if ($r['status'] === 'sent') {
                $d['sent'] += $c;
            } elseif ($r['status'] === 'deferred') {
                $d['deferred'] += $c;
            } elseif (in_array($r['status'], ['bounced', 'rejected', 'error'], true)) {
                $d['failed'] += $c;
            }
            unset($d);
        }
        foreach ($q("SELECT date, lines FROM day_index WHERE date BETWEEN ? AND ?", $r2) as $r) {
            $days[$r['date']]['indexed'] = (int)$r['lines'] > 0;
        }
    }

    $hourly = $from === $to ? hour_stats($from) : [];

    return compact('stats', 'rcpt', 'rate', 'senders', 'domains', 'topReasons', 'problems', 'problemTotal', 'days', 'hourly');
}

function build_report(string $kind, string $from, string $to, array $s): array
{
    $maxItems = (int)$s['report_max_items'];
    $withDetails = $s['report_details'] === '1' && $maxItems > 0;
    $d = report_data($from, $to, $withDetails ? $maxItems : 0);
    $host = app_hostname();
    $st = $d['stats'];
    $kindLabel = REPORT_KINDS[$kind] ?? 'Daily';
    $label = period_label($from, $to);
    $multi = $from !== $to;

    $tpl = (string)$s['report_subject'];
    if ($kind !== 'daily' && strpos($tpl, '{period}') === false) {
        $tpl = '{period}: ' . $tpl;
    }
    $subject = str_replace(['{date}', '{host}', '{period}'], [$label, $host, $kindLabel], $tpl);

    $sum = [
        ['Total log entries', $st['total'], '#1C1917'],
        ['Delivered', $st['sent'], '#16A34A'],
        ['Deferred', $st['deferred'], '#D97706'],
        ['Bounced', $st['bounced'], '#DC2626'],
        ['Rejected', $st['rejected'], '#DC2626'],
        ['Errors', $st['error'], '#DC2626'],
        ['Warnings', $st['warning'], '#D97706'],
        ['Queued / other', $st['queued'] + $st['other'], '#6366F1'],
    ];
    $tiles = $sum;
    $tiles[] = ['Recipient success rate', $d['rate'] === null ? null : $d['rate'] . '%', '#1C1917'];

    $th = 'style="text-align:left;padding:6px 10px;font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#78716C;border-bottom:1px solid #E7E5E4;"';
    $td = 'style="padding:6px 10px;font-size:13px;border-bottom:1px solid #F5F5F4;vertical-align:top;"';
    $h2 = 'style="font-size:15px;margin:26px 0 8px;color:#1C1917;"';

    $title = $kind === 'daily' ? 'Mail delivery report' : $kindLabel . ' mail delivery report';
    $h = '<div style="font-family:Arial,Helvetica,sans-serif;color:#1C1917;max-width:760px;margin:0 auto;padding:20px;">';
    $h .= '<h1 style="font-size:20px;margin:0 0 4px;">' . rep_h($title) . '</h1>';
    $h .= '<div style="font-size:13px;color:#78716C;">' . rep_h($label) . ' &middot; ' . rep_h($host) . '</div>';

    $h .= '<table style="width:100%;border-collapse:collapse;margin-top:18px;">';
    foreach (array_chunk($tiles, 3) as $row) {
        $h .= '<tr>';
        foreach ($row as [$tlabel, $val, $color]) {
            $shown = $val === null ? '&ndash;' : (is_int($val) ? number_format($val) : rep_h((string)$val));
            $h .= '<td style="width:33%;padding:12px;border:1px solid #E7E5E4;"><div style="font-size:11px;color:#78716C;">' . rep_h($tlabel)
                . '</div><div style="font-size:22px;font-weight:bold;color:' . $color . ';">' . $shown . '</div></td>';
        }
        $h .= '</tr>';
    }
    $h .= '</table>';

    [$chartHtml, $images] = $s['report_charts'] === '1' && charts_available()
        ? report_charts_html($d, $multi, $h2)
        : ['', []];
    $h .= $chartHtml;

    $t = "$title - $label - $host\n\n";
    foreach ($sum as [$tlabel, $val]) {
        $t .= str_pad($tlabel . ':', 24) . $val . "\n";
    }
    $t .= str_pad('Recipient success rate:', 24) . ($d['rate'] === null ? 'n/a' : $d['rate'] . '%') . "\n";

    if ($multi && $d['days']) {
        $max = max(1, max(array_column($d['days'], 'total')));
        $missing = count(array_filter($d['days'], static fn($x) => !$x['indexed']));
        $h .= "<h2 $h2>Per day</h2><table style=\"width:100%;border-collapse:collapse;\"><tr><th $th>Date</th><th $th>Total</th>"
            . "<th $th>Delivered</th><th $th>Deferred</th><th $th>Failed</th><th $th style=\"width:30%\">Volume</th></tr>";
        $t .= "\nPer day (total / delivered / deferred / failed)\n";
        foreach ($d['days'] as $day => $x) {
            $wd = date('D', strtotime($day));
            $pct = (int)round($x['total'] * 100 / $max);
            $bar = $x['total'] > 0
                ? '<div style="background:#6366F1;height:10px;width:' . max(1, $pct) . '%;border-radius:2px;"></div>'
                : '';
            $fail = $x['failed'] > 0 ? '<b style="color:#DC2626;">' . $x['failed'] . '</b>' : '0';
            $dateCell = rep_h($day) . ' <span style="color:#A8A29E;">' . $wd . '</span>'
                . ($x['indexed'] ? '' : ' <span style="color:#D97706;">(no log data)</span>');
            $h .= "<tr><td $td>$dateCell</td><td $td>" . number_format($x['total']) . "</td><td $td>" . number_format($x['sent'])
                . "</td><td $td>" . number_format($x['deferred']) . "</td><td $td>$fail</td><td $td>$bar</td></tr>";
            $t .= sprintf("  %s %s  %6d / %6d / %5d / %5d%s\n", $day, $wd, $x['total'], $x['sent'], $x['deferred'], $x['failed'],
                $x['indexed'] ? '' : '  (no log data)');
        }
        $h .= '</table>';
        if ($missing > 0) {
            $h .= '<p style="font-size:12px;color:#D97706;margin:6px 0 0;">' . $missing
                . ' day(s) have no log data (log rotated before the day was indexed, or no mail).</p>';
        }
    }

    if ($d['senders']) {
        $h .= "<h2 $h2>Top senders</h2><table style=\"width:100%;border-collapse:collapse;\"><tr><th $th>Sender</th><th $th>Messages</th></tr>";
        $t .= "\nTop senders\n";
        foreach ($d['senders'] as $r) {
            $h .= "<tr><td $td>" . rep_h($r['sender']) . "</td><td $td>" . (int)$r['c'] . '</td></tr>';
            $t .= sprintf("  %-5d %s\n", $r['c'], $r['sender']);
        }
        $h .= '</table>';
    }

    if ($d['domains']) {
        $h .= "<h2 $h2>Top recipient domains</h2><table style=\"width:100%;border-collapse:collapse;\"><tr><th $th>Domain</th><th $th>Delivered</th><th $th>Deferred</th><th $th>Bounced</th></tr>";
        $t .= "\nTop recipient domains (delivered / deferred / bounced)\n";
        foreach ($d['domains'] as $r) {
            $h .= "<tr><td $td>" . rep_h($r['domain']) . "</td><td $td>" . (int)$r['sent'] . "</td><td $td>" . (int)$r['deferred'] . "</td><td $td>" . (int)$r['bounced'] . '</td></tr>';
            $t .= sprintf("  %-30s %d / %d / %d\n", $r['domain'], $r['sent'], $r['deferred'], $r['bounced']);
        }
        $h .= '</table>';
    }

    if ($d['topReasons']) {
        $h .= "<h2 $h2>Top problems</h2><table style=\"width:100%;border-collapse:collapse;\"><tr><th $th>Count</th><th $th>Status</th><th $th>Reason</th></tr>";
        $t .= "\nTop problems\n";
        foreach ($d['topReasons'] as $r) {
            $h .= "<tr><td $td>" . (int)$r['count'] . "</td><td $td>" . rep_h($r['status']) . "</td><td $td>" . rep_h($r['reason']) . '</td></tr>';
            $t .= sprintf("  %-5d [%s] %s\n", $r['count'], $r['status'], $r['reason']);
        }
        $h .= '</table>';
    }

    if ($withDetails && $d['problems']) {
        $shown = count($d['problems']);
        $h .= "<h2 $h2>Problem messages ($shown of {$d['problemTotal']})</h2><table style=\"width:100%;border-collapse:collapse;\"><tr><th $th>Time</th><th $th>Status</th><th $th>From &rarr; To</th><th $th>Reason</th></tr>";
        $t .= "\nProblem messages ($shown of {$d['problemTotal']})\n";
        foreach ($d['problems'] as $r) {
            $to = $r['rcpt'] !== '' && $r['rcpt'] !== null ? $r['rcpt'] . ($r['rcpt_count'] > 1 ? ' +' . ($r['rcpt_count'] - 1) : '') : '-';
            $from = $r['sender'] !== '' && $r['sender'] !== null ? $r['sender'] : '-';
            $when = $multi ? $r['date'] . ' ' . $r['ts'] : $r['ts'];
            $h .= "<tr><td $td><span style=\"white-space:nowrap\">" . rep_h($when) . "</span></td><td $td>" . rep_h($r['status']) . "</td><td $td>" . rep_h($from . ' → ' . $to)
                . "</td><td $td>" . rep_h(mb_substr((string)$r['reason'], 0, 200)) . '</td></tr>';
            $t .= sprintf("  %s [%s] %s -> %s | %s\n", $when, $r['status'], $from, $to, mb_substr((string)$r['reason'], 0, 200));
        }
        $h .= '</table>';
    } elseif ($d['problemTotal'] === 0) {
        $h .= '<p style="margin-top:22px;color:#16A34A;font-size:14px;">No bounced, rejected, deferred or error entries.</p>';
        $t .= "\nNo bounced, rejected, deferred or error entries.\n";
    }

    $h .= '<p style="margin-top:28px;font-size:11px;color:#A8A29E;">Generated ' . rep_h(date('Y-m-d H:i')) . ' by Postfix Log Viewer.</p></div>';
    $t .= "\nGenerated " . date('Y-m-d H:i') . " by Postfix Log Viewer.\n";

    return [$subject, $h, $t, $images];
}

/** Donut (status share) + stacked bars (per hour, or per day for weekly/monthly) as inline images. */
function report_charts_html(array $d, bool $multi, string $h2): array
{
    $st = $d['stats'];
    $hex = static fn(string $k): string => vsprintf('#%02X%02X%02X', CHART_COLORS[$k]);
    $donutSeg = [
        ['sent', 'Delivered', $st['sent']], ['deferred', 'Deferred', $st['deferred']],
        ['bounced', 'Bounced', $st['bounced']], ['rejected', 'Rejected', $st['rejected']],
        ['error', 'Errors', $st['error']], ['warning', 'Warnings', $st['warning']],
        ['other', 'Queued / other', $st['queued'] + $st['other']],
    ];
    $total = (int)$st['total'];
    $msgs = $st['sent'] + $st['deferred'] + $st['bounced'];
    $sub = $msgs > 0 ? round($st['sent'] * 100 / $msgs, 1) . '% delivered' : 'entries';

    $images = [
        'donut@pfv' => chart_donut(array_map(static fn($x) => [$x[0], (int)$x[2]], $donutSeg), number_format($total), $sub),
    ];

    $legend = '';
    foreach ($donutSeg as [$k, $name, $v]) {
        $pct = $total > 0 && $v > 0 ? round($v * 100 / $total, 1) . '%' : '–';
        $col = $v > 0 ? '#1C1917' : '#A8A29E';
        $legend .= '<tr><td style="padding:3px 8px 3px 0;"><div style="width:10px;height:10px;border-radius:2px;background:' . $hex($k) . ';"></div></td>'
            . '<td style="padding:3px 12px 3px 0;font-size:13px;color:' . $col . ';">' . rep_h($name) . '</td>'
            . '<td style="padding:3px 12px 3px 0;font-size:13px;text-align:right;color:' . $col . ';">' . number_format((int)$v) . '</td>'
            . '<td style="padding:3px 0;font-size:12px;text-align:right;color:#A8A29E;">' . $pct . '</td></tr>';
    }

    if ($multi) {
        $labels = [];
        $sent = $def = $fail = $oth = [];
        $n = count($d['days']);
        $i = 0;
        foreach ($d['days'] as $day => $x) {
            $labels[] = ($n <= 10 || $i % 3 === 0 || $i === $n - 1) ? ($n <= 10 ? date('D j', strtotime($day)) : date('j', strtotime($day))) : '';
            $sent[] = $x['sent'];
            $def[] = $x['deferred'];
            $fail[] = $x['failed'];
            $oth[] = max(0, $x['total'] - $x['sent'] - $x['deferred'] - $x['failed']);
            $i++;
        }
        $barTitle = 'Mail per day';
    } else {
        $labels = [];
        $sent = $def = $fail = $oth = [];
        foreach ($d['hourly'] as $hr => $x) {
            $labels[] = $hr % 3 === 0 ? sprintf('%02d', $hr) : '';
            $sent[] = $x['sent'];
            $def[] = $x['deferred'];
            $fail[] = $x['failed'];
            $oth[] = $x['other'];
        }
        $barTitle = 'Mail per hour';
    }
    $images['bars@pfv'] = chart_bars($labels, [['sent', $sent], ['deferred', $def], ['failed', $fail], ['other', $oth]]);

    $sw = static fn(string $k, string $name): string => '<span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:'
        . $hex($k) . ';margin:0 5px 0 12px;"></span>' . rep_h($name);

    $html = "<h2 $h2>Status share</h2>"
        . '<table style="border-collapse:collapse;"><tr>'
        . '<td style="padding:0 24px 0 0;vertical-align:middle;"><img src="cid:donut@pfv" width="180" height="180" alt="Status share donut chart" style="display:block;"></td>'
        . '<td style="vertical-align:middle;"><table style="border-collapse:collapse;">' . $legend . '</table></td>'
        . '</tr></table>'
        . "<h2 $h2>" . rep_h($barTitle) . '</h2>'
        . '<img src="cid:bars@pfv" width="680" alt="' . rep_h($barTitle) . ' bar chart" style="display:block;width:100%;max-width:680px;height:auto;">'
        . '<div style="font-size:11px;color:#78716C;margin-top:6px;">' . ltrim($sw('sent', 'Delivered')) . $sw('deferred', 'Deferred')
        . $sw('failed', 'Bounced / rejected / error') . $sw('other', 'Other') . '</div>';

    return [$html, $images];
}

function report_day_for(array $s): string
{
    return $s['report_day'] === 'today' ? date('Y-m-d') : date('Y-m-d', strtotime('yesterday'));
}

/** Days a weekly/monthly report needs to keep in the cache. */
function report_retention_needed(array $s): int
{
    if ($s['report_monthly_enabled'] === '1') {
        return 62;
    }
    return $s['report_weekly_enabled'] === '1' ? 14 : 1;
}

function send_report(string $kind, string $from, string $to, string $source): array
{
    $s = settings();
    $kind = isset(REPORT_KINDS[$kind]) ? $kind : 'daily';
    $label = period_label($from, $to);
    try {
        $rcpts = parse_recipients((string)$s['report_recipients']);
        if (!$rcpts) {
            throw new RuntimeException('No valid recipients configured');
        }
        foreach (date_range($from, $to) as $d) {
            // daily: re-read the day; weekly/monthly: finished days come from the cache
            $r = ensure_day($d, $kind === 'daily');
            if (!$r['ok']) {
                throw new RuntimeException((string)$r['error']);
            }
        }
        [$subject, $html, $text, $images] = build_report($kind, $from, $to, $s);
        smtp_send($s, (string)$s['smtp_from'], $rcpts, $subject, $html, $text, $images);
        $msg = REPORT_KINDS[$kind] . ' report sent to ' . implode(', ', $rcpts);
        log_report_run($label, $source, true, $msg);
        return ['ok' => true, 'message' => REPORT_KINDS[$kind] . " report for $label sent to " . implode(', ', $rcpts)];
    } catch (Throwable $e) {
        log_report_run($label, $source, false, REPORT_KINDS[$kind] . ': ' . $e->getMessage());
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}

function send_test_email(): array
{
    $s = settings();
    try {
        $to = parse_recipients((string)$s['report_recipients']);
        if (!$to) {
            throw new RuntimeException('No valid recipients configured');
        }
        $host = app_hostname();
        smtp_send($s, (string)$s['smtp_from'], $to, "Test e-mail - $host",
            '<p>SMTP settings of Postfix Log Viewer on <b>' . rep_h($host) . '</b> work.</p>',
            "SMTP settings of Postfix Log Viewer on $host work.\n");
        log_report_run(null, 'test', true, 'Test e-mail sent to ' . implode(', ', $to));
        return ['ok' => true, 'message' => 'Test e-mail sent to ' . implode(', ', $to)];
    } catch (Throwable $e) {
        log_report_run(null, 'test', false, $e->getMessage());
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}

/** True when a scheduled report with this source has not been sent today and may be (re)tried now. */
function schedule_slot_open(string $source): bool
{
    $st = db()->prepare('SELECT ok, run_at FROM report_runs WHERE source = ? AND run_at >= ? ORDER BY id DESC');
    $st->execute([$source, strtotime('today')]);
    $fails = 0;
    $lastTry = 0;
    foreach ($st as $r) {
        if ((int)$r['ok'] === 1) {
            return false; // already sent today
        }
        $fails++;
        $lastTry = max($lastTry, (int)$r['run_at']);
    }
    return $fails < 3 && time() - $lastTry >= 600;
}

/* Called by the scheduler every ~30s. Sends each enabled report once when it is due. */
function run_due_report(): void
{
    $s = settings();
    $now = new DateTime();
    if ($now->format('H:i') < $s['report_time']) {
        return;
    }
    $weekday = (int)$now->format('N');
    $yesterday = date('Y-m-d', strtotime('yesterday'));

    if ($s['report_enabled'] === '1'
        && in_array($weekday, array_map('intval', explode(',', $s['report_weekdays'])), true)
        && schedule_slot_open('schedule')) {
        $day = report_day_for($s);
        send_report('daily', $day, $day, 'schedule');
    }

    if ($s['report_weekly_enabled'] === '1' && $weekday === (int)$s['report_weekly_day']
        && schedule_slot_open('schedule-weekly')) {
        [$from, $to] = report_period('weekly', $yesterday);
        send_report('weekly', $from, $to, 'schedule-weekly');
    }

    if ($s['report_monthly_enabled'] === '1' && $now->format('j') === '1'
        && schedule_slot_open('schedule-monthly')) {
        [$from, $to] = report_period('monthly', $yesterday);
        send_report('monthly', $from, $to, 'schedule-monthly');
    }
}
