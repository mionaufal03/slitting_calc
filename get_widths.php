<?php
require __DIR__ . '/config/db.php';

header('Content-Type: application/json');

$productId = isset($_GET['product_id']) ? (int) $_GET['product_id'] : 0;

if ($productId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid product id']);
    exit;
}

$stmt = $conn->prepare("SELECT width_mm FROM product_widths WHERE product_id = ? ORDER BY width_mm DESC");
$stmt->bind_param('i', $productId);
$stmt->execute();
$result = $stmt->get_result();

$widths = [];
while ($row = $result->fetch_assoc()) {
    $widths[] = (float) $row['width_mm'];
}
$stmt->close();

echo json_encode(['success' => true, 'widths' => $widths]);