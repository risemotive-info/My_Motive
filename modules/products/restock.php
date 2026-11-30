<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require '../../config/db.php';
require '../../includes/business_party_helpers.php';
require '../../includes/product_unit_helpers.php';
require_once '../../includes/fund_helpers.php';
// Shared stock/Capital Fund rules (weighted-average buying price, STOCK_IN posting).
require_once '../../includes/purchase_order_helpers.php';

// Admin-only action
$isAdmin = isset($_SESSION['user_role']) && strtolower($_SESSION['user_role']) === 'admin';
if (!$isAdmin) {
    header('Location: index.php?error=' . urlencode('You do not have permission to restock products.'));
    exit;
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { header('Location: index.php?error=' . urlencode('Invalid product selected.')); exit; }

$statement = mysqli_prepare($conn, "SELECT * FROM products WHERE id = ? AND item_type = 'Item'");
mysqli_stmt_bind_param($statement, 'i', $id);
mysqli_stmt_execute($statement);
$product = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));

if (!$product) { header('Location: index.php?error=' . urlencode('Product not found, or it is a service (services have no stock).')); exit; }

$baseUnit = $product['unit'] ?: 'Piece';
$productUnits = product_units_for($conn, $id); // this product's base unit + its sub-units (Add/Edit Product)


if (isset($_POST['save'])) {
    $packQuantity = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT); // how many of the chosen unit
    $selectedUnitName = trim($_POST['unit_choice'] ?? '');

    // The chosen unit is resolved against this product's own units, so the conversion can never be
    // changed in the browser.
    $matchedUnit = null;
    foreach ($productUnits as $u) { if ($u['unit_name'] === $selectedUnitName) { $matchedUnit = $u; break; } }
    $packLabel = $matchedUnit ? $matchedUnit['unit_name'] : $baseUnit;
    $packSize = $matchedUnit ? max(1, (int) $matchedUnit['pack_size']) : 1;

    if (!$packQuantity || $packQuantity <= 0) {
        $error = 'Please enter a valid quantity.';
    } elseif (!$matchedUnit) {
        $error = 'Please select a valid unit for this product.';
    } else {
        $baseQuantity = $packQuantity * $packSize;
        $packSummary = $packQuantity . ' x ' . $packLabel . ($packSize > 1 ? ' (' . $packSize . ' ' . $baseUnit . ' each)' : '');

        try {
            // Only the quantity changes. No purchase, no Purchase Order, no Capital Fund posting.
            $update = mysqli_prepare($conn, 'UPDATE products SET quantity = quantity + ? WHERE id = ? AND item_type = \'Item\'');
            mysqli_stmt_bind_param($update, 'ii', $baseQuantity, $id);
            if (!mysqli_stmt_execute($update)) {
                throw new Exception(mysqli_error($conn));
            }
            header('Location: index.php?success=' . urlencode(
                $packSummary . ' = ' . number_format($baseQuantity) . ' ' . $baseUnit . ' added to ' . $product['product_name'] . '.'));
            exit;
        } catch (Throwable $e) {
            error_log('restock failed for product #' . $id . ': ' . $e->getMessage());
            $error = 'Unable to update the stock. Nothing was saved.';
        }
    }
}

include '../../includes/header.php';
include '../../includes/sidebar.php';

$modal_icon = 'bi-box-arrow-in-down';
$modal_title = 'Restock Product';
$modal_subtitle = 'Add quantity to the current stock.';
$h = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
?>

<div class="rm-modal-backdrop">
    <div class="rm-modal">
        <?php include '../../includes/model_header.php'; ?>

        <div class="rm-modal-body">
            <div class="d-flex align-items-center justify-content-between mb-3 p-3" style="background:#F8FAFC; border-radius:12px;">
                <div>
                    <div class="fw-semibold"><?= $h($product['product_name']); ?></div>
                    <div class="text-muted small">Code: <?= $h($product['product_code']); ?></div>
                </div>
                <div class="text-end">
                    <div class="text-muted small">Current stock</div>
                    <div class="fw-bold fs-5"><?= number_format((int) $product['quantity']); ?> <?= $h($baseUnit); ?></div>
                    <div class="text-muted small">Avg. buying price: RWF <?= number_format((float) $product['buying_price'], 2); ?> per <?= $h($baseUnit); ?></div>
                </div>
            </div>

            <?php if (isset($error)) { ?>
            <div class="alert alert-danger d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; background:var(--accent-red-bg); color:var(--accent-red); font-size:13px; padding:10px 14px;">
                <i class="bi bi-exclamation-circle-fill"></i>
                <?= $h($error); ?>
            </div>
            <?php } ?>

                        <form method="POST" id="restockForm">
                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-muted">Adding As</label>
                        <select name="unit_choice" id="unitChoice" class="form-select rm-input" required data-no-search>
                            <?php foreach ($productUnits as $u) { ?>
                            <option value="<?= $h($u['unit_name']); ?>" data-size="<?= max(1, (int) $u['pack_size']); ?>" <?= ($_POST['unit_choice'] ?? '') === $u['unit_name'] ? 'selected' : ''; ?>>
                                <?= $h($u['unit_name']); ?><?= $u['pack_size'] > 1 ? ' (' . (int) $u['pack_size'] . ' ' . $h($baseUnit) . ' each)' : ''; ?>
                            </option>
                            <?php } ?>
                        </select>
                        <?php if (count($productUnits) <= 1) { ?>
                        <small class="text-muted">Only the base unit is set up for this product. <a href="edit.php?id=<?= (int) $id; ?>">Add sub-units (Carton, Box, etc.) here</a>.</small>
                        <?php } ?>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-muted">Quantity to add (<span id="qtyUnitLabel"><?= $h($baseUnit); ?></span>)</label>
                        <input type="number" name="quantity" id="qtyInput" class="form-control rm-input" min="1" step="1" value="<?= $h($_POST['quantity'] ?? ''); ?>" required>
                    </div>
                </div>

                <div id="restockSummary" class="small mb-3 p-2" style="background:#EEF3FF; border-radius:8px; display:none;"></div>

                <div class="d-grid gap-2 d-md-flex justify-content-end mt-4">
                    <button type="submit" name="save" class="rm-btn rm-btn-primary">
                        <i class="bi bi-check-circle-fill me-2"></i>Add Stock
                    </button>
                    <a href="index.php" class="rm-btn rm-btn-secondary">
                        <i class="bi bi-x-circle-fill me-2"></i>Cancel
                    </a>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var BASE = <?= json_encode($baseUnit, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var CURRENT = <?= (int) $product['quantity']; ?>;
    var unitChoice = document.getElementById('unitChoice'), qty = document.getElementById('qtyInput');
    var summary = document.getElementById('restockSummary'), qtyLabel = document.getElementById('qtyUnitLabel');
    function sync() {
        var opt = unitChoice.options[unitChoice.selectedIndex];
        var name = opt ? opt.value : BASE, size = opt ? parseInt(opt.getAttribute('data-size') || '1', 10) : 1;
        qtyLabel.textContent = name;
        var q = parseInt(qty.value || '0', 10);
        if (!(q > 0)) { summary.style.display = 'none'; return; }
        var baseQty = q * size;
        summary.innerHTML = '<strong>' + q.toLocaleString() + ' ' + name + (size > 1 ? ' × ' + size + ' = ' + baseQty.toLocaleString() + ' ' + BASE : '') + '</strong>'
            + ' &nbsp;·&nbsp; New stock: <strong>' + (CURRENT + baseQty).toLocaleString() + ' ' + BASE + '</strong>';
        summary.style.display = '';
    }
    [unitChoice, qty].forEach(function (el) { el.addEventListener('input', sync); el.addEventListener('change', sync); });
    sync();
})();
</script>

<?php include '../../includes/footer.php'; ?>