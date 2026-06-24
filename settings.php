<?php require __DIR__ . '/config/db.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Settings - Products & Widths</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
    body { background:#f4f6f9; }
    .card { border-radius: 0.6rem; }
    .width-chip {
        display:inline-flex; align-items:center; gap:6px;
        background:#e9ecef; border-radius: 999px; padding:4px 10px 4px 12px;
        font-size:0.85rem; margin:3px 4px 3px 0;
    }
    .width-chip .del-width-btn {
        cursor:pointer; color:#dc3545; font-weight:bold; line-height:1;
        border:none; background:none; padding:0 2px;
    }
    .product-row:hover { background:#fafbfc; }
    .add-width-form input { max-width: 110px; }
</style>
</head>
<body>
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="mb-0">Settings - Products &amp; Allowed Widths</h3>
        <a href="calculator.php" class="btn btn-outline-secondary btn-sm">&larr; Back to Calculator</a>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <h6 class="mb-3">Add New Product</h6>
            <div class="row g-2">
                <div class="col-auto">
                    <input type="text" id="newProductCode" class="form-control" placeholder="e.g. DS-9090" style="width:220px;">
                </div>
                <div class="col-auto">
                    <button id="addProductBtn" class="btn btn-primary">Add Product</button>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-body">
            <h6 class="mb-3">Existing Products</h6>
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th style="width:220px;">Product Code</th>
                        <th>Allowed Widths (mm)</th>
                        <th style="width:90px;"></th>
                    </tr>
                </thead>
                <tbody id="productsTableBody">
                    <tr><td colspan="3" class="text-muted">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
async function postAction(payload) {
    const res = await fetch('settings_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    return res.json();
}

let productsData = []; // [{id, product_code, widths: [{id, width_mm}]}]

async function loadProducts() {
    const res = await fetch('get_products_with_widths.php');
    const data = await res.json();
    if (!data.success) {
        Swal.fire('Error', data.message || 'Failed to load products.', 'error');
        return;
    }
    productsData = data.products;
    renderProductsTable();
}

function renderProductsTable() {
    const tbody = document.getElementById('productsTableBody');

    if (productsData.length === 0) {
        tbody.innerHTML = '<tr><td colspan="3" class="text-muted">No products yet. Add one above.</td></tr>';
        return;
    }

    tbody.innerHTML = productsData.map(p => {
        const chips = p.widths.map(w => `
            <span class="width-chip">
                ${w.width_mm} mm
                <button type="button" class="del-width-btn" onclick="deleteWidth(${w.id}, '${escapeHtml(p.product_code)}', ${w.width_mm})" title="Remove width">&times;</button>
            </span>
        `).join('') || '<span class="text-muted small">No widths added</span>';

        return `
            <tr class="product-row" data-product-id="${p.id}">
                <td>
                    <input type="text" class="form-control form-control-sm product-code-input"
                        value="${escapeHtml(p.product_code)}" data-product-id="${p.id}" data-original="${escapeHtml(p.product_code)}">
                </td>
                <td>
                    <div class="mb-2">${chips}</div>
                    <div class="d-flex gap-2 add-width-form">
                        <input type="number" step="0.01" class="form-control form-control-sm new-width-input" placeholder="Width mm">
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="addWidth(${p.id}, this)">+ Add Width</button>
                    </div>
                </td>
                <td class="text-end">
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteProduct(${p.id}, '${escapeHtml(p.product_code)}')">Delete</button>
                </td>
            </tr>
        `;
    }).join('');

    // Rename on blur (only fires the request if the value actually changed)
    document.querySelectorAll('.product-code-input').forEach(input => {
        input.addEventListener('blur', async () => {
            const newCode = input.value.trim();
            const original = input.dataset.original;
            const productId = input.dataset.productId;

            if (newCode === '' || newCode === original) {
                input.value = original;
                return;
            }

            const result = await postAction({ action: 'rename_product', product_id: productId, product_code: newCode });
            if (!result.success) {
                Swal.fire('Error', result.message || 'Failed to rename product.', 'error');
                input.value = original;
                return;
            }
            input.dataset.original = newCode;
            await loadProducts();
        });
    });
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

document.getElementById('addProductBtn').addEventListener('click', async () => {
    const input = document.getElementById('newProductCode');
    const code = input.value.trim();

    if (code === '') {
        Swal.fire('Missing code', 'Please enter a product code.', 'warning');
        return;
    }

    const result = await postAction({ action: 'add_product', product_code: code });
    if (!result.success) {
        Swal.fire('Error', result.message || 'Failed to add product.', 'error');
        return;
    }

    input.value = '';
    await loadProducts();
    Swal.fire({ icon: 'success', title: 'Product added', timer: 1200, showConfirmButton: false });
});

async function deleteProduct(productId, productCode) {
    const confirm = await Swal.fire({
        title: `Delete "${productCode}"?`,
        text: 'This will also delete all allowed widths for this product. This cannot be undone.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#dc3545'
    });

    if (!confirm.isConfirmed) return;

    const result = await postAction({ action: 'delete_product', product_id: productId });
    if (!result.success) {
        Swal.fire('Error', result.message || 'Failed to delete product.', 'error');
        return;
    }
    await loadProducts();
}

async function addWidth(productId, btnEl) {
    const row = btnEl.closest('tr');
    const input = row.querySelector('.new-width-input');
    const widthMm = parseFloat(input.value);

    if (!widthMm || widthMm <= 0) {
        Swal.fire('Invalid width', 'Please enter a width greater than 0.', 'warning');
        return;
    }

    const result = await postAction({ action: 'add_width', product_id: productId, width_mm: widthMm });
    if (!result.success) {
        Swal.fire('Error', result.message || 'Failed to add width.', 'error');
        return;
    }

    input.value = '';
    await loadProducts();
}

async function deleteWidth(widthId, productCode, widthMm) {
    const confirm = await Swal.fire({
        title: `Remove ${widthMm}mm from ${productCode}?`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Remove',
        confirmButtonColor: '#dc3545'
    });

    if (!confirm.isConfirmed) return;

    const result = await postAction({ action: 'delete_width', width_id: widthId });
    if (!result.success) {
        Swal.fire('Error', result.message || 'Failed to remove width.', 'error');
        return;
    }
    await loadProducts();
}

loadProducts();
</script>
</body>
</html>