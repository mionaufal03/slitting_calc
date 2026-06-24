<?php
/**
 * settings_action.php
 *
 * AJAX handler for product and product-width CRUD operations used by
 * settings.php. All mutations go through here; settings.php only renders.
 *
 * Actions:
 *  - add_product       { product_code }
 *  - delete_product    { product_id }            (cascades widths via FK)
 *  - rename_product     { product_id, product_code }
 *  - add_width         { product_id, width_mm }
 *  - delete_width      { width_id }
 */

require __DIR__ . '/config/db.php';

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);

if (!$input || !isset($input['action'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$action = $input['action'];

try {
    switch ($action) {

        case 'add_product': {
            $code = trim($input['product_code'] ?? '');
            if ($code === '') {
                echo json_encode(['success' => false, 'message' => 'Product code is required']);
                exit;
            }

            $stmt = $conn->prepare("INSERT INTO products (product_code) VALUES (?)");
            $stmt->bind_param('s', $code);

            if (!$stmt->execute()) {
                if ($conn->errno === 1062) { // duplicate unique key
                    echo json_encode(['success' => false, 'message' => 'Product code already exists']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to add product']);
                }
                exit;
            }

            echo json_encode(['success' => true, 'product_id' => $conn->insert_id, 'product_code' => $code]);
            break;
        }

        case 'rename_product': {
            $productId = (int) ($input['product_id'] ?? 0);
            $code = trim($input['product_code'] ?? '');
            if ($productId <= 0 || $code === '') {
                echo json_encode(['success' => false, 'message' => 'Invalid product or code']);
                exit;
            }

            $stmt = $conn->prepare("UPDATE products SET product_code = ? WHERE id = ?");
            $stmt->bind_param('si', $code, $productId);

            if (!$stmt->execute()) {
                if ($conn->errno === 1062) {
                    echo json_encode(['success' => false, 'message' => 'Product code already exists']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to rename product']);
                }
                exit;
            }

            echo json_encode(['success' => true]);
            break;
        }

        case 'delete_product': {
            $productId = (int) ($input['product_id'] ?? 0);
            if ($productId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid product']);
                exit;
            }

            $stmt = $conn->prepare("DELETE FROM products WHERE id = ?");
            $stmt->bind_param('i', $productId);
            $stmt->execute(); // product_widths rows cascade via FK ON DELETE CASCADE

            echo json_encode(['success' => true]);
            break;
        }

        case 'add_width': {
            $productId = (int) ($input['product_id'] ?? 0);
            $widthMm = (float) ($input['width_mm'] ?? 0);

            if ($productId <= 0 || $widthMm <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid product or width']);
                exit;
            }

            // Prevent exact duplicate widths on the same product
            $check = $conn->prepare("SELECT id FROM product_widths WHERE product_id = ? AND width_mm = ?");
            $check->bind_param('id', $productId, $widthMm);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                echo json_encode(['success' => false, 'message' => 'This width already exists for this product']);
                exit;
            }

            $stmt = $conn->prepare("INSERT INTO product_widths (product_id, width_mm) VALUES (?, ?)");
            $stmt->bind_param('id', $productId, $widthMm);
            $stmt->execute();

            echo json_encode(['success' => true, 'width_id' => $conn->insert_id, 'width_mm' => $widthMm]);
            break;
        }

        case 'delete_width': {
            $widthId = (int) ($input['width_id'] ?? 0);
            if ($widthId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid width']);
                exit;
            }

            $stmt = $conn->prepare("DELETE FROM product_widths WHERE id = ?");
            $stmt->bind_param('i', $widthId);
            $stmt->execute();

            echo json_encode(['success' => true]);
            break;
        }

        default:
            echo json_encode(['success' => false, 'message' => 'Unknown action']);
    }
} catch (mysqli_sql_exception $e) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}