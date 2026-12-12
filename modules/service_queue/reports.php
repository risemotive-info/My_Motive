<?php
/**
 * NEW FILE: modules/service_queue/reports.php — RM Service Queue reports and analytics (spec 18, Task 1.9 and the
 * "Advanced reports & analytics" addition). service_queue.reports.
 *
 *   A. Customer requests  totals; by day / week / month; by branch, service, source and status.
 *   B. Employees          assigned, completed, completion rate, waiting and service times, delays, workload, current
 *                         availability; performance with and without a verified skill, and by service category.
 *   C. Efficiency         waiting time by service and branch, highest demand, peak hours and days, requests handled
 *                         within the estimated time, delays and their reasons, completion rates.
 * Filters: date range, branch, employee, service, status, source. Comparison with the previous period of the same
 * length (or any period chosen), and side by side between branches, employees and services.
 * Exports: PDF (title, period, filters, branding, charts, tables), Excel (one workbook, one sheet per report; and each
 * table on its own via the Excel button), JPG (each chart, and the whole summary picture).
 *
 * Definitions (also printed under the figures):
 *   waiting time        registration → the employee starts serving;
 *   service time        start → completion;
 *   within the estimate started no later than the time first given to the customer (1 minute tolerance);
 *   delayed             flagged because the customer was not assisted by the expected time;
 *   completion rate     completed ÷ closed tickets (completed + cancelled + no show).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_ui.php';
if (!sqc('reports')) { sq_go('index.php', 'error', 'You may not open the queue reports.'); }

/* ------------------------------------------------------------------ filters */
$d = function ($k, $def) { $v = (string) ($_GET[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };
$from = $d('from', date('Y-m-d', strtotime('-29 days'))); $to = $d('to', date('Y-m-d'));
if ($to < $from) { [$from, $to] = [$to, $from]; }
$days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
$cmpFrom = $d('cfrom', date('Y-m-d', strtotime($from . ' -' . $days . ' days'))); $cmpTo = $d('cto', date('Y-m-d', strtotime($from . ' -1 day')));
$F = ['branch' => (int) ($_GET['branch'] ?? 0), 'emp' => (int) ($_GET['emp'] ?? 0), 'service' => (int) ($_GET['service'] ?? 0),
      'status' => in_array($_GET['status'] ?? '', SQ_STATUSES, true) ? $_GET['status'] : '', 'source' => in_array($_GET['source'] ?? '', SQ_SOURCES, true) ? $_GET['source'] : ''];
$group = in_array($_GET['group'] ?? '', ['day', 'week', 'month'], true) ? $_GET['group'] : ($days <= 31 ? 'day' : ($days <= 120 ? 'week' : 'month'));
$branches = sq_branches($conn); $services = sq_services($conn);
$users = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users ORDER BY names'), MYSQLI_ASSOC) as $u) { $users[(int) $u['id']] = $u['names']; }

/** Tickets registered in a period with the filters. */
function sqr_rows(mysqli $conn, string $a, string $b, array $F): array
{
    $w = ["t.day BETWEEN '$a' AND '$b'"];
    if ($F['branch']) { $w[] = 't.branch_id = ' . $F['branch']; }
    if ($F['emp']) { $w[] = 't.assigned_to = ' . $F['emp']; }
    if ($F['service']) { $w[] = 't.product_id = ' . $F['service']; }
    if ($F['status']) { $w[] = "t.status = '" . $F['status'] . "'"; }
    if ($F['source']) { $w[] = "t.source = '" . mysqli_real_escape_string($conn, $F['source']) . "'"; }
    return mysqli_fetch_all(mysqli_query($conn, 'SELECT t.*, p.product_name, COALESCE(c.category_name, p.category) category, b.name branch_name, u.names employee
        FROM sq_tickets t LEFT JOIN products p ON p.id = t.product_id LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN branches b ON b.id = t.branch_id
        LEFT JOIN users u ON u.id = t.assigned_to WHERE ' . implode(' AND ', $w) . ' ORDER BY t.registered_at, t.id'), MYSQLI_ASSOC);
}

/** The figures of a set of tickets. */
function sqr_m(array $rows): array
{
    $m = ['total' => count($rows), 'Pending' => 0, 'Assigned' => 0, 'In Progress' => 0, 'Completed' => 0, 'Cancelled' => 0, 'No Show' => 0,
          'delayed' => 0, 'long' => 0, 'started' => 0, 'within' => 0, 'svc_min' => 0, 'verified' => 0];
    $wait = []; $before = []; $svc = [];
    foreach ($rows as $t) {
        $m[$t['status']] = ($m[$t['status']] ?? 0) + 1;
        if ($t['delay_flagged_at']) { $m['delayed']++; }
        if ($t['overrun_flagged_at']) { $m['long']++; }
        if ($t['skill_verified']) { $m['verified']++; }
        if ($t['assigned_at']) { $before[] = sq_mins($t['registered_at'], $t['assigned_at']); }
        if ($t['started_at']) {
            $m['started']++; $wait[] = sq_mins($t['registered_at'], $t['started_at']);
            $ref = $t['first_expected_at'] ?: $t['expected_at'];
            if ($ref && strtotime($t['started_at']) <= strtotime($ref) + 60) { $m['within']++; }
        }
        if ($t['started_at'] && $t['completed_at']) { $x = sq_mins($t['started_at'], $t['completed_at']); $svc[] = $x; $m['svc_min'] += $x; }
    }
    $avg = function ($a) { return $a ? round(array_sum($a) / count($a), 1) : null; };
    $closed = $m['Completed'] + $m['Cancelled'] + $m['No Show'];
    $m['open'] = $m['Pending'] + $m['Assigned'] + $m['In Progress'];
    $m['assigned_total'] = count(array_filter($rows, function ($t) { return $t['assigned_to'] !== null; }));
    $m['avg_wait'] = $avg($wait); $m['avg_before'] = $avg($before); $m['avg_service'] = $avg($svc);
    $m['completion'] = $closed ? round(100 * $m['Completed'] / $closed, 1) : null;
    $m['within_pct'] = $m['started'] ? round(100 * $m['within'] / $m['started'], 1) : null;
    return $m;
}

/** Tickets grouped by a key: key => rows. */
function sqr_by(array $rows, callable $key): array { $o = []; foreach ($rows as $t) { $o[(string) $key($t)][] = $t; } return $o; }
function sqr_fmt($v, string $u = ''): string { return $v === null ? '—' : (is_float($v) && floor($v) != $v ? number_format($v, 1) : number_format((float) $v)) . $u; }
function sqr_delta($now, $before, bool $lowerIsBetter = false): string
{
    if ($now === null || $before === null || (float) $before == 0.0) { return ''; }
    $p = round(100 * ($now - $before) / $before); if ($p == 0) { return '<span class="text-muted">= previous</span>'; }
    $good = $lowerIsBetter ? $p < 0 : $p > 0;
    return '<span style="color:' . ($good ? '#0A7A4B' : '#B42318') . '">' . ($p > 0 ? '▲ +' : '▼ ') . $p . '%</span>';
}

$rows = sqr_rows($conn, $from, $to, $F); $prev = sqr_rows($conn, $cmpFrom, $cmpTo, $F);
$M = sqr_m($rows); $P = sqr_m($prev);

// periods
$pkey = function ($t) use ($group) { $ts = strtotime($t['registered_at']); return $group === 'day' ? date('Y-m-d', $ts) : ($group === 'week' ? date('o-\WW', $ts) : date('Y-m', $ts)); };
$plabel = function ($k) use ($group) { return $group === 'day' ? date('d M', strtotime($k)) : ($group === 'week' ? 'Week ' . substr($k, 6) . ' ' . substr($k, 0, 4) : date('M Y', strtotime($k . '-01'))); };
$periods = [];
for ($ts = strtotime($from); $ts <= strtotime($to); $ts += 86400) { $k = $pkey(['registered_at' => date('Y-m-d 12:00:00', $ts)]); $periods[$k] = $plabel($k); }
$byP = sqr_by($rows, $pkey);
$byBranch = sqr_by($rows, function ($t) { return $t['branch_name'] ?: 'No branch'; });
$bySvc = sqr_by($rows, function ($t) { return $t['product_name'] ?: 'General request'; });
$bySrc = sqr_by($rows, function ($t) { return $t['source']; });
$byCat = sqr_by($rows, function ($t) { return $t['category'] ?: ($t['product_name'] ? 'Uncategorised' : 'General request'); });
$byEmp = sqr_by(array_filter($rows, function ($t) { return $t['assigned_to'] !== null; }), function ($t) { return (int) $t['assigned_to']; });
$byVer = sqr_by(array_filter($rows, function ($t) { return $t['assigned_to'] !== null; }), function ($t) { return $t['skill_verified'] ? 'With a verified skill' : 'Without a verified skill'; });
uasort($bySvc, function ($a, $b) { return count($b) <=> count($a); });
uasort($bySrc, function ($a, $b) { return count($b) <=> count($a); });
$hours = array_fill(6, 15, 0); $wdays = array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], 0);
foreach ($rows as $t) { $h = (int) date('G', strtotime($t['registered_at'])); $hours[$h] = ($hours[$h] ?? 0) + 1; $wdays[date('D', strtotime($t['registered_at']))]++; }
ksort($hours);
$peakH = $hours ? array_search(max($hours), $hours, true) : null; $peakD = $wdays ? array_search(max($wdays), $wdays, true) : null;

// employees: figures in the period + availability now
$cands = sq_candidates($conn, $F['branch'] ?: null); $load = sq_load($conn, array_keys($cands));
$empRows = [];
foreach ($byEmp as $uid => $ts) { $m = sqr_m($ts); $empRows[$uid] = $m + ['name' => $users[$uid] ?? ('#' . $uid)]; }
foreach ($cands as $uid => $c) { if (!isset($empRows[$uid]) && !$F['emp']) { $empRows[$uid] = sqr_m([]) + ['name' => $c['names']]; } }
uasort($empRows, function ($a, $b) { return [$b['Completed'], $b['assigned_total']] <=> [$a['Completed'], $a['assigned_total']]; });
$nowState = function ($uid) use ($cands, $load) {
    if (!isset($cands[$uid])) { return 'not serving customers'; }
    $c = $cands[$uid]; $l = $load[$uid];
    return !$c['available'] ? $c['why'] : ($l['serving'] ? 'serving a customer' : ($l['waiting'] ? $l['waiting'] . ' waiting' : 'free'));
};

// delays and their reasons
$delayed = array_values(array_filter($rows, function ($t) { return $t['delay_flagged_at'] || $t['overrun_flagged_at']; }));
$reasons = [];
$ids = array_map(function ($t) { return (int) $t['id']; }, $rows);
if ($ids) {
    $r = mysqli_query($conn, "SELECT action, note FROM sq_events WHERE ticket_id IN (" . implode(',', $ids) . ") AND action IN ('time changed', 'handed back')");
    while ($r && ($e = mysqli_fetch_assoc($r))) { $why = $e['action'] === 'time changed' ? trim((string) preg_replace('/^New expected time [0-9:]+ · /', '', (string) $e['note'])) : (string) $e['note']; $reasons[($e['action'] === 'time changed' ? 'Time changed: ' : 'Handed back: ') . $why] = ($reasons[($e['action'] === 'time changed' ? 'Time changed: ' : 'Handed back: ') . $why] ?? 0) + 1; }
}
foreach ($rows as $t) { if ($t['cancel_reason']) { $reasons['Closed: ' . $t['cancel_reason']] = ($reasons['Closed: ' . $t['cancel_reason']] ?? 0) + 1; } }
foreach ($delayed as $t) { if (!$t['delay_reason'] && $t['delay_flagged_at']) { $k = 'Late start, no reason recorded (' . ($t['employee'] ? 'employee assigned' : 'no free employee') . ')'; $reasons[$k] = ($reasons[$k] ?? 0) + 1; } }
foreach ($delayed as $t) { if ($t['overrun_flagged_at']) { $reasons['Service longer than usual'] = ($reasons['Service longer than usual'] ?? 0) + 1; } }
arsort($reasons);

/* ------------------------------------------------------------------ tables (shared by screen, PDF and Excel) */
$filterList = [['Period', date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to)) . ' (' . $days . ' days)'], ['Compared with', date('d M Y', strtotime($cmpFrom)) . ' – ' . date('d M Y', strtotime($cmpTo))]];
if ($F['branch']) { $filterList[] = ['Branch', $branches[$F['branch']] ?? '#' . $F['branch']]; }
if ($F['emp']) { $filterList[] = ['Employee', $users[$F['emp']] ?? '#' . $F['emp']]; }
if ($F['service']) { $filterList[] = ['Service', $services[$F['service']] ?? '#' . $F['service']]; }
if ($F['status']) { $filterList[] = ['Status', $F['status']]; }
if ($F['source']) { $filterList[] = ['Source', $F['source']]; }
$filterList[] = ['Prepared by', (string) ($_SESSION['user_name'] ?? '')];
$cmpRow = function ($label, $a, $b, $u = '') { return [$label, sqr_fmt($a, $u), sqr_fmt($b, $u), ($a !== null && $b !== null && $b != 0) ? (round(100 * ($a - $b) / $b) > 0 ? '+' : '') . round(100 * ($a - $b) / $b) . '%' : '—']; };
$T = [];
$T['compare'] = ['Period comparison', ['Figure', 'This period', 'Compared period', 'Change'], [
    $cmpRow('Tickets registered', $M['total'], $P['total']), $cmpRow('Completed', $M['Completed'], $P['Completed']), $cmpRow('Completion rate', $M['completion'], $P['completion'], '%'),
    $cmpRow('Average waiting time', $M['avg_wait'], $P['avg_wait'], ' min'), $cmpRow('Average service time', $M['avg_service'], $P['avg_service'], ' min'),
    $cmpRow('Handled within the estimate', $M['within_pct'], $P['within_pct'], '%'), $cmpRow('Delayed tickets', $M['delayed'], $P['delayed'])]];
$grp = function (array $unused, string $first) { return [$first, 'Tickets', 'Completed', 'Open', 'Cancelled / no show', 'Completion', 'Avg wait', 'Avg service', 'Within estimate', 'Delayed']; };
$grpRows = function (array $by) { $o = []; foreach ($by as $k => $ts) { $m = sqr_m($ts); $o[] = [$k, $m['total'], $m['Completed'], $m['open'], $m['Cancelled'] + $m['No Show'], sqr_fmt($m['completion'], '%'), sqr_fmt($m['avg_wait'], ' min'), sqr_fmt($m['avg_service'], ' min'), sqr_fmt($m['within_pct'], '%'), $m['delayed']]; } return $o; };
$T['period'] = ['Tickets by ' . $group, $grp([], ucfirst($group)), array_map(function ($k, $l) use ($byP) { $m = sqr_m($byP[$k] ?? []); return [$l, $m['total'], $m['Completed'], $m['open'], $m['Cancelled'] + $m['No Show'], sqr_fmt($m['completion'], '%'), sqr_fmt($m['avg_wait'], ' min'), sqr_fmt($m['avg_service'], ' min'), sqr_fmt($m['within_pct'], '%'), $m['delayed']]; }, array_keys($periods), $periods)];
$T['branch'] = ['Tickets by branch', $grp([], 'Branch'), $grpRows($byBranch)];
$T['service'] = ['Tickets by service / product', $grp([], 'Service'), $grpRows($bySvc)];
$T['source'] = ['Tickets by registration source', $grp([], 'Source'), $grpRows($bySrc)];
$T['status'] = ['Tickets by status', ['Status', 'Tickets', 'Share'], array_map(function ($s) use ($M) { return [$s, $M[$s], $M['total'] ? round(100 * $M[$s] / $M['total'], 1) . '%' : '—']; }, SQ_STATUSES)];
$T['employees'] = ['Employee performance', ['Employee', 'Assigned', 'Completed', 'Completion', 'Avg wait', 'Avg service', 'Service minutes', 'Within estimate', 'Delayed', 'Long service', 'Verified-skill tickets', 'Now'],
    array_map(function ($uid, $e) use ($nowState) { return [$e['name'], $e['assigned_total'], $e['Completed'], sqr_fmt($e['completion'], '%'), sqr_fmt($e['avg_wait'], ' min'), sqr_fmt($e['avg_service'], ' min'), $e['svc_min'], sqr_fmt($e['within_pct'], '%'), $e['delayed'], $e['long'], $e['verified'], $nowState($uid)]; }, array_keys($empRows), $empRows)];
$T['skill'] = ['Performance with and without a verified skill', $grp([], 'Assignment'), $grpRows($byVer)];
$T['category'] = ['Performance by service category', $grp([], 'Category'), $grpRows($byCat)];
$T['reasons'] = ['Delays, hand-backs and closures: reasons', ['Reason', 'Tickets'], array_map(function ($k, $v) { return [$k, $v]; }, array_keys($reasons), $reasons)];
$T['delayed'] = ['Delayed tickets', ['Ticket', 'Registered', 'Customer', 'Service', 'Employee', 'Expected (first told)', 'Started', 'Late by', 'Reason'],
    array_map(function ($t) { $ref = $t['first_expected_at'] ?: $t['expected_at']; $late = $t['started_at'] && $ref ? max(0, sq_mins($ref, $t['started_at'])) . ' min' : ($t['overrun_flagged_at'] ? 'long service' : 'not started');
        return [$t['number'], date('d M H:i', strtotime($t['registered_at'])), $t['name'], $t['product_name'] ?: 'General', $t['employee'] ?: '—', $ref ? date('d M H:i', strtotime($ref)) : '—', $t['started_at'] ? date('H:i', strtotime($t['started_at'])) : '—', $late, $t['delay_reason'] ?: ($t['overrun_flagged_at'] ? 'Service longer than usual' : '—')]; }, $delayed)];
$T['peak'] = ['Peak hours', ['Hour', 'Tickets'], array_map(function ($h, $n) { return [sprintf('%02d:00–%02d:59', $h, $h), $n]; }, array_keys($hours), $hours)];
$T['weekday'] = ['Tickets by day of the week', ['Day', 'Tickets'], array_map(function ($k, $n) { return [$k, $n]; }, array_keys($wdays), $wdays)];

/* ------------------------------------------------------------------ exports */
$title = 'RM Service Queue — Reports and analytics';
$summary = [['Tickets', $M['total']], ['Completed', $M['Completed']], ['Completion rate', sqr_fmt($M['completion'], '%')], ['Avg waiting time', sqr_fmt($M['avg_wait'], ' min')], ['Avg service time', sqr_fmt($M['avg_service'], ' min')],
    ['Within the estimate', sqr_fmt($M['within_pct'], '%')], ['Delayed', $M['delayed']], ['Still open', $M['open']], ['Peak hour', $peakH !== null && max($hours) > 0 ? sprintf('%02d:00', $peakH) : '—'], ['Busiest day', $peakD && max($wdays) > 0 ? $peakD : '—']];
if (($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx_writer.php';
    $sheets = [];
    $sheets[] = xw_table_sheet('Summary', $filterList, ['Figure', 'Value'], $summary);
    foreach ($T as $x) { $sheets[] = xw_table_sheet(mb_substr($x[0], 0, 31), $filterList, $x[1], $x[2]); }
    $sheets[] = xw_table_sheet('All tickets', $filterList, ['Ticket', 'Registered', 'Status', 'Source', 'Branch', 'Customer', 'Service', 'Category', 'Employee', 'Verified skill', 'Assigned', 'Started', 'Completed', 'Wait before assignment (min)', 'Waiting (min)', 'Service (min)', 'Expected (first)', 'Delayed', 'Long service', 'Closed because'],
        array_map(function ($t) { return [$t['number'], $t['registered_at'], $t['status'], $t['source'] . ($t['source_other'] ? ' (' . $t['source_other'] . ')' : ''), $t['branch_name'] ?: '', $t['name'], $t['product_name'] ?: 'General', $t['category'] ?: '', $t['employee'] ?: '', $t['skill_verified'] ? 'Yes' : 'No',
            $t['assigned_at'] ?: '', $t['started_at'] ?: '', $t['completed_at'] ?: '', sq_mins($t['registered_at'], $t['assigned_at']) ?? '', sq_mins($t['registered_at'], $t['started_at']) ?? '', sq_mins($t['started_at'], $t['completed_at']) ?? '', $t['first_expected_at'] ?: '',
            $t['delay_flagged_at'] ? 'Yes' : 'No', $t['overrun_flagged_at'] ? 'Yes' : 'No', $t['cancel_reason'] ?: '']; }, $rows));
    xw_send('rm-service-queue-report-' . $from . '-to-' . $to . '.xlsx', $sheets);
}
if (($_GET['export'] ?? '') === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $tables = [];
    foreach (['compare', 'status', 'branch', 'service', 'source', 'employees', 'skill', 'category', 'reasons', 'delayed', 'period'] as $k) { $tables[] = ['title' => $T[$k][0], 'columns' => $T[$k][1], 'rows' => $T[$k][2]]; }
    an_render_pdf($title, $filterList, $summary, an_posted_charts(), $tables, 'rm-service-queue-report-' . $from . '-to-' . $to . '.pdf');
}

/* ------------------------------------------------------------------ screen */
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sq_tabs('reports.php');
$qs = $_GET; unset($qs['export']);
$tbl = function (string $k, bool $noExport = false) use ($T) {
    [$t, $h, $r] = $T[$k];
    echo '<div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-2">' . an_e($t) . '</h6><div class="table-responsive"><table class="table table-sm small mb-0"' . ($noExport ? ' data-no-export' : '') . '><thead><tr>';
    foreach ($h as $c) { echo '<th>' . an_e($c) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($r as $row) { echo '<tr>'; foreach ($row as $i => $c) { echo '<td' . ($i ? ' class="text-nowrap"' : '') . '>' . an_e($c) . '</td>'; } echo '</tr>'; }
    if (!$r) { echo '<tr><td colspan="' . count($h) . '" class="text-muted">No ticket for these filters.</td></tr>'; }
    echo '</tbody></table></div></div></div>';
};
?>
<form class="row g-1 align-items-end small mb-2">
    <div class="col-6 col-md-2"><label>From</label><input type="date" name="from" value="<?= an_e($from); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><label>To</label><input type="date" name="to" value="<?= an_e($to); ?>" class="form-control form-control-sm"></div>
    <?php if (count($branches) > 1) { ?><div class="col-6 col-md-2"><label>Branch</label><select name="branch" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($branches as $i => $n) { ?><option value="<?= $i; ?>" <?= $F['branch'] === $i ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div><?php } ?>
    <div class="col-6 col-md-2"><label>Employee</label><select name="emp" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($cands + array_fill_keys(array_keys($byEmp), null) as $i => $c) { ?><option value="<?= (int) $i; ?>" <?= $F['emp'] === (int) $i ? 'selected' : ''; ?>><?= an_e($users[$i] ?? $i); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Service</label><select name="service" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($services as $i => $n) { ?><option value="<?= $i; ?>" <?= $F['service'] === $i ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Status</label><select name="status" class="form-select form-select-sm"><option value="">All</option><?php foreach (SQ_STATUSES as $s) { ?><option <?= $F['status'] === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Source</label><select name="source" class="form-select form-select-sm"><option value="">All</option><?php foreach (SQ_SOURCES as $s) { ?><option <?= $F['source'] === $s ? 'selected' : ''; ?>><?= an_e($s); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Group by</label><select name="group" class="form-select form-select-sm"><?php foreach (['day' => 'Day', 'week' => 'Week', 'month' => 'Month'] as $k => $l) { ?><option value="<?= $k; ?>" <?= $group === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Compare from</label><input type="date" name="cfrom" value="<?= an_e($cmpFrom); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><label>Compare to</label><input type="date" name="cto" value="<?= an_e($cmpTo); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><button class="btn btn-primary btn-sm w-100">Show</button></div>
    <div class="col-6 col-md-2"><a href="reports.php" class="btn btn-outline-secondary btn-sm w-100">Reset</a></div>
</form>
<div class="d-flex flex-wrap gap-1 mb-2"><?php an_pdf_buttons(); ?><a class="btn btn-sm btn-outline-success" href="?<?= an_e(http_build_query($qs + ['export' => 'xlsx'])); ?>"><i class="bi bi-file-earmark-excel"></i> Excel workbook</a>
    <span class="small text-muted align-self-center ms-1">Each chart has a JPG button; “Summary image” saves the figures and charts as one picture.</span></div>
<div class="small text-muted mb-2"><?= an_e(implode(' · ', array_map(function ($f) { return $f[0] . ': ' . $f[1]; }, array_slice($filterList, 0, -1)))); ?></div>

<div class="row g-2 mb-3 ek-figs">
<?php foreach ([['Tickets', $M['total'], $P['total'], false, ''], ['Completed', $M['Completed'], $P['Completed'], false, ''], ['Completion rate', $M['completion'], $P['completion'], false, '%'], ['Avg waiting time', $M['avg_wait'], $P['avg_wait'], true, ' min'],
    ['Avg service time', $M['avg_service'], $P['avg_service'], true, ' min'], ['Within the estimate', $M['within_pct'], $P['within_pct'], false, '%'], ['Delayed', $M['delayed'], $P['delayed'], true, ''], ['Still open', $M['open'], null, false, '']] as [$l, $v, $pv, $low, $u]) { ?>
    <div class="col-6 col-md-3 col-xl"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= an_e($l); ?></div><div class="fs-5 fw-bold"><?= an_e(sqr_fmt($v, $u)); ?></div><div class="small"><?= sqr_delta($v, $pv, $low); ?></div></div></div></div>
<?php } ?>
</div>
<div class="small text-muted mb-3">Waiting time: registration → the employee starts serving. Service time: start → completion. Within the estimate: started no later than the time first given to the customer. Completion rate: completed ÷ closed tickets. ▲▼ compared with <?= an_e(date('d M', strtotime($cmpFrom)) . ' – ' . date('d M Y', strtotime($cmpTo))); ?>.</div>

<h5 class="mt-2">A. Customer requests</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-8"><?php an_chart_card('sqTrend', 'Tickets by ' . $group, 'Completed, closed without service and still open', 280); ?></div>
    <div class="col-xl-4"><?php an_chart_card('sqStatus', 'Tickets by status', '', 280); ?></div>
    <div class="col-xl-4"><?php an_chart_card('sqSource', 'Tickets by registration source', '', 280); ?></div>
    <div class="col-xl-4"><?php an_chart_card('sqSvc', 'Services with the highest demand', 'Top 10', 280); ?></div>
    <div class="col-xl-4"><?php an_chart_card('sqBranch', 'Tickets by branch', '', 280); ?></div>
</div>
<?php $tbl('compare'); $tbl('branch'); $tbl('service'); $tbl('source'); $tbl('status'); ?>

<h5 class="mt-2">B. Employee performance</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-7"><?php an_chart_card('sqEmp', 'Tickets assigned and completed per employee', '', 300); ?></div>
    <div class="col-xl-5"><?php an_chart_card('sqEmpTime', 'Average waiting and service time per employee', 'minutes', 300); ?></div>
</div>
<?php $tbl('employees'); $tbl('skill'); $tbl('category'); ?>

<h5 class="mt-2">C. Service efficiency</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-6"><?php an_chart_card('sqWaitSvc', 'Average waiting time by service', 'minutes', 280); ?></div>
    <div class="col-xl-6"><?php an_chart_card('sqWaitBranch', 'Average waiting time by branch', 'minutes', 280); ?></div>
    <div class="col-xl-6"><?php an_chart_card('sqHours', 'Peak hours', 'tickets registered per hour', 260); ?></div>
    <div class="col-xl-6"><?php an_chart_card('sqDays', 'Busiest days', 'tickets registered per day of the week', 260); ?></div>
    <div class="col-xl-6"><?php an_chart_card('sqWithin', 'Handled within the estimated time', 'tickets started', 260); ?></div>
    <div class="col-xl-6"><?php an_chart_card('sqCompletion', 'Completion rate by ' . $group, '%', 260); ?></div>
</div>
<?php $tbl('reasons'); $tbl('delayed'); $tbl('period'); $tbl('peak'); $tbl('weekday');
$top = array_slice($bySvc, 0, 10, true);
$avgOf = function (array $by, string $f) { $o = []; foreach ($by as $k => $ts) { $o[$k] = sqr_m($ts)[$f]; } return $o; };
$js = [
    'periods' => array_values($periods),
    'pDone' => array_map(function ($k) use ($byP) { return sqr_m($byP[$k] ?? [])['Completed']; }, array_keys($periods)),
    'pClosed' => array_map(function ($k) use ($byP) { $m = sqr_m($byP[$k] ?? []); return $m['Cancelled'] + $m['No Show']; }, array_keys($periods)),
    'pOpen' => array_map(function ($k) use ($byP) { return sqr_m($byP[$k] ?? [])['open']; }, array_keys($periods)),
    'pRate' => array_map(function ($k) use ($byP) { return sqr_m($byP[$k] ?? [])['completion']; }, array_keys($periods)),
    'status' => [SQ_STATUSES, array_map(function ($s) use ($M) { return $M[$s]; }, SQ_STATUSES)],
    'source' => [array_keys($bySrc), array_map('count', array_values($bySrc))],
    'svc' => [array_keys($top), array_map('count', array_values($top))],
    'branch' => [array_keys($byBranch), array_map('count', array_values($byBranch))],
    'emp' => [array_column($empRows, 'name'), array_column($empRows, 'assigned_total'), array_column($empRows, 'Completed'), array_column($empRows, 'avg_wait'), array_column($empRows, 'avg_service')],
    'waitSvc' => [array_keys($top), array_values($avgOf($top, 'avg_wait'))],
    'waitBranch' => [array_keys($byBranch), array_values($avgOf($byBranch, 'avg_wait'))],
    'hours' => [array_map(function ($h) { return sprintf('%02d h', $h); }, array_keys($hours)), array_values($hours)],
    'days' => [array_keys($wdays), array_values($wdays)],
    'within' => [$M['within'], $M['started'] - $M['within']],
];
an_js();
?>
<script>
(function () {
    if (typeof Chart === 'undefined') { return; }
    var D = <?= json_encode($js); ?>, P = window.rmPalette, bar = function (id, labels, sets, opt) {
        new Chart(document.getElementById(id), { type: 'bar', data: { labels: labels, datasets: sets }, options: Object.assign({ maintainAspectRatio: false, plugins: { legend: { display: sets.length > 1 } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }, opt || {}) });
    };
    bar('sqTrend', D.periods, [{ label: 'Completed', data: D.pDone, backgroundColor: '#0FA968', stack: 's' }, { label: 'Cancelled / no show', data: D.pClosed, backgroundColor: '#8A90A3', stack: 's' }, { label: 'Still open', data: D.pOpen, backgroundColor: '#1E2FE0', stack: 's' }], { scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } } });
    new Chart(document.getElementById('sqStatus'), { type: 'doughnut', data: { labels: D.status[0], datasets: [{ data: D.status[1], backgroundColor: ['#8A90A3', '#3B82F6', '#F0B429', '#0FA968', '#C9CDD8', '#E24B4A'] }] }, options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
    bar('sqSource', D.source[0], [{ label: 'Tickets', data: D.source[1], backgroundColor: '#1E2FE0' }], { indexAxis: 'y', scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } });
    bar('sqSvc', D.svc[0], [{ label: 'Tickets', data: D.svc[1], backgroundColor: '#7C5CE0' }], { indexAxis: 'y', scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } });
    bar('sqBranch', D.branch[0], [{ label: 'Tickets', data: D.branch[1], backgroundColor: '#159AA8' }]);
    bar('sqEmp', D.emp[0], [{ label: 'Assigned', data: D.emp[1], backgroundColor: '#3B82F6' }, { label: 'Completed', data: D.emp[2], backgroundColor: '#0FA968' }]);
    bar('sqEmpTime', D.emp[0], [{ label: 'Avg wait (min)', data: D.emp[3], backgroundColor: '#E68A1C' }, { label: 'Avg service (min)', data: D.emp[4], backgroundColor: '#1E2FE0' }]);
    bar('sqWaitSvc', D.waitSvc[0], [{ label: 'Avg wait (min)', data: D.waitSvc[1], backgroundColor: '#E68A1C' }], { indexAxis: 'y' });
    bar('sqWaitBranch', D.waitBranch[0], [{ label: 'Avg wait (min)', data: D.waitBranch[1], backgroundColor: '#E68A1C' }]);
    bar('sqHours', D.hours[0], [{ label: 'Tickets', data: D.hours[1], backgroundColor: '#1E2FE0' }]);
    bar('sqDays', D.days[0], [{ label: 'Tickets', data: D.days[1], backgroundColor: '#159AA8' }]);
    new Chart(document.getElementById('sqWithin'), { type: 'doughnut', data: { labels: ['Within the estimate', 'Later than the estimate'], datasets: [{ data: D.within, backgroundColor: ['#0FA968', '#E24B4A'] }] }, options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
    new Chart(document.getElementById('sqCompletion'), { type: 'line', data: { labels: D.periods, datasets: [{ label: 'Completion rate (%)', data: D.pRate, borderColor: '#0FA968', backgroundColor: '#0FA968', spanGaps: true, tension: .25 }] }, options: { maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, max: 100 } } } });
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>