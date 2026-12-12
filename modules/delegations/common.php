<?php
/**
 * NEW FILE: modules/delegations/common.php — shared by the Delegations pages.
 * Permissions (Roles & Permissions, module delegations):
 *   view (Tasker directory, comparison) · create (delegate a sale, record completion) · approve (approve delegations,
 *   costs, completion) · taskers (Tasker profiles, services, rates, offering settings) · finance (record and verify
 *   payments, reconcile) · quality (investigate service issues, findings, recoveries, Tasker incentives) ·
 *   reports (Delegation Reports, management KPIs, staff delegation performance, internalization analysis) ·
 *   settings (weights, profit-sharing basis, follow-up periods). Every employee with "create" can REPORT an issue.
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/dl_helpers.php';
require_once __DIR__ . '/../../includes/dl_workflow.php';
require_once __DIR__ . '/../../includes/dl_quality.php';
require_role(['Admin', 'Manager', 'Employee']);
dlq_ensure($conn);
try { dl_monitor($conn); } catch (Throwable $e) { error_log('dl_monitor: ' . $e->getMessage()); } // follow-ups, reminders, missed deadlines (every 10 min at most)

function dlc(mysqli $conn, string $a): bool { return access_can('delegations.' . $a, $conn); }
function dl_require(mysqli $conn, string $a): void
{
    if (!dlc($conn, $a)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
}
function dl_csrf_field(): string { if (empty($_SESSION['dl_csrf'])) { $_SESSION['dl_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['dl_csrf'] . '">'; }
function dl_csrf_ok(): bool { return isset($_POST['csrf'], $_SESSION['dl_csrf']) && hash_equals($_SESSION['dl_csrf'], (string) $_POST['csrf']); }
function dl_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function dl_users(mysqli $conn): array { return array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users'), MYSQLI_ASSOC), 'names', 'id'); }

function dl_tabs(mysqli $conn, string $active, string $title, string $right = ''): void
{
    // CHANGED (spec 20, Task 4): the 16 sections were one line that scrolled sideways with no visible scrollbar, so the
    // last ones (Performance, Reports, Internalization, Unavailable requests, Settings…) were hidden. They are now in
    // groups that wrap onto the next line, all visible; on a phone a "Section" menu lists them all.
    $groups = [
        'Work' => [['index.php', 'Overview', 'view'], ['list.php', 'Delegations', 'view'], ['suggestions.php', 'Suggestions', 'view'], ['lost.php', 'Unavailable requests', 'view']],
        'RM Taskers' => [['taskers.php', 'RM Taskers', 'view'], ['offerings.php', 'Services & Taskers', 'view'], ['agreements.php', 'Agreements', 'view'], ['compare.php', 'Compare', 'view']],
        'Money' => [['payments.php', 'Payments', 'finance'], ['disputes.php', 'Payment disputes', 'finance']],
        'Quality' => [['issues.php', 'Quality & issues', 'view'], ['performance.php', 'Performance', 'view']],
        'Insight' => [['analytics.php', 'Analytics', 'reports'], ['reports.php', 'Reports', 'reports'], ['staff.php', 'Staff delegation', 'reports'], ['internal.php', 'Internalization', 'reports']],
        'Setup' => [['settings.php', 'Settings', 'settings']],
    ];
    $can = function ($p) use ($conn) { return dlc($conn, $p) || ($p === 'finance' && dlc($conn, 'approve')); };
    echo '<style>.dl-nav{display:flex;flex-wrap:wrap;gap:6px 14px;border-bottom:1px solid #E4E7EF;padding-bottom:8px;margin-bottom:14px}.dl-grp{display:flex;flex-wrap:wrap;align-items:center;gap:2px}
        .dl-grp .g{font-size:10.5px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#8A90A3;margin-right:4px}.dl-nav a{padding:4px 9px;font-size:13px;color:#4B5263;text-decoration:none;border-radius:6px;white-space:nowrap}
        .dl-nav a:hover{background:#F1F3FA}.dl-nav a.on{background:#E8EDFD;color:#1E2FE0;font-weight:600}.dl-sel{display:none}@media (max-width:767.98px){.dl-nav{display:none}.dl-sel{display:block;margin-bottom:12px}}
        .dl-tbl td,.dl-tbl th{font-size:13px;vertical-align:middle}.dl-st{font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;white-space:nowrap;background:#F1F2F6;color:#4B5263}
        .dl-ok{background:#E1F7EE;color:#0B7A50}.dl-warn{background:#FFF1E0;color:#A04D00}.dl-bad{background:#FCEAEA;color:#B42318}.dl-blue{background:#E8EDFD;color:#1E2FE0}.dl-gold{background:#FFF4D6;color:#8A5A00}
        .dl-kpi{border:1px solid #EEF1F8;border-radius:12px;padding:10px 12px;background:#fff}.dl-kpi .v{font-size:18px;font-weight:700;color:#1E2333}.dl-kpi .l{font-size:12px;color:#6B7280}</style>';
    // CHANGED: "Delegate a sale" is on every Delegations page (it was only on the Delegations list).
    if (dlc($conn, 'create') && strpos($right, 'new.php') === false && $title !== 'Delegate a sale') { $right = '<div class="d-flex flex-wrap gap-2">' . $right . '<a href="new.php" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg"></i> Delegate a sale</a></div>'; }
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2"><div><h3 class="mb-0">' . dl_e($title) . '</h3><div class="small text-muted">Delegations · serve customers through qualified RM Taskers</div></div>' . $right . '</div>';
    echo '<div class="dl-nav" role="navigation" aria-label="Delegations sections">';
    $opts = '';
    foreach ($groups as $g => $tabs) {
        $tabs = array_values(array_filter($tabs, function ($t) use ($can) { return $can($t[2]); }));
        if (!$tabs) { continue; }
        echo '<div class="dl-grp"><span class="g">' . dl_e($g) . '</span>';
        $opts .= '<optgroup label="' . dl_e($g) . '">';
        foreach ($tabs as [$f, $l]) {
            echo '<a href="' . $f . '" class="' . ($f === $active ? 'on' : '') . '"' . ($f === $active ? ' aria-current="page"' : '') . '>' . dl_e($l) . '</a>';
            $opts .= '<option value="' . $f . '"' . ($f === $active ? ' selected' : '') . '>' . dl_e($l) . '</option>';
        }
        echo '</div>';
        $opts .= '</optgroup>';
    }
    echo '</div>';
    echo '<div class="dl-sel"><label class="small text-muted mb-1" for="dlSection">Section</label><select id="dlSection" class="form-select form-select-sm" onchange="if(this.value){location.href=this.value;}">' . ($active === '' || strpos($opts, ' selected') === false ? '<option value="">Choose a section</option>' : '') . $opts . '</select></div>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . dl_e($_GET[$k]) . '</div>'; } }
}

/**
 * NEW: what must be in place before a sale can be delegated, and whether it is. A service is delegated only when it is
 * marked External Only, or Delegatable with delegation allowed (every service starts as Internal), and an active RM
 * Tasker offers it at an agreed rate.
 */
function dl_setup(mysqli $conn): array
{
    $taskers = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM dl_taskers t JOIN business_parties bp ON bp.id = t.party_id WHERE bp.type = 'Tasker' AND t.status = 'Active'"))[0];
    $services = mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name FROM dl_offering_settings s JOIN products p ON p.id = s.product_id WHERE p.is_active = 1
        AND (s.fulfilment = 'External Only' OR (s.fulfilment = 'Delegatable' AND s.delegation_allowed = 1)) ORDER BY p.product_name"), MYSQLI_ASSOC);
    $covered = array_values(array_filter($services, function ($r) use ($conn) { return (bool) dl_candidates($conn, (int) $r['id'])['eligible']; }));
    return ['taskers' => $taskers, 'services' => $services, 'covered' => $covered, 'ready' => $taskers > 0 && $services && $covered];
}

/** NEW: the setup checklist, shown when nothing can be delegated yet. */
function dl_setup_html(mysqli $conn, array $s): string
{
    $canSet = dlc($conn, 'taskers');
    $step = function (bool $ok, string $txt, string $link, string $btn) use ($canSet) {
        return '<li class="mb-1"><span class="dl-st ' . ($ok ? 'dl-ok' : 'dl-warn') . '">' . ($ok ? 'Done' : 'To do') . '</span> ' . $txt
            . (!$ok ? ($canSet ? ' <a href="' . $link . '" class="btn btn-outline-primary btn-sm py-0 ms-1">' . $btn . '</a>' : ' <span class="text-muted">(ask an Administrator)</span>') : '') . '</li>';
    };
    return '<div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #1E2FE0!important"><div class="card-body py-2 small"><div class="fw-semibold mb-1">Before a sale can be delegated</div><ol class="ps-3 mb-1">'
        . $step($s['taskers'] > 0, 'Register at least one active RM Tasker' . ($s['taskers'] ? ' (' . $s['taskers'] . ' active)' : ''), 'tasker_edit.php', 'Add an RM Tasker')
        . $step((bool) $s['services'], 'Mark the services RISE MOTIVE gives to Taskers as <b>External Only</b> (always a Tasker) or <b>Delegatable</b> with delegation allowed. Every service starts as <i>Internal</i>, which never asks for a Tasker' . ($s['services'] ? ' (' . count($s['services']) . ' service' . (count($s['services']) === 1 ? '' : 's') . ')' : ''), 'offerings.php', 'Services & Taskers')
        . $step((bool) $s['covered'], 'Give those services to the Taskers who can do them, with their percentage' . ($s['services'] && count($s['covered']) < count($s['services']) ? ' (' . (count($s['services']) - count($s['covered'])) . ' service(s) have no Tasker yet)' : ''), 'offerings.php', 'Services & Taskers')
        . '</ol><div class="text-muted">Then sell the service as usual: the sale shows a <b>Delegate</b> button (Sales list), and "Delegate a sale" lists every sale waiting for a Tasker.</div></div></div>';
}

function dl_status_chip(string $s): string
{
    $c = ['Active' => 'dl-ok', 'Available' => 'dl-ok', 'Inactive' => '', 'Limited' => 'dl-warn', 'Suspended' => 'dl-bad', 'Unavailable' => 'dl-bad'][$s] ?? '';
    return '<span class="dl-st ' . $c . '">' . dl_e($s) . '</span>';
}