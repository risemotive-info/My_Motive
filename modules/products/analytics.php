<?php
/**
 * NEW FILE (spec 20, Task 3 A): modules/products/analytics.php — RM OFFERINGS ANALYTICS (Admin, Manager).
 *
 * Stock now (not filtered by dates): stock value at buying price, value at selling price and the margin in it,
 *   stock health (enough / at or below the reorder level / out of stock), value by category, the 10 largest stock values.
 * Sales in the period (paid, partly paid and credit sales; cancelled and pending ones are left out, as in the Sales
 *   reports): revenue of products and of services by month, the best sellers by revenue and by quantity, revenue and
 *   gross margin by category (margin = revenue − cost of the items sold, at the cost recorded on each sale line).
 * Lists: products to reorder, and products in stock that did not sell in the period (slow-moving).
 * Exports: every chart as PNG / JPG (buttons on each chart, plus "Summary image" of the whole page), the whole page as
 *   PDF (charts and tables, company header), and each table as Excel.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/stock_rules.php';
require_once '../../includes/analytics_ui.php';
require_role(['Admin', 'Manager']);

$d = function ($k, $def) { $v = (string) ($_GET[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };
$from = $d('from', date('Y-m-01', strtotime('-5 months'))); $to = $d('to', date('Y-m-d'));
if ($to < $from) { [$from, $to] = [$to, $from]; }
$type = in_array($_GET['type'] ?? '', ['product', 'service'], true) ? $_GET['type'] : '';
$cat = trim((string) ($_GET['cat'] ?? ''));
$cats = array_column(an_rows($conn, "SELECT DISTINCT category FROM products WHERE category IS NOT NULL AND category <> '' ORDER BY category"), 'category');
if ($cat !== '' && !in_array($cat, $cats, true)) { $cat = ''; }
$catName = function ($c) { $c = trim((string) $c); return $c === '' ? 'No category' : $c; };
$money = function ($v) { return 'RWF ' . number_format((float) $v, 0); };

/* ------------------------------------------------------------ stock now */
$pw = "item_type = 'Item' AND is_active = 1" . ($cat !== '' ? ' AND category = ?' : '');
$pt = $cat !== '' ? 's' : ''; $pp = $cat !== '' ? [$cat] : [];
$stock = an_rows($conn, "SELECT id, product_code, product_name, category, unit, quantity, buying_price, selling_price, " . stock_reorder_level_sql() . " AS reorder_at
    FROM products WHERE $pw ORDER BY product_name", $pt, $pp);
$sv = 0.0; $sellV = 0.0; $health = ['Enough stock' => 0, 'At or below reorder level' => 0, 'Out of stock' => 0]; $byCat = []; $reorder = [];
foreach ($stock as $r) {
    $q = (float) $r['quantity']; $val = max(0, $q) * (float) $r['buying_price'];
    $sv += $val; $sellV += max(0, $q) * (float) $r['selling_price'];
    if ($q <= 0) { $health['Out of stock']++; } elseif ($q <= (float) $r['reorder_at']) { $health['At or below reorder level']++; } else { $health['Enough stock']++; }
    if ($q <= (float) $r['reorder_at']) { $reorder[] = $r; }
    $k = $catName($r['category']); $byCat[$k] = ($byCat[$k] ?? 0) + $val;
}
arsort($byCat);
$topStock = $stock; usort($topStock, function ($a, $b) { return (max(0, $b['quantity']) * $b['buying_price']) <=> (max(0, $a['quantity']) * $a['buying_price']); });
$topStock = array_slice(array_filter($topStock, function ($r) { return $r['quantity'] > 0 && $r['buying_price'] > 0; }), 0, 10);
$nServices = (int) (an_rows($conn, "SELECT COUNT(*) AS n FROM products WHERE item_type = 'Service' AND is_active = 1" . ($cat !== '' ? ' AND category = ?' : ''), $pt, $pp)[0]['n'] ?? 0);

/* ------------------------------------------------------------ sales in the period */
$sw = "s.status IN ('Paid','Partially Paid','Credit') AND s.sale_date BETWEEN ? AND ?";
$st = 'ss'; $sp = [$from, $to];
if ($type === 'product') { $sw .= " AND si.item_type <> 'Service'"; } elseif ($type === 'service') { $sw .= " AND si.item_type = 'Service'"; }
if ($cat !== '') { $sw .= ' AND p.category = ?'; $st .= 's'; $sp[] = $cat; }
$lines = an_rows($conn, "SELECT si.product_id, si.item_type, si.quantity, si.line_total, si.unit_cost, SUBSTR(s.sale_date, 1, 7) AS ym,
        p.product_name, p.product_code, p.category, si.service_name
    FROM sale_items si JOIN sales s ON s.id = si.sale_id LEFT JOIN products p ON p.id = si.product_id WHERE $sw", $st, $sp);
$months = an_months($from, $to);
$revM = ['Products' => array_fill_keys(array_keys($months), 0.0), 'Services' => array_fill_keys(array_keys($months), 0.0)];
$by = []; $catRev = []; $rev = 0.0; $cost = 0.0; $units = 0.0; $soldIds = [];
foreach ($lines as $l) {
    $isSvc = $l['item_type'] === 'Service'; $amt = (float) $l['line_total']; $q = (float) $l['quantity'];
    $c = $isSvc ? 0.0 : $q * (float) $l['unit_cost'];
    $rev += $amt; $cost += $c; if (!$isSvc) { $units += $q; $soldIds[(int) $l['product_id']] = true; }
    if (isset($revM[$isSvc ? 'Services' : 'Products'][$l['ym']])) { $revM[$isSvc ? 'Services' : 'Products'][$l['ym']] += $amt; }
    $name = $l['product_name'] ?: ($l['service_name'] ?: 'Removed offering #' . (int) $l['product_id']);
    $k = (int) $l['product_id'] . '|' . $name;
    if (!isset($by[$k])) { $by[$k] = ['name' => $name, 'code' => (string) $l['product_code'], 'type' => $isSvc ? 'Service' : 'Product', 'rev' => 0.0, 'qty' => 0.0, 'cost' => 0.0, 'n' => 0]; }
    $by[$k]['rev'] += $amt; $by[$k]['qty'] += $q; $by[$k]['cost'] += $c; $by[$k]['n']++;
    $ck = $catName($l['category']);
    if (!isset($catRev[$ck])) { $catRev[$ck] = ['rev' => 0.0, 'cost' => 0.0]; }
    $catRev[$ck]['rev'] += $amt; $catRev[$ck]['cost'] += $c;
}
uasort($catRev, function ($a, $b) { return $b['rev'] <=> $a['rev']; });
$topRev = $by; uasort($topRev, function ($a, $b) { return $b['rev'] <=> $a['rev']; }); $topRev = array_slice($topRev, 0, 10, true);
$topQty = $by; uasort($topQty, function ($a, $b) { return $b['qty'] <=> $a['qty']; }); $topQty = array_slice($topQty, 0, 10, true);
$slow = array_values(array_filter($stock, function ($r) use ($soldIds) { return $r['quantity'] > 0 && empty($soldIds[(int) $r['id']]); }));
usort($slow, function ($a, $b) { return ($b['quantity'] * $b['buying_price']) <=> ($a['quantity'] * $a['buying_price']); });
$itemRev = array_sum($revM['Products']);
$marginPct = $itemRev > 0 ? round(($itemRev - $cost) / $itemRev * 100, 1) : null;

$summary = [
    ['Stock value (buying price)', $money($sv)], ['Stock value (selling price)', $money($sellV)], ['Margin in the stock', $money($sellV - $sv)],
    ['Active products', number_format(count($stock))], ['Active services', number_format($nServices)],
    ['To reorder', number_format(count($reorder))], ['Out of stock', number_format($health['Out of stock'])],
    ['Revenue in the period', $money($rev)], ['Product units sold', number_format($units)],
    ['Gross margin on products', $marginPct === null ? '—' : $money($itemRev - $cost) . ' (' . $marginPct . '%)'],
];
$filters = [['Period', date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to))], ['Offerings', $type === 'product' ? 'Products' : ($type === 'service' ? 'Services' : 'Products and services')], ['Category', $cat !== '' ? $cat : 'All']];
$tReorder = array_map(function ($r) { return [$r['product_code'], $r['product_name'], number_format((float) $r['quantity']) . ' ' . $r['unit'], number_format((float) $r['reorder_at']), 'RWF ' . number_format(max(0, $r['quantity']) * $r['buying_price'], 0)]; }, $reorder);
$tSlow = array_map(function ($r) { return [$r['product_code'], $r['product_name'], number_format((float) $r['quantity']) . ' ' . $r['unit'], 'RWF ' . number_format($r['quantity'] * $r['buying_price'], 0)]; }, array_slice($slow, 0, 30));
$tTop = array_map(function ($x) { return [$x['name'], $x['type'], number_format($x['qty']), 'RWF ' . number_format($x['rev'], 0), $x['type'] === 'Product' && $x['rev'] > 0 ? round(($x['rev'] - $x['cost']) / $x['rev'] * 100, 1) . '%' : '—']; }, array_values($topRev));
$tables = [
    ['title' => 'Best sellers by revenue', 'columns' => ['Offering', 'Type', 'Quantity', 'Revenue', 'Margin'], 'rows' => $tTop],
    ['title' => 'Products to reorder', 'columns' => ['Code', 'Product', 'In stock', 'Reorder at', 'Stock value'], 'rows' => $tReorder],
    ['title' => 'In stock but not sold in the period', 'columns' => ['Code', 'Product', 'In stock', 'Stock value'], 'rows' => $tSlow],
];
if (($_GET['export'] ?? '') === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    an_render_pdf('RM Offerings — Analytics', $filters, $summary, an_posted_charts(), $tables, 'offerings-analytics-' . date('Ymd') . '.pdf');
}

$D = [
    'byCat' => [array_keys($byCat), array_map(function ($v) { return round($v); }, array_values($byCat))],
    'health' => [array_keys($health), array_values($health)],
    'topStock' => [array_map(function ($r) { return $r['product_name']; }, $topStock), array_map(function ($r) { return round(max(0, $r['quantity']) * $r['buying_price']); }, $topStock)],
    'months' => array_values($months), 'revP' => array_map('round', array_values($revM['Products'])), 'revS' => array_map('round', array_values($revM['Services'])),
    'topRev' => [array_column(array_values($topRev), 'name'), array_map(function ($x) { return round($x['rev']); }, array_values($topRev))],
    'topQty' => [array_column(array_values($topQty), 'name'), array_map(function ($x) { return round($x['qty'], 2); }, array_values($topQty))],
    'catRev' => [array_keys($catRev), array_map(function ($x) { return round($x['rev']); }, array_values($catRev)), array_map(function ($x) { return round($x['rev'] - $x['cost']); }, array_values($catRev))],
];
include '../../includes/header.php';
include '../../includes/sidebar.php';
$table = function (array $t) {
    echo '<div class="card border-0 shadow-sm h-100"><div class="card-body"><h6 class="mb-2">' . an_e($t['title']) . '</h6>';
    if (!$t['rows']) { echo '<div class="small text-muted">None.</div></div></div>'; return; }
    echo '<div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr>';
    foreach ($t['columns'] as $c) { echo '<th class="text-nowrap">' . an_e($c) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($t['rows'] as $r) { echo '<tr>'; foreach ($r as $c) { echo '<td>' . an_e($c) . '</td>'; } echo '</tr>'; }
    echo '</tbody></table></div></div></div>';
};
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h2 class="mb-0">Offerings Analytics</h2><div class="small text-muted">Stock now, and what sold in the period.</div></div>
    <div class="d-flex flex-wrap gap-1"><a href="index.php" class="btn btn-sm btn-outline-secondary">Back to Offerings</a><a href="reports.php" class="btn btn-sm btn-outline-secondary">Reports</a></div>
</div>
<form method="get" class="row g-2 align-items-end mb-2 small">
    <div class="col-6 col-md-2"><label class="form-label mb-0" for="anFrom">From</label><input id="anFrom" type="date" name="from" value="<?= an_e($from); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><label class="form-label mb-0" for="anTo">To</label><input id="anTo" type="date" name="to" value="<?= an_e($to); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><label class="form-label mb-0" for="anType">Offerings</label><select id="anType" name="type" class="form-select form-select-sm"><option value="">Products and services</option><option value="product" <?= $type === 'product' ? 'selected' : ''; ?>>Products</option><option value="service" <?= $type === 'service' ? 'selected' : ''; ?>>Services</option></select></div>
    <div class="col-6 col-md-3"><label class="form-label mb-0" for="anCat">Category</label><select id="anCat" name="cat" class="form-select form-select-sm"><option value="">All</option><?php foreach ($cats as $c) { ?><option <?= $c === $cat ? 'selected' : ''; ?>><?= an_e($c); ?></option><?php } ?></select></div>
    <div class="col-12 col-md-3 d-flex gap-1"><button class="btn btn-sm btn-primary">Show</button><a href="analytics.php" class="btn btn-sm btn-outline-secondary">Reset</a></div>
</form>
<div class="d-flex flex-wrap gap-1 mb-3"><?php an_pdf_buttons(); ?></div>

<div class="row g-2 mb-3 ek-figs">
<?php foreach ($summary as [$l, $v]) { ?>
    <div class="col-6 col-md-4 col-xl"><div class="card border-0 shadow-sm h-100 stat-card"><div class="card-body py-2 px-3"><div class="small text-muted"><?= an_e($l); ?></div><div class="fw-bold" style="font-size:1.05rem"><?= an_e($v); ?></div></div></div></div>
<?php } ?>
</div>
<div class="small text-muted mb-2">Stock figures are for active products now; sales figures are for paid, partly paid and credit sales in the period (cancelled sales left out). Margin = revenue − cost of the items sold.</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6"><?php an_chart_card('anByCat', 'Stock value by category', 'at buying price', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('anHealth', 'Stock health', 'active products', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('anTopStock', 'Largest stock values', 'top 10, at buying price', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('anRevM', 'Revenue by month', 'products and services', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('anTopRev', 'Best sellers by revenue', 'top 10 in the period', 320); ?></div>
    <div class="col-lg-6"><?php an_chart_card('anTopQty', 'Best sellers by quantity', 'top 10 in the period', 320); ?></div>
    <div class="col-12"><?php an_chart_card('anCatRev', 'Revenue and gross margin by category', 'in the period; services have no recorded cost, so their margin equals their revenue', 300); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php $table($tables[0]); ?></div>
    <div class="col-lg-6"><?php $table($tables[1]); ?></div>
    <div class="col-lg-6"><?php $table($tables[2]); ?></div>
</div>
<?php an_js(); ?>
<script>
(function () {
    if (typeof Chart === 'undefined') { return; }
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var rwf = function (v) { return 'RWF ' + Number(v).toLocaleString('en-US'); };
    var money = { callbacks: { label: function (c) { return (c.dataset.label ? c.dataset.label + ': ' : '') + rwf(c.parsed.x !== undefined && c.chart.options.indexAxis === 'y' ? c.parsed.x : c.parsed.y); } } };
    function hbar(id, labels, data, color, unit) {
        new Chart(document.getElementById(id), { type: 'bar', data: { labels: labels, datasets: [{ data: data, backgroundColor: color, borderRadius: 4 }] },
            options: { indexAxis: 'y', maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: unit === 'rwf' ? money : {} },
                scales: { x: { beginAtZero: true, ticks: { callback: function (v) { return unit === 'rwf' ? Number(v).toLocaleString('en-US') : v; } } }, y: { ticks: { autoSkip: false } } } } });
    }
    hbar('anByCat', D.byCat[0], D.byCat[1], '#1E2FE0', 'rwf');
    new Chart(document.getElementById('anHealth'), { type: 'doughnut', data: { labels: D.health[0], datasets: [{ data: D.health[1], backgroundColor: ['#0FA968', '#E68A1C', '#E24B4A'] }] },
        options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
    hbar('anTopStock', D.topStock[0], D.topStock[1], '#159AA8', 'rwf');
    new Chart(document.getElementById('anRevM'), { type: 'bar', data: { labels: D.months, datasets: [
            { label: 'Products', data: D.revP, backgroundColor: '#1E2FE0', borderRadius: 4 }, { label: 'Services', data: D.revS, backgroundColor: '#7C5CE0', borderRadius: 4 }] },
        options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, tooltip: money }, scales: { y: { beginAtZero: true, ticks: { callback: function (v) { return Number(v).toLocaleString('en-US'); } } } } } });
    hbar('anTopRev', D.topRev[0], D.topRev[1], '#0FA968', 'rwf');
    hbar('anTopQty', D.topQty[0], D.topQty[1], '#E68A1C', 'qty');
    new Chart(document.getElementById('anCatRev'), { type: 'bar', data: { labels: D.catRev[0], datasets: [
            { label: 'Revenue', data: D.catRev[1], backgroundColor: '#1E2FE0', borderRadius: 4 }, { label: 'Gross margin', data: D.catRev[2], backgroundColor: '#0FA968', borderRadius: 4 }] },
        options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, tooltip: money }, scales: { y: { beginAtZero: true, ticks: { callback: function (v) { return Number(v).toLocaleString('en-US'); } } } } } });
})();
</script>
<?php include '../../includes/footer.php'; ?>