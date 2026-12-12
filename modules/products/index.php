<?php
require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); /* CHANGED: one staff session (RMSTAFF) */
require '../../config/db.php';
require '../../includes/stock_rules.php'; // one shared low-stock rule (per-product reorder level, else the default)
$pageSearchScope = 'products'; // tells the topbar search what module we're in
require '../../includes/pagination.php';
include '../../includes/header.php';
include '../../includes/sidebar.php';

define('PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)

$isAdmin = isset($_SESSION['user_role']) && strtolower($_SESSION['user_role']) === 'admin';
$canManagePurchaseOrders = in_array(current_user_role(), ['Admin', 'Manager'], true);

$currentPage = get_current_page();
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) AS c FROM products'))['c'];
$totalPages = max(1, (int) ceil($totalRows / PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * PER_PAGE;

$result = mysqli_query($conn, "SELECT * FROM products ORDER BY item_type, product_name ASC LIMIT " . PER_PAGE . " OFFSET " . $offset);
$lowStockCount = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM products WHERE item_type = 'Item' AND quantity <= " . stock_reorder_level_sql() . " AND is_active = 1"))['c'];

// Total value of current stock, based on Buying Price. Only active, physical
// Products carry stock — Services are excluded since they have no quantity.
$stockValueRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(quantity * buying_price), 0) AS stock_value
    FROM products WHERE item_type = 'Item' AND is_active = 1"));
$totalStockValue = (float) $stockValueRow['stock_value'];

// CHANGED (Task 2 A): the database keeps the value 'Item' (so no existing record, sale or report
// changes), but everywhere on screen it is called "Product".
function offering_type_label(string $type): string { return $type === 'Service' ? 'Service' : 'Product'; }
?>

<?php if (isset($_GET['success'])) { ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php } ?>
<?php if (isset($_GET['error'])) { ?>
<!-- NEW: error messages were not shown on this page. -->
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php } ?>

<!-- CHANGED: the title and the buttons wrap onto a second line when the screen is narrow (nothing runs off the edge). -->
<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <h2 class="mb-0" style="white-space:nowrap;">Products &amp; Services</h2>
    <div class="d-flex flex-wrap gap-2">
        <a href="../purchases/index.php" class="rm-btn rm-btn-secondary rm-btn-sm"><i class="bi bi-clock-history me-1"></i>Purchase History</a>
        <?php if ($canManagePurchaseOrders) { ?>
        <a href="../purchase_orders/index.php" class="rm-btn rm-btn-secondary rm-btn-sm"><i class="bi bi-clipboard-check me-1"></i>Purchase Orders</a>
        <a href="analytics.php" class="rm-btn rm-btn-secondary rm-btn-sm"><i class="bi bi-graph-up me-1"></i>Analytics</a><!-- NEW (spec 20, Task 3 A) -->
        <a href="reports.php" class="rm-btn rm-btn-secondary rm-btn-sm"><i class="bi bi-bar-chart-fill me-1"></i>Reports</a>
        <?php } ?>
        <?php if ($isAdmin) { ?>
        <a href="create.php" class="rm-btn rm-btn-primary rm-btn-sm">+ Add Product or Service</a>
        <?php } ?>
    </div>
</div>

<!-- CHANGED (spec 20, Task 3 A): a compact Total Stock Value card (was a large box); same figure, clearer on every screen -->
<div class="d-flex flex-wrap gap-2 mb-3">
    <div class="border rounded-3 bg-white px-3 py-2 d-flex align-items-center gap-2" style="border-color:#C9CEF5 !important; max-width:100%;">
        <i class="bi bi-box-seam text-primary" aria-hidden="true"></i>
        <div class="lh-sm">
            <div class="text-muted" style="font-size:.75rem;">Total stock value <span title="Buying price of active products in stock" class="text-muted">· at buying price</span></div>
            <div class="fw-bold text-primary text-nowrap" style="font-size:1.05rem;">RWF <?= number_format($totalStockValue, 2); ?></div>
        </div>
    </div>
</div>

<?php if ($lowStockCount > 0) { ?>
<div class="alert alert-warning d-flex align-items-center justify-content-between gap-2 mb-4" style="border-radius:10px;">
    <span><i class="bi bi-exclamation-triangle-fill"></i> <?= (int) $lowStockCount; ?> product<?= $lowStockCount == 1 ? '' : 's'; ?> at or below <?= $lowStockCount == 1 ? 'its' : 'their'; ?> reorder level.</span>
    <?php if ($canManagePurchaseOrders) { ?>
    <a href="../purchase_orders/create.php?from_low_stock=1" class="rm-btn rm-btn-warning rm-btn-sm">Create Purchase Order</a>
    <?php } ?>
</div>
<?php } ?>

<div class="card shadow">
<div class="card-body">
<!-- Live-search wires up against this container: it caches this exact markup
     on page load and swaps it out for filtered results as you type in the
     topbar search box, restoring it when the box is cleared. -->
<div id="pageResultsContainer">
<div class="table-responsive">
<table class="table table-bordered table-hover align-middle mb-0" style="font-size:14px;">
<tr>
    <th>No.</th><th>Type</th><th>Name</th><th>Code</th><th>Quantity</th><th>Unit</th><th>Buying Price</th><th>Selling Price</th><th>Status</th><th>Action</th>
</tr>
<?php if (mysqli_num_rows($result) === 0) { ?><tr><td colspan="10" class="text-center text-muted py-4">No products or services yet.</td></tr><?php } ?>
<?php $rowNumber = $offset + 1; ?>
<?php // NEW (Delegations): how each offering is fulfilled (Internal / Delegatable / External Only / Not Available)
$dlFulfil = []; try { $dlR = mysqli_query($conn, 'SELECT product_id, fulfilment FROM dl_offering_settings'); if ($dlR) { foreach (mysqli_fetch_all($dlR, MYSQLI_NUM) as [$dlP, $dlF]) { $dlFulfil[(int) $dlP] = $dlF; } } } catch (Throwable $e) { $dlFulfil = []; } ?>
<?php while ($row = mysqli_fetch_assoc($result)) { $isService = $row['item_type'] === 'Service'; ?>
<tr>
    <td><?= $rowNumber++; ?></td>
    <td><span class="badge <?= $isService ? 'bg-success text-white' : 'bg-primary'; ?>"><?= offering_type_label($row['item_type']); ?></span><?php if (($dlFulfil[(int) $row['id']] ?? 'Internal') !== 'Internal') { ?> <a href="../delegations/offering.php?id=<?= (int) $row['id']; ?>" class="badge text-decoration-none" style="background:#FFF4D6;color:#8A5A00;font-weight:600"><?= htmlspecialchars($dlFulfil[(int) $row['id']], ENT_QUOTES, 'UTF-8'); ?></a><?php } ?></td>
    <td><?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars($row['product_code'], ENT_QUOTES, 'UTF-8'); ?></td>
    <td>
        <?php if ($isService) { ?>
            <span class="text-muted">—</span>
        <?php } else { ?>
            <?= (int) $row['quantity']; ?>
            <?php $rowLevel = (int) ($row['reorder_level'] ?? 0) > 0 ? (int) $row['reorder_level'] : STOCK_DEFAULT_REORDER_LEVEL; ?>
            <?php if ($row['quantity'] <= $rowLevel) { ?>
                <span class="badge bg-warning text-dark ms-1">Low Stock</span>
            <?php } ?>
        <?php } ?>
    </td>
    <td><?= $isService ? '<span class="text-muted">—</span>' : htmlspecialchars($row['unit'] ?? 'Pieces', ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= $isService ? '<span class="text-muted">—</span>' : 'RWF ' . number_format($row['buying_price'], 2); ?></td>
    <td>RWF <?= number_format($row['selling_price'], 2); ?></td>
    <td>
        <?php if ($row['is_active']) { ?>
            <span class="badge bg-success">Active</span>
        <?php } else { ?>
            <span class="badge bg-danger">Inactive</span>
        <?php } ?>
    </td>
    <td class="text-nowrap" style="width:1%;">
        <a href="view.php?id=<?= (int) $row['id']; ?>" class="rm-btn rm-btn-info rm-btn-sm">View</a>
        <?php if ($isAdmin) { ?>
        <a href="edit.php?id=<?= (int) $row['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">Edit</a>
        <?php if (!$isService) { ?>
        <a href="restock.php?id=<?= (int) $row['id']; ?>" class="rm-btn rm-btn-success rm-btn-sm"><i class="bi bi-box-arrow-in-down"></i> Restock</a>
        <?php } ?>
        <a href="delete.php?id=<?= (int) $row['id']; ?>" class="rm-btn <?= $row['is_active'] ? 'rm-btn-danger' : 'rm-btn-success'; ?> rm-btn-sm" onclick="return confirm('<?= $row['is_active'] ? 'Deactivate this?' : 'Reactivate this?'; ?>')"><?= $row['is_active'] ? 'Deactivate' : 'Activate'; ?></a>
        <?php } ?>
    </td>
</tr>
<?php } ?>
</table>
</div>
</div>
<div id="pageResultsPagination">
<?php render_pagination($currentPage, $totalPages); ?>
</div>
</div>
</div>

<?php include '../../includes/footer.php'; ?>