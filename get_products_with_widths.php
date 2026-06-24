<?php
require __DIR__ . '/config/db.php';

header('Content-Type: application/json');

$products = [];
$indexById = [];

$result = $conn->query(
    "SELECT p.id AS product_id, p.product_code,
            pw.id AS width_id, pw.width_mm
     FROM products p
     LEFT JOIN product_widths pw ON pw.product_id = p.id
     ORDER BY p.product_code ASC, pw.width_mm DESC"
);

while ($row = $result->fetch_assoc()) {
    $pid = (int) $row['product_id'];

    if (!isset($indexById[$pid])) {
        $indexById[$pid] = [
            'id'           => $pid,
            'product_code' => $row['product_code'],
            'widths'       => [],
        ];
        $products[] = &$indexById[$pid];
    }

    if ($row['width_id'] !== null) {
        $indexById[$pid]['widths'][] = [
            'id'       => (int) $row['width_id'],
            'width_mm' => (float) $row['width_mm'],
        ];
    }
}

echo json_encode(['success' => true, 'products' => array_values($indexById)]);