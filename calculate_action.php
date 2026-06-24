<?php
/**
 * calculate_action.php
 *
 * Stateless-ish coil stepping endpoint. Since PHP requests don't persist
 * objects between calls, the FULL current state (mother coil specs +
 * remaining demand) is round-tripped from the browser on every call, the
 * optimizer is rebuilt fresh, and only ONE additional step (propose or
 * apply) is run before returning the updated state to the browser.
 *
 * Actions:
 *  - "propose": given current remaining demand, returns the next coil's
 *               auto pattern + leftover width + fill suggestions (no demand
 *               is changed).
 *  - "apply":   given the FINAL pattern (auto pattern + any user fill
 *               chosen), commits it: deducts demand, returns updated
 *               remaining demand + trim + coil summary.
 *
 * Nothing is written to the database - this is pure in-memory calculation,
 * matching the "no persistence, preview-only" requirement.
 */

require __DIR__ . '/includes/SlittingOptimizer.php';

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);

if (!$input || !isset($input['action'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$action = $input['action'];
$motherCoilWidth = (float) ($input['mother_coil_width'] ?? 0);
$motherCoilLength = (float) ($input['mother_coil_length'] ?? 0);
$remainingDemand = $input['remaining_demand'] ?? []; // { "125": 3500, "30": 1000 }

if ($motherCoilWidth <= 0 || $motherCoilLength <= 0 || empty($remainingDemand)) {
    echo json_encode(['success' => false, 'message' => 'Missing or invalid coil specs / demand']);
    exit;
}

// Normalize keys (JSON object keys arrive as strings) back to numeric.
$normalizedDemand = [];
foreach ($remainingDemand as $width => $length) {
    $normalizedDemand[(float) $width] = (float) $length;
}

$optimizer = new SlittingOptimizer($motherCoilWidth, $motherCoilLength, $normalizedDemand);

if ($action === 'propose') {
    $proposal = $optimizer->proposeNextCoil();
    echo json_encode(['success' => true, 'proposal' => $proposal]);
    exit;
}

if ($action === 'apply') {
    $finalPattern = $input['final_pattern'] ?? [];
    if (empty($finalPattern)) {
        echo json_encode(['success' => false, 'message' => 'No pattern provided to apply']);
        exit;
    }

    $applied = $optimizer->applyCoil($finalPattern);
    echo json_encode(['success' => true, 'applied' => $applied]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action']);