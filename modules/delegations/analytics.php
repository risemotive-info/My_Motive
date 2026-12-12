<?php
/**
 * NEW FILE (spec 20, Task 4): modules/delegations/analytics.php — DELEGATIONS ANALYTICS (reports permission).
 * A clear overview of delegation activity, money, RM Tasker performance and quality for a period, in charts:
 *   activity    delegations per month by outcome; status now; the most delegated services;
 *   money       revenue, cost and gross profit per month (verified delegations); profit by service; Tasker payments
 *               (paid, still to pay, overdue);
 *   RM Taskers  delegations per Tasker; performance score and on-time rate per Tasker; on-time rate per month;
 *               average ratings (quality, satisfaction, instructions, communication);
 *   quality     issues by type and by responsibility; requests RISE MOTIVE could not serve, by reason.
 * Filters: period, RM Tasker, service. Figures follow the Management dashboard: a reassigned delegation is counted once
 * (its replacement), gross profit uses verified (actual) figures only.
 * Exports: each chart as JPG (button on the chart) and PNG / JPG (export bar), a "Summary image" of the page, a PDF of
 * the whole page (Preview / Download), and each table as Excel.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_ui.php';
dl_require($conn, 'reports');

$d = function ($k, $def) { $v = (string) ($_GET[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };
$from = $d('from', date('Y-m-01', strtotime('-5 months'))); $to = $d('to', date('Y-m-d'));
if ($to < $from) { [$from, $to] = [$to, $from]; }
$party = (int) ($_GET['party'] ?? 0); $product = (int) ($_GET['product'] ?? 0);
$taskerList = [];
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT t.party_id FROM dl_taskers t JOIN business_parties bp ON bp.id = t.party_id WHERE bp.type = 'Tasker'"), MYSQLI_ASSOC) as $r) {
    $t = dl_tasker($conn, (int) $r['party_id']); if ($t) { $taskerList[(int) $r['party_id']] = dl_tasker_name($t); }
}
asort($taskerList);
$serviceList = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT DISTINCT p.id, p.product_name FROM dl_delegations d JOIN products p ON p.id = d.product_id ORDER BY p.product_name'), MYSQLI_ASSOC), 'product_name', 'id');
if ($party && !isset($taskerList[$party])) { $party = 0; }
if ($product && !isset($serviceList[$product])) { $product = 0; }

$rows = dlq_delegations($conn, $from, $to, array_filter(['party' => $party, 'product' => $product]));
$months = an_months($from, $to); $mk = array_keys($months);
$z = array_fill_keys($mk, 0);
$M = ['done' => $z, 'open' => $z, 'failed' => $z, 'rev' => $z, 'cost' => $z, 'profit' => $z, 'ot_n' => $z, 'ot_y' => $z];
$S = ['total' => 0, 'done' => 0, 'open' => 0, 'failed' => 0, 'reassigned' => 0, 'revenue' => 0.0, 'rev_v' => 0.0, 'cost_v' => 0.0, 'profit' => 0.0, 'tasker' => 0.0,
      'paid' => 0.0, 'outstanding' => 0.0, 'overdue' => 0, 'overdue_amt' => 0.0, 'errors' => 0.0, 'ot_n' => 0, 'ot_y' => 0];
$status = []; $svc = []; $tk = []; $rate = ['Quality' => [0, 0], 'Customer satisfaction' => [0, 0], 'Instructions followed' => [0, 0], 'Communication' => [0, 0]];
$rcol = ['Quality' => 'quality_rating', 'Customer satisfaction' => 'satisfaction_rating', 'Instructions followed' => 'instructions_rating', 'Communication' => 'communication_rating'];
foreach ($rows as $x) {
    if ($x['status'] === 'Reassigned') { $S['reassigned']++; continue; } // its replacement is counted instead
    $m = substr((string) $x['created_at'], 0, 7);
    $S['total']++;
    $st = (string) $x['status']; $status[$st] = ($status[$st] ?? 0) + 1;
    $sid = (int) $x['product_id'];
    if (!isset($svc[$sid])) { $svc[$sid] = ['name' => (string) ($x['product_name'] ?: 'Service #' . $sid), 'n' => 0, 'rev' => 0.0, 'profit' => 0.0, 'verified' => 0]; }
    $pid = (int) $x['party_id'];
    if ($pid && !isset($tk[$pid])) { $tk[$pid] = ['name' => $x['tasker_name'], 'n' => 0, 'done' => 0, 'score' => [0, 0], 'ot' => [0, 0], 'paid' => 0.0, 'due' => 0.0]; }
    if (in_array($st, ['Rejected', 'Cancelled'], true)) { $S['failed']++; if (isset($M['failed'][$m])) { $M['failed'][$m]++; } continue; }
    $svc[$sid]['n']++; $svc[$sid]['rev'] += (float) $x['revenue'];
    if ($pid) { $tk[$pid]['n']++; }
    $S['revenue'] += (float) $x['revenue']; $S['errors'] += $x['error_cost'];
    $p = $x['pos']; $S['paid'] += (float) $p['paid'];
    if ($pid) { $tk[$pid]['paid'] += (float) $p['paid']; }
    if ($p['overdue']) { $S['overdue']++; $S['overdue_amt'] += (float) $p['outstanding']; }
    if ($x['done']) {
        $S['done']++; if (isset($M['done'][$m])) { $M['done'][$m]++; }
        $cost = $x['cogs'] + $x['direct'] + $x['tasker_cost'];
        $S['rev_v'] += (float) $x['revenue']; $S['cost_v'] += $cost; $S['profit'] += $x['profit']; $S['tasker'] += $x['tasker_cost']; $S['outstanding'] += (float) $p['outstanding'];
        if (isset($M['rev'][$m])) { $M['rev'][$m] += (float) $x['revenue']; $M['cost'][$m] += $cost; $M['profit'][$m] += $x['profit']; }
        $svc[$sid]['profit'] += $x['profit_after']; $svc[$sid]['verified']++;
        if ($pid) {
            $tk[$pid]['done']++; $tk[$pid]['due'] += (float) $p['outstanding'];
            if ($x['perf_score'] !== null && $x['perf_score'] !== '') { $tk[$pid]['score'][0] += (float) $x['perf_score']; $tk[$pid]['score'][1]++; }
        }
        if ($x['ontime'] !== null && $x['ontime'] !== '') {
            $S['ot_n']++; $S['ot_y'] += (int) $x['ontime'];
            if (isset($M['ot_n'][$m])) { $M['ot_n'][$m]++; $M['ot_y'][$m] += (int) $x['ontime']; }
            if ($pid) { $tk[$pid]['ot'][0] += (int) $x['ontime']; $tk[$pid]['ot'][1]++; }
        }
        foreach ($rcol as $l => $c) { if ($x[$c] !== null && $x[$c] !== '' && (float) $x[$c] > 0) { $rate[$l][0] += (float) $x[$c]; $rate[$l][1]++; } }
    } else {
        $S['open']++; if (isset($M['open'][$m])) { $M['open'][$m]++; }
    }
}
$svcByN = $svc; uasort($svcByN, function ($a, $b) { return [$b['n'], $b['rev']] <=> [$a['n'], $a['rev']]; }); $svcByN = array_slice(array_filter($svcByN, function ($s) { return $s['n'] > 0; }), 0, 10, true);
$svcByP = array_filter($svc, function ($s) { return $s['verified'] > 0; }); uasort($svcByP, function ($a, $b) { return $b['profit'] <=> $a['profit']; }); $svcByP = array_slice($svcByP, 0, 10, true);
$tkByN = $tk; uasort($tkByN, function ($a, $b) { return $b['n'] <=> $a['n']; }); $tkByN = array_slice(array_filter($tkByN, function ($t) { return $t['n'] > 0; }), 0, 10, true);
$avg = function ($p) { return $p[1] ? round($p[0] / $p[1], 1) : null; };

// quality issues reported in the period, and requests that could not be served
$iw = "reported_at >= '" . mysqli_real_escape_string($conn, $from) . " 00:00:00' AND reported_at <= '" . mysqli_real_escape_string($conn, $to) . " 23:59:59'"
    . ($party ? ' AND party_id = ' . $party : '') . ($product ? ' AND product_id = ' . $product : '');
$issType = []; $issResp = [];
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT type, responsibility FROM dl_issues WHERE $iw"), MYSQLI_ASSOC) as $r) {
    $t = trim((string) $r['type']) ?: 'Other'; $issType[$t] = ($issType[$t] ?? 0) + 1;
    $rr = trim((string) $r['responsibility']) ?: 'Not decided yet'; $issResp[$rr] = ($issResp[$rr] ?? 0) + 1;
}
arsort($issType); arsort($issResp);
$lw = "created_at >= '" . mysqli_real_escape_string($conn, $from) . " 00:00:00' AND created_at <= '" . mysqli_real_escape_string($conn, $to) . " 23:59:59'" . ($product ? ' AND product_id = ' . $product : '');
$lost = []; $lostRev = 0.0; $lostN = 0;
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT reason, potential_revenue FROM dl_lost WHERE $lw"), MYSQLI_ASSOC) as $r) {
    $k = trim((string) $r['reason']) ?: 'Not given'; $lost[$k] = ($lost[$k] ?? 0) + 1; $lostRev += (float) $r['potential_revenue']; $lostN++;
}
arsort($lost);

$margin = $S['rev_v'] > 0 ? round($S['profit'] / $S['rev_v'] * 100, 1) : null;
$otPct = $S['ot_n'] ? round($S['ot_y'] / $S['ot_n'] * 100, 1) : null;
$summary = [
    ['Delegations', number_format($S['total']) . ($S['reassigned'] ? ' (+' . $S['reassigned'] . ' reassigned)' : '')], ['Completed (verified)', number_format($S['done'])],
    ['Still open', number_format($S['open'])], ['Failed / cancelled', number_format($S['failed'])], ['Customer revenue', dl_money($S['revenue'])],
    ['Gross profit (verified)', dl_money($S['profit']) . ($margin !== null ? ' · ' . $margin . '%' : '')], ['Tasker payments made', dl_money($S['paid'])],
    ['Still to pay Taskers', dl_money($S['outstanding']) . ($S['overdue'] ? ' · ' . $S['overdue'] . ' overdue' : '')], ['On time', $otPct === null ? '—' : $otPct . '%'],
    ['Cost of errors', dl_money($S['errors'])], ['Requests not served', number_format($lostN) . ($lostRev > 0 ? ' · ' . dl_money($lostRev) : '')],
];
$filters = [['Period', date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to))], ['RM Tasker', $party ? $taskerList[$party] : 'All'], ['Service', $product ? $serviceList[$product] : 'All']];
$tSvc = array_map(function ($s) { return [$s['name'], number_format($s['n']), dl_money($s['rev']), $s['verified'] ? dl_money($s['profit']) : '—']; }, array_values($svcByN));
$tTk = array_map(function ($t) use ($avg) { $sc = $avg($t['score']); $ot = $t['ot'][1] ? round($t['ot'][0] / $t['ot'][1] * 100) . '%' : '—';
    return [$t['name'], number_format($t['n']), number_format($t['done']), $sc === null ? '—' : (string) $sc, $ot, dl_money($t['paid']), dl_money($t['due'])]; }, array_values($tkByN));
$tables = [
    ['title' => 'Services', 'columns' => ['Service', 'Delegations', 'Revenue', 'Gross profit (verified)'], 'rows' => $tSvc],
    ['title' => 'RM Taskers', 'columns' => ['RM Tasker', 'Delegations', 'Verified', 'Avg score', 'On time', 'Paid', 'Still to pay'], 'rows' => $tTk],
];
if (($_GET['export'] ?? '') === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    an_render_pdf('Delegations — Analytics', $filters, $summary, an_posted_charts(), $tables, 'delegations-analytics-' . date('Ymd') . '.pdf');
}
$r0 = function ($a) { return array_map(function ($v) { return round((float) $v); }, array_values($a)); };
$D = [
    'months' => array_values($months), 'done' => array_values($M['done']), 'open' => array_values($M['open']), 'failed' => array_values($M['failed']),
    'rev' => $r0($M['rev']), 'cost' => $r0($M['cost']), 'profit' => $r0($M['profit']),
    'ot' => array_map(function ($k) use ($M) { return $M['ot_n'][$k] ? round($M['ot_y'][$k] / $M['ot_n'][$k] * 100, 1) : null; }, $mk),
    'status' => [array_keys($status), array_values($status)],
    'svcN' => [array_column(array_values($svcByN), 'name'), array_column(array_values($svcByN), 'n')],
    'svcP' => [array_column(array_values($svcByP), 'name'), $r0(array_column(array_values($svcByP), 'profit'))],
    'tkN' => [array_column(array_values($tkByN), 'name'), array_column(array_values($tkByN), 'n')],
    'tkQ' => [array_column(array_values($tkByN), 'name'), array_map(function ($t) use ($avg) { return $avg($t['score']); }, array_values($tkByN)),
              array_map(function ($t) { return $t['ot'][1] ? round($t['ot'][0] / $t['ot'][1] * 100, 1) : null; }, array_values($tkByN))],
    'pay' => [['Paid', 'Still to pay', 'Of which overdue'], [round($S['paid']), round(max(0, $S['outstanding'] - $S['overdue_amt'])), round($S['overdue_amt'])]],
    'rate' => [array_keys($rate), array_map($avg, array_values($rate))],
    'issT' => [array_keys($issType), array_values($issType)], 'issR' => [array_keys($issResp), array_values($issResp)],
    'lost' => [array_keys($lost), array_values($lost)],
];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dl_tabs($conn, 'analytics.php', 'Delegations analytics');
$table = function (array $t) {
    echo '<div class="card border-0 shadow-sm h-100"><div class="card-body"><h6 class="mb-2">' . an_e($t['title']) . '</h6>';
    if (!$t['rows']) { echo '<div class="small text-muted">No delegation in this period.</div></div></div>'; return; }
    echo '<div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr>';
    foreach ($t['columns'] as $c) { echo '<th class="text-nowrap">' . an_e($c) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($t['rows'] as $r) { echo '<tr>'; foreach ($r as $c) { echo '<td>' . an_e($c) . '</td>'; } echo '</tr>'; }
    echo '</tbody></table></div></div></div>';
};
?>
<form method="get" class="row g-2 align-items-end mb-2 small">
    <div class="col-6 col-md-2"><label class="form-label mb-0" for="daFrom">From</label><input id="daFrom" type="date" name="from" value="<?= an_e($from); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><label class="form-label mb-0" for="daTo">To</label><input id="daTo" type="date" name="to" value="<?= an_e($to); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-3"><label class="form-label mb-0" for="daParty">RM Tasker</label><select id="daParty" name="party" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($taskerList as $i => $n) { ?><option value="<?= (int) $i; ?>" <?= $i === $party ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-3"><label class="form-label mb-0" for="daProduct">Service</label><select id="daProduct" name="product" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($serviceList as $i => $n) { ?><option value="<?= (int) $i; ?>" <?= (int) $i === $product ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div>
    <div class="col-12 col-md-2 d-flex gap-1"><button class="btn btn-sm btn-primary">Show</button><a href="analytics.php" class="btn btn-sm btn-outline-secondary">Reset</a></div>
</form>
<div class="d-flex flex-wrap gap-1 mb-3"><?php an_pdf_buttons(); ?><a href="reports.php?from=<?= an_e($from); ?>&amp;to=<?= an_e($to); ?>" class="btn btn-sm btn-outline-secondary">All reports</a></div>

<div class="row g-2 mb-2 ek-figs">
<?php foreach ($summary as [$l, $v]) { ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="dl-kpi h-100 stat-card"><div class="v" style="font-size:16px"><?= an_e($v); ?></div><div class="l"><?= an_e($l); ?></div></div></div>
<?php } ?>
</div>
<div class="small text-muted mb-3">A reassigned delegation is counted once (its replacement). Gross profit = revenue − cost of sales − other direct costs − Tasker pay, on verified delegations only.</div>

<h5 class="mb-2">Activity</h5>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('daMonth', 'Delegations per month', 'by outcome', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('daStatus', 'Status now', 'delegations of the period', 280); ?></div>
    <div class="col-12"><?php an_chart_card('daSvcN', 'Most delegated services', 'top 10', 280); ?></div>
</div>
<h5 class="mb-2">Money</h5>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('daMoney', 'Revenue, cost and gross profit per month', 'verified delegations', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('daPay', 'RM Tasker payments', 'verified delegations of the period', 280); ?></div>
    <div class="col-12"><?php an_chart_card('daSvcP', 'Gross profit by service', 'after the cost of errors, verified delegations, top 10', 280); ?></div>
</div>
<h5 class="mb-2">RM Taskers</h5>
<div class="row g-3 mb-3">
    <div class="col-lg-6"><?php an_chart_card('daTkN', 'Delegations per RM Tasker', 'top 10', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('daTkQ', 'Performance score and on-time rate', 'per RM Tasker, verified delegations', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('daOt', 'On-time rate per month', '% of verified delegations completed by the deadline', 260); ?></div>
    <div class="col-lg-6"><?php an_chart_card('daRate', 'Average ratings', 'out of 5, verified delegations', 260); ?></div>
</div>
<h5 class="mb-2">Quality</h5>
<div class="row g-3 mb-3">
    <div class="col-lg-4"><?php an_chart_card('daIssT', 'Quality issues by type', 'reported in the period', 260); ?></div>
    <div class="col-lg-4"><?php an_chart_card('daIssR', 'Quality issues by responsibility', 'reported in the period', 260); ?></div>
    <div class="col-lg-4"><?php an_chart_card('daLost', 'Requests not served', 'by reason', 260); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-5"><?php $table($tables[0]); ?></div>
    <div class="col-lg-7"><?php $table($tables[1]); ?></div>
</div>
<?php an_js(); ?>
<script>
(function () {
    if (typeof Chart === 'undefined') { return; }
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var num = function (v) { return Number(v).toLocaleString('en-US'); };
    var money = { callbacks: { label: function (c) { var v = c.chart.options.indexAxis === 'y' ? c.parsed.x : c.parsed.y; return (c.dataset.label ? c.dataset.label + ': ' : '') + 'RWF ' + num(v); } } };
    var empty = function (id, lists) { if (lists.every(function (l) { return !l.length || l.every(function (v) { return !v; }); })) { var cv = document.getElementById(id); cv.parentNode.innerHTML = '<div class="small text-muted py-5 text-center">Nothing in this period.</div>'; return true; } return false; };
    function hbar(id, labels, data, color, isMoney) {
        if (empty(id, [data])) { return; }
        new Chart(document.getElementById(id), { type: 'bar', data: { labels: labels, datasets: [{ data: data, backgroundColor: color, borderRadius: 4 }] },
            options: { indexAxis: 'y', maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: isMoney ? money : {} }, scales: { x: { ticks: { callback: num } }, y: { ticks: { autoSkip: false } } } } });
    }
    function donut(id, labels, data, colors) {
        if (empty(id, [data])) { return; }
        new Chart(document.getElementById(id), { type: 'doughnut', data: { labels: labels, datasets: [{ data: data, backgroundColor: colors || rmPalette }] }, options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
    }
    if (!empty('daMonth', [D.done, D.open, D.failed])) {
        new Chart(document.getElementById('daMonth'), { type: 'bar', data: { labels: D.months, datasets: [
                { label: 'Completed (verified)', data: D.done, backgroundColor: '#0FA968' }, { label: 'Still open', data: D.open, backgroundColor: '#1E2FE0' }, { label: 'Failed / cancelled', data: D.failed, backgroundColor: '#E24B4A' }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } } } });
    }
    donut('daStatus', D.status[0], D.status[1]);
    hbar('daSvcN', D.svcN[0], D.svcN[1], '#1E2FE0', false);
    if (!empty('daMoney', [D.rev, D.cost, D.profit])) {
        new Chart(document.getElementById('daMoney'), { data: { labels: D.months, datasets: [
                { type: 'bar', label: 'Revenue', data: D.rev, backgroundColor: '#1E2FE0', borderRadius: 4 }, { type: 'bar', label: 'Cost', data: D.cost, backgroundColor: '#E68A1C', borderRadius: 4 },
                { type: 'line', label: 'Gross profit', data: D.profit, borderColor: '#0FA968', backgroundColor: '#0FA968', tension: .25 }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, tooltip: money }, scales: { y: { ticks: { callback: num } } } } });
    }
    donut('daPay', D.pay[0], D.pay[1], ['#0FA968', '#1E2FE0', '#E24B4A']);
    hbar('daSvcP', D.svcP[0], D.svcP[1], '#0FA968', true);
    hbar('daTkN', D.tkN[0], D.tkN[1], '#159AA8', false);
    if (!empty('daTkQ', [D.tkQ[1], D.tkQ[2]])) {
        new Chart(document.getElementById('daTkQ'), { type: 'bar', data: { labels: D.tkQ[0], datasets: [
                { label: 'Average score (out of 100)', data: D.tkQ[1], backgroundColor: '#7C5CE0', borderRadius: 4 }, { label: 'On time (%)', data: D.tkQ[2], backgroundColor: '#0FA968', borderRadius: 4 }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { y: { beginAtZero: true, max: 100 } } } });
    }
    if (!empty('daOt', [D.ot])) {
        new Chart(document.getElementById('daOt'), { type: 'line', data: { labels: D.months, datasets: [{ label: 'On time (%)', data: D.ot, borderColor: '#0FA968', backgroundColor: '#0FA968', spanGaps: true, tension: .25 }] },
            options: { maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, max: 100 } } } });
    }
    if (!empty('daRate', [D.rate[1]])) {
        new Chart(document.getElementById('daRate'), { type: 'bar', data: { labels: D.rate[0], datasets: [{ data: D.rate[1], backgroundColor: '#1E2FE0', borderRadius: 4 }] },
            options: { maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, max: 5 } } } });
    }
    hbar('daIssT', D.issT[0], D.issT[1], '#E68A1C', false);
    donut('daIssR', D.issR[0], D.issR[1]);
    hbar('daLost', D.lost[0], D.lost[1], '#E24B4A', false);
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>