<?php require __DIR__ . '/config/db.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Slitting Optimization Calculator</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
    body { background:#f4f6f9; }
    .card { border-radius: 0.6rem; }
    .coil-card { border-left: 4px solid #0d6efd; }
    .trim-badge { font-size: 0.85rem; }
    .demand-row input { max-width: 160px; }
    table.pattern-table th, table.pattern-table td { vertical-align: middle; }
    .remaining-positive { color:#dc3545; font-weight:600; }
    .remaining-done { color:#198754; font-weight:600; }
</style>
</head>
<body>
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="mb-0">Slitting Optimization Calculator</h3>
        <a href="settings.php" class="btn btn-outline-secondary btn-sm">Settings</a>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Product</label>
                    <select id="productSelect" class="form-select">
                        <option value="">-- Select Product --</option>
                        <?php
                        $res = $conn->query("SELECT id, product_code FROM products ORDER BY product_code");
                        while ($row = $res->fetch_assoc()) {
                            echo "<option value=\"{$row['id']}\">" . htmlspecialchars($row['product_code']) . "</option>";
                        }
                        ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Mother Coil Width (mm)</label>
                    <input type="number" id="motherCoilWidth" class="form-control" step="0.01" placeholder="e.g. 905">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Mother Coil Length (m)</label>
                    <input type="number" id="motherCoilLength" class="form-control" step="0.01" placeholder="e.g. 500">
                </div>
            </div>

            <div id="demandSection" class="mt-4" style="display:none;">
                <label class="form-label fw-semibold">Order Demand per Width (target total length, meters)</label>
                <div id="demandInputs"></div>
            </div>

            <div class="mt-4">
                <button id="startBtn" class="btn btn-primary" disabled>Start Calculation</button>
                <button id="resetBtn" class="btn btn-outline-secondary">Reset</button>
            </div>
        </div>
    </div>

    <div id="summaryBar" class="mb-4 d-none"></div>

    <div id="coilsContainer"></div>

    <div id="leftoverModalHost"></div>
</div>

<script>
const productSelect = document.getElementById('productSelect');
const motherCoilWidthInput = document.getElementById('motherCoilWidth');
const motherCoilLengthInput = document.getElementById('motherCoilLength');
const demandSection = document.getElementById('demandSection');
const demandInputs = document.getElementById('demandInputs');
const startBtn = document.getElementById('startBtn');
const resetBtn = document.getElementById('resetBtn');
const coilsContainer = document.getElementById('coilsContainer');
const summaryBar = document.getElementById('summaryBar');

let allowedWidths = [];
let remainingDemand = {};   // { "125": 3500, "30": 1000 }
let originalDemand = {};
let coilCount = 0;
let mcWidth = 0;
let mcLength = 0;
let totalTrim = 0;
let totalUsedWidth = 0;
let totalRollsByWidth = {}; // { "125": 8, "30": 2 }

function resetAll() {
    allowedWidths = [];
    remainingDemand = {};
    originalDemand = {};
    coilCount = 0;
    totalTrim = 0;
    totalUsedWidth = 0;
    totalRollsByWidth = {};
    demandSection.style.display = 'none';
    demandInputs.innerHTML = '';
    coilsContainer.innerHTML = '';
    summaryBar.classList.add('d-none');
    summaryBar.innerHTML = '';
    startBtn.disabled = true;
    productSelect.value = '';
    motherCoilWidthInput.value = '';
    motherCoilLengthInput.value = '';
}

resetBtn.addEventListener('click', resetAll);

productSelect.addEventListener('change', async () => {
    const productId = productSelect.value;
    coilsContainer.innerHTML = '';
    summaryBar.classList.add('d-none');

    if (!productId) {
        demandSection.style.display = 'none';
        startBtn.disabled = true;
        return;
    }

    const res = await fetch('get_widths.php?product_id=' + encodeURIComponent(productId));
    const data = await res.json();

    if (!data.success || data.widths.length === 0) {
        Swal.fire('No widths found', 'This product has no allowed widths configured.', 'warning');
        demandSection.style.display = 'none';
        startBtn.disabled = true;
        return;
    }

    allowedWidths = data.widths;
    renderDemandInputs();
    demandSection.style.display = 'block';
    startBtn.disabled = false;
});

function renderDemandInputs() {
    demandInputs.innerHTML = '';
    allowedWidths.forEach(w => {
        const row = document.createElement('div');
        row.className = 'row g-2 align-items-center demand-row mb-2';
        row.innerHTML = `
            <div class="col-auto" style="width:140px;"><span class="badge bg-secondary">${w} mm</span></div>
            <div class="col-auto">
                <input type="number" class="form-control demand-input" data-width="${w}" step="0.01" placeholder="Target length (m)">
            </div>
        `;
        demandInputs.appendChild(row);
    });
}

startBtn.addEventListener('click', () => {
    mcWidth = parseFloat(motherCoilWidthInput.value);
    mcLength = parseFloat(motherCoilLengthInput.value);

    if (!mcWidth || mcWidth <= 0 || !mcLength || mcLength <= 0) {
        Swal.fire('Missing input', 'Please enter a valid Mother Coil Width and Length.', 'warning');
        return;
    }

    const demandFields = document.querySelectorAll('.demand-input');
    remainingDemand = {};
    let anyDemand = false;

    demandFields.forEach(field => {
        const w = field.dataset.width;
        const val = parseFloat(field.value) || 0;
        if (val > 0) anyDemand = true;
        remainingDemand[w] = val;
    });

    if (!anyDemand) {
        Swal.fire('Missing demand', 'Please enter at least one width demand greater than 0.', 'warning');
        return;
    }

    originalDemand = { ...remainingDemand };
    coilCount = 0;
    totalTrim = 0;
    totalUsedWidth = 0;
    totalRollsByWidth = {};
    coilsContainer.innerHTML = '';
    summaryBar.classList.add('d-none');
    startBtn.disabled = true;
    productSelect.disabled = true;
    motherCoilWidthInput.disabled = true;
    motherCoilLengthInput.disabled = true;

    runNextCoil();
});

async function runNextCoil() {
    const res = await fetch('calculate_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'propose',
            mother_coil_width: mcWidth,
            mother_coil_length: mcLength,
            remaining_demand: remainingDemand
        })
    });
    const data = await res.json();

    if (!data.success) {
        Swal.fire('Error', data.message || 'Something went wrong.', 'error');
        return;
    }

    const proposal = data.proposal;

    if (!proposal.has_unfulfilled_demand) {
        finishCalculation();
        return;
    }

    coilCount++;

    if (proposal.leftover_width > 0 && proposal.fill_suggestions.length > 0) {
        showLeftoverChoice(proposal);
    } else {
        commitCoil(proposal.auto_pattern);
    }
}

function renderLeftoverPreviewBar(usedWidth, totalWidth, leftoverWidth, isError) {
    const container = document.getElementById('leftoverPreviewBar');
    if (!container) return;
    container.innerHTML = buildLeftoverPreviewHtml(usedWidth, totalWidth, leftoverWidth, 0, isError || false);
}

function getCurrentAddedWidth() {
    const inputs = document.querySelectorAll('.leftover-fill-input');
    let addedWidth = 0;
    inputs.forEach(inp => {
        const qty = parseInt(inp.value, 10) || 0;
        const w = parseFloat(inp.dataset.width);
        addedWidth += qty * w;
    });
    return addedWidth;
}

function validateAndUpdateLeftover(usedWidth, totalWidth, leftoverWidth) {
    const inputs = document.querySelectorAll('.leftover-fill-input');
    const addedWidthRaw = getCurrentAddedWidth();
    const isOverCapacity = addedWidthRaw > leftoverWidth + 0.0001;

    // Recompute each field's live max: leftover minus whatever OTHER fields
    // currently consume, so max pcs updates dynamically as any field changes,
    // not just at modal-open time.
    inputs.forEach(inp => {
        const w = parseFloat(inp.dataset.width);
        let othersWidth = 0;
        inputs.forEach(other => {
            if (other !== inp) {
                othersWidth += (parseInt(other.value, 10) || 0) * parseFloat(other.dataset.width);
            }
        });
        const remainingForThis = Math.max(0, leftoverWidth - othersWidth);
        const liveMax = Math.floor(remainingForThis / w);

        inp.dataset.liveMax = liveMax;
        const label = document.getElementById('maxLabel-' + inp.dataset.index);
        if (label) label.textContent = `max ${liveMax} pcs`;

        // Block invalid typing: clamp this field's own value to its live max.
        let qty = parseInt(inp.value, 10) || 0;
        if (qty > liveMax) {
            qty = liveMax;
            inp.value = liveMax;
        }
        if (qty < 0) {
            inp.value = 0;
        }

        inp.classList.toggle('border-red-500', isOverCapacity);
        inp.classList.toggle('ring-red-300', isOverCapacity);
        inp.classList.toggle('border-slate-300', !isOverCapacity);
    });

    const addedWidthFinal = getCurrentAddedWidth();
    const stillOver = addedWidthFinal > leftoverWidth + 0.0001;

    const errorBox = document.getElementById('leftoverErrorMsg');
    if (errorBox) {
        errorBox.classList.toggle('hidden', !stillOver);
    }

    const confirmBtn = document.getElementById('confirmCoilBtn');
    if (confirmBtn) {
        confirmBtn.disabled = stillOver;
        confirmBtn.classList.toggle('bg-slate-300', stillOver);
        confirmBtn.classList.toggle('text-slate-500', stillOver);
        confirmBtn.classList.toggle('cursor-not-allowed', stillOver);
        confirmBtn.classList.toggle('bg-indigo-600', !stillOver);
        confirmBtn.classList.toggle('hover:bg-indigo-700', !stillOver);
        confirmBtn.classList.toggle('text-white', !stillOver);
    }

    const container = document.getElementById('leftoverPreviewBar');
    if (container) {
        container.innerHTML = buildLeftoverPreviewHtml(usedWidth, totalWidth, leftoverWidth, addedWidthFinal, stillOver);
    }

    return stillOver;
}

function buildLeftoverPreviewHtml(usedWidth, totalWidth, leftoverWidth, addedWidth, isError) {
    const cappedAdded = isError ? leftoverWidth : addedWidth;
    const usedPct = (usedWidth / totalWidth) * 100;
    const addedPct = (cappedAdded / totalWidth) * 100;
    const remainingPct = Math.max(0, 100 - usedPct - addedPct);
    const remainingMm = Math.max(0, leftoverWidth - cappedAdded);

    const leftoverColor = isError ? 'bg-red-300 border-red-500' : 'bg-amber-200 border-amber-400';
    const leftoverTextColor = isError ? 'text-red-700' : 'text-amber-700';
    const statusColor = isError ? 'text-red-600' : (remainingMm > 0.5 ? 'text-amber-600' : 'text-emerald-600');
    const statusText = isError
        ? `Over by ${(addedWidth - leftoverWidth).toFixed(1)} mm`
        : (remainingMm > 0.5 ? remainingMm.toFixed(1) + ' mm unused' : 'Fully used');

    return `
        <div class="text-xs text-slate-500 mb-1 flex justify-between">
            <span>Mother coil width: ${totalWidth} mm</span>
            <span class="${statusColor} font-semibold">${statusText}</span>
        </div>
        <div class="w-full h-10 rounded-lg overflow-hidden flex border ${isError ? 'border-red-400' : 'border-slate-300'} bg-slate-100">
            <div class="h-full ${leftoverColor} border-r flex items-center justify-center transition-all duration-200" style="width:${remainingPct}%">
                ${remainingPct > 6 ? `<span class="text-[11px] font-semibold ${leftoverTextColor}">${remainingMm.toFixed(0)}mm</span>` : ''}
            </div>
            <div class="h-full ${isError ? 'bg-red-400 border-red-600' : 'bg-blue-300 border-blue-500'} border-r flex items-center justify-center transition-all duration-200" style="width:${addedPct}%">
                ${addedPct > 6 ? `<span class="text-[11px] font-semibold ${isError ? 'text-red-900' : 'text-blue-800'}">+${cappedAdded.toFixed(0)}mm</span>` : ''}
            </div>
            <div class="h-full bg-slate-300 flex items-center justify-center transition-all duration-200" style="width:${usedPct}%">
                ${usedPct > 8 ? `<span class="text-[11px] font-semibold text-slate-700">${usedWidth.toFixed(0)}mm used</span>` : ''}
            </div>
        </div>
        <div class="flex justify-between text-[10px] text-slate-400 mt-0.5">
            <span>&larr; Left edge (trim side)</span>
            <span>Right edge (R-1 side) &rarr;</span>
        </div>
        <div class="flex gap-4 text-[11px] text-slate-500 mt-1">
            <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-slate-300 inline-block"></span>Auto pattern</span>
            <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-blue-300 inline-block"></span>Your added fill</span>
            <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm ${isError ? 'bg-red-300' : 'bg-amber-200'} inline-block"></span>Unused / leftover</span>
        </div>
        <div id="leftoverErrorMsg" class="${isError ? '' : 'hidden'} mt-2 text-xs font-medium text-red-600 bg-red-50 border border-red-200 rounded px-2 py-1.5">
            Error: Total allocated width exceeds Mother Coil capacity.
        </div>
    `;
}

function showLeftoverChoice(proposal) {
    const suggestionRows = proposal.fill_suggestions.map((s, i) => `
        <div class="flex items-center gap-3 mb-2">
            <span class="inline-flex items-center justify-center w-16 h-7 rounded bg-slate-200 text-slate-700 text-xs font-semibold">${s.width}mm</span>
            <span id="maxLabel-${i}" class="text-xs text-slate-400 w-20">max ${s.max_qty} pcs</span>
            <input type="number" min="0" max="${s.max_qty}" value="0"
                class="leftover-fill-input border border-slate-300 rounded px-2 py-1 w-20 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
                data-width="${s.width}" data-index="${i}" data-live-max="${s.max_qty}"
                oninput="validateAndUpdateLeftover(${proposal.used_width}, ${mcWidth}, ${proposal.leftover_width})">
        </div>
    `).join('');

    Swal.fire({
        title: `Coil #${coilCount}`,
        html: `
            <div class="text-left">
                <div id="leftoverPreviewBar" class="mb-4"></div>
                <div id="leftoverFillRows">${suggestionRows}</div>
                <button id="confirmCoilBtn" type="button"
                    class="mt-4 w-full py-2.5 rounded-lg font-semibold bg-indigo-600 hover:bg-indigo-700 text-white transition-colors">
                    Confirm Coil
                </button>
            </div>
        `,
        width: 560,
        showConfirmButton: false,
        showCancelButton: false,
        allowOutsideClick: false,
        didOpen: () => {
            renderLeftoverPreviewBar(proposal.used_width, mcWidth, proposal.leftover_width, false);

            document.getElementById('confirmCoilBtn').addEventListener('click', () => {
                const isOver = validateAndUpdateLeftover(proposal.used_width, mcWidth, proposal.leftover_width);
                if (isOver) return;

                const inputs = document.querySelectorAll('.leftover-fill-input');
                const fillChoices = [];
                inputs.forEach(inp => {
                    const qty = parseInt(inp.value, 10) || 0;
                    if (qty > 0) {
                        fillChoices.push({ width: parseFloat(inp.dataset.width), qty: qty });
                    }
                });

                const finalPattern = [...proposal.auto_pattern];
                fillChoices.forEach(choice => {
                    const existing = finalPattern.find(p => p.width === choice.width);
                    if (existing) {
                        existing.qty += choice.qty;
                    } else {
                        finalPattern.push({ width: choice.width, qty: choice.qty });
                    }
                });

                Swal.close();
                commitCoil(finalPattern);
            });
        }
    });
}

async function commitCoil(finalPattern) {
    const res = await fetch('calculate_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'apply',
            mother_coil_width: mcWidth,
            mother_coil_length: mcLength,
            remaining_demand: remainingDemand,
            final_pattern: finalPattern
        })
    });
    const data = await res.json();

    if (!data.success) {
        Swal.fire('Error', data.message || 'Something went wrong.', 'error');
        return;
    }

    const applied = data.applied;

    totalTrim += applied.trim;
    totalUsedWidth += applied.used_width;

    applied.pattern.forEach(row => {
        const w = row.width;
        totalRollsByWidth[w] = (totalRollsByWidth[w] || 0) + row.qty;
    });

    // update remaining demand from server response
    remainingDemand = {};
    Object.keys(applied.remaining_after).forEach(w => {
        remainingDemand[w] = applied.remaining_after[w];
    });

    renderCoilCard(coilCount, applied);

    // continue loop
    runNextCoil();
}

function buildRollLayoutSvg(pattern, motherCoilWidth, usedWidth, trim) {
    // Build an ordered list of individual rolls (one entry per physical slot),
    // largest width first, matching the order the optimizer already prioritizes.
    const sortedPattern = [...pattern].sort((a, b) => b.width - a.width);
    const rolls = [];
    sortedPattern.forEach(row => {
        for (let i = 0; i < row.qty; i++) {
            rolls.push(row.width);
        }
    });

    const svgWidth = 680;
    const marginX = 40;
    const drawableWidth = svgWidth - marginX * 2;
    const stripHeight = 130;
    const stripY = 30;
    const scale = drawableWidth / motherCoilWidth;
    const rightEdge = marginX + drawableWidth;

    const colorCycle = ['#5DCAA5', '#F0997B', '#EF9F27', '#AFA9EC', '#85B7EB', '#ED93B1'];
    const colorByWidth = {};
    let colorIdx = 0;

    // Trim sits on the FAR LEFT edge. Rolls fill the remaining space laid out
    // right-to-left, so R-1 sits at the far right edge of the coil and
    // subsequent rolls (R-2, R-3...) proceed leftward toward the trim block.
    // Trim value is shown ONLY here, inside this block - nowhere else.
    let trimSvg = '';
    if (trim > 0.5) {
        const trimWidthPx = Math.max(trim * scale, 2);
        trimSvg = `
            <rect x="${marginX.toFixed(1)}" y="${stripY}" width="${trimWidthPx.toFixed(1)}" height="${stripHeight}" rx="3"
                fill="#FFF4E5" stroke="#D97706" stroke-width="1" stroke-dasharray="4 3"/>
            <text x="${(marginX + trimWidthPx / 2).toFixed(1)}" y="${stripY + stripHeight / 2 - 8}" text-anchor="middle" dominant-baseline="central" font-size="13" font-weight="600" fill="#B45309">${trim} mm</text>
            <text x="${(marginX + trimWidthPx / 2).toFixed(1)}" y="${stripY + stripHeight / 2 + 10}" text-anchor="middle" dominant-baseline="central" font-size="11" fill="#B45309">trim</text>
        `;
    }

    let cursorRight = rightEdge; // rolls placed right to left, starting at this edge
    let stripsSvg = '';

    rolls.forEach((width, idx) => {
        if (!(width in colorByWidth)) {
            colorByWidth[width] = colorCycle[colorIdx % colorCycle.length];
            colorIdx++;
        }
        const stripWidthPx = Math.max(width * scale, 2);
        const fillColor = colorByWidth[width];
        const stripX = cursorRight - stripWidthPx;
        const midX = stripX + stripWidthPx / 2;

        stripsSvg += `
            <rect x="${stripX.toFixed(1)}" y="${stripY}" width="${stripWidthPx.toFixed(1)}" height="${stripHeight}" rx="3" fill="${fillColor}" stroke="#444" stroke-width="0.5"/>
            <text x="${midX.toFixed(1)}" y="${stripY + 22}" text-anchor="middle" dominant-baseline="central" font-size="13" fill="#222">${width}</text>
            <text x="${midX.toFixed(1)}" y="${stripY + stripHeight - 18}" text-anchor="middle" dominant-baseline="central" font-size="12" fill="#222">R-${idx + 1}</text>
        `;
        cursorRight = stripX;
    });

    const axisY = stripY + stripHeight + 20;
    const svgHeight = axisY + 35;

    return `
        <svg width="100%" viewBox="0 0 ${svgWidth} ${svgHeight}" role="img" style="max-width:100%; height:auto;">
            <title>Roll layout for this coil</title>
            <desc>Shows ${rolls.length} rolls cut from a ${motherCoilWidth}mm mother coil, laid out right to left with R-1 at the right edge and trim waste on the left edge.</desc>
            ${trimSvg}
            ${stripsSvg}
            <line x1="${marginX}" y1="${axisY}" x2="${(marginX + drawableWidth).toFixed(1)}" y2="${axisY}" stroke="#ccc" stroke-width="0.5"/>
            <text x="${(svgWidth / 2).toFixed(1)}" y="${axisY + 22}" text-anchor="middle" font-size="12" fill="#555">Used: ${usedWidth}mm of ${motherCoilWidth}mm — ${rolls.length} roll(s)</text>
        </svg>
    `;
}

function renderCoilCard(coilNum, applied) {
    const patternRows = applied.pattern.map(row => `
        <tr>
            <td>${row.width} mm</td>
            <td>${row.qty}</td>
            <td>${row.output_length.toLocaleString()} m</td>
        </tr>
    `).join('');

    const remainingRows = Object.keys(applied.remaining_after).map(w => {
        const val = applied.remaining_after[w];
        const cls = val > 0 ? 'remaining-positive' : 'remaining-done';
        const label = val > 0 ? `${val.toLocaleString()} m left` : (val < 0 ? `${Math.abs(val).toLocaleString()} m surplus` : 'Fulfilled');
        return `<span class="me-3">${w}mm: <span class="${cls}">${label}</span></span>`;
    }).join('');

    const rollLayoutSvg = buildRollLayoutSvg(applied.pattern, mcWidth, applied.used_width, applied.trim);

    const card = document.createElement('div');
    card.className = 'card coil-card shadow-sm mb-3';
    card.innerHTML = `
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0">Mother Coil #${coilNum}</h6>
            </div>
            <div class="roll-layout-wrap mb-3">${rollLayoutSvg}</div>
            <table class="table table-sm pattern-table mb-2">
                <thead><tr><th>Width</th><th>Slots</th><th>Output Length</th></tr></thead>
                <tbody>${patternRows}</tbody>
            </table>
            <div class="small">Used width: ${applied.used_width} mm / coil width ${mcWidth} mm</div>
            <div class="small mt-2">${remainingRows}</div>
        </div>
    `;
    coilsContainer.appendChild(card);
}

function finishCalculation() {
    const totalRawMaterialLength = coilCount * mcLength; // meters of mother coil consumed

    const allWidthKeys = Array.from(new Set([
        ...Object.keys(originalDemand),
        ...Object.keys(totalRollsByWidth)
    ])).sort((a, b) => parseFloat(b) - parseFloat(a));

    const widthRows = allWidthKeys.map(w => {
        const target = originalDemand[w] !== undefined ? originalDemand[w] : 0;
        const finalRemaining = remainingDemand[w] !== undefined ? remainingDemand[w] : target;
        const produced = target - finalRemaining;
        const rollCount = totalRollsByWidth[w] || 0;

        let balanceLabel, balanceClass;
        if (target === 0) {
            balanceLabel = 'Not ordered';
            balanceClass = 'text-muted';
        } else if (finalRemaining > 0.001) {
            balanceLabel = `${finalRemaining.toLocaleString()} m short`;
            balanceClass = 'text-danger';
        } else if (finalRemaining < -0.001) {
            balanceLabel = `${Math.abs(finalRemaining).toLocaleString()} m surplus`;
            balanceClass = 'text-warning';
        } else {
            balanceLabel = 'Exact match';
            balanceClass = 'text-success';
        }
        return `
            <tr>
                <td>${w} mm</td>
                <td>${target.toLocaleString()} m</td>
                <td>${produced.toLocaleString()} m</td>
                <td><strong>${rollCount}</strong> roll${rollCount === 1 ? '' : 's'}</td>
                <td class="${balanceClass} fw-semibold">${balanceLabel}</td>
            </tr>
        `;
    }).join('');

    const rollTotalLines = allWidthKeys
        .filter(w => (totalRollsByWidth[w] || 0) > 0)
        .map(w => {
            const rollCount = totalRollsByWidth[w] || 0;
            return `
                <div class="d-flex justify-content-between border-bottom py-1">
                    <span>${w} mm</span>
                    <span class="fw-bold">${rollCount} roll${rollCount === 1 ? '' : 's'}</span>
                </div>
            `;
        }).join('');

    const grandTotalRolls = Object.values(totalRollsByWidth).reduce((sum, n) => sum + n, 0);

    summaryBar.classList.remove('d-none');
    summaryBar.innerHTML = `
        <div class="card shadow-sm border-0">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3 pb-3 border-bottom">
                    <div>
                        <h5 class="mb-0">Production Summary</h5>
                        <div class="text-muted small">Mother Coil: ${mcWidth} mm width x ${mcLength} m length</div>
                    </div>
                    <div class="text-end">
                        <div class="fs-3 fw-bold text-primary">${coilCount}</div>
                        <div class="text-muted small">Total Mother Coils Required</div>
                    </div>
                </div>

                <div class="mb-3">
                    <h6 class="mb-2">Total Rolls Produced (by width)</h6>
                    <div class="border rounded p-2">
                        ${rollTotalLines || '<div class="text-muted small">No rolls produced</div>'}
                        <div class="d-flex justify-content-between pt-2">
                            <span class="fw-semibold">Total (all widths)</span>
                            <span class="fw-bold">${grandTotalRolls} roll${grandTotalRolls === 1 ? '' : 's'}</span>
                        </div>
                    </div>
                </div>

                <table class="table table-sm mb-3">
                    <thead>
                        <tr><th>Width</th><th>Target Demand</th><th>Total Produced</th><th>Rolls Produced</th><th>Balance</th></tr>
                    </thead>
                    <tbody>${widthRows}</tbody>
                </table>

                <div class="grid grid-cols-2 gap-3">
                    <div class="border border-slate-200 rounded-lg p-4 text-center">
                        <div class="text-xl font-bold text-slate-800">${totalRawMaterialLength.toLocaleString()} m</div>
                        <div class="text-sm text-slate-500 mt-1">Raw Material Used</div>
                    </div>
                    <div class="border border-slate-200 rounded-lg p-4 text-center">
                        <div class="text-xl font-bold text-slate-800">${totalTrim.toFixed(1)} mm</div>
                        <div class="text-sm text-slate-500 mt-1">Total Trim Waste</div>
                    </div>
                </div>
            </div>
        </div>
    `;

    startBtn.disabled = false;
    productSelect.disabled = false;
    motherCoilWidthInput.disabled = false;
    motherCoilLengthInput.disabled = false;
}
</script>
</body>
</html>