<?php
/**
 * SlittingOptimizer
 *
 * Solves the coil-by-coil slitting pattern problem:
 * - Each Mother Coil run reserves slots for the width with the highest
 *   remaining demand ("priority width"), enough to close its demand
 *   (never overshooting it on its own).
 * - Remaining unfulfilled widths are then combinatorially packed into the
 *   leftover space, each capped at its own remaining demand, to minimize
 *   trim without overshooting any width's demand automatically.
 * - If width still remains unused after that (common on the last coil for
 *   a given width, where demand is too small to fill the coil), that
 *   leftover is surfaced back to the caller as "open width" along with
 *   fill suggestions (every allowed width, including already-fulfilled
 *   ones, with a recommended max-fit quantity) so the USER can decide how
 *   to use it - e.g. accept zero trim by overproducing, or accept the
 *   trim and move on.
 *
 * No DB dependency - pure in-memory calculation. Designed to be driven
 * one coil at a time so the caller (calculate_action.php) can pause for
 * user input on leftover width before finalizing each coil.
 */

class SlittingOptimizer
{
    /** @var float Mother Coil Width in mm */
    private float $motherCoilWidth;

    /** @var float Mother Coil Length in meters */
    private float $motherCoilLength;

    /** @var array<float,float> width_mm => remaining_demand_m (mutates as coils are applied) */
    private array $remainingDemand;

    /** @var array<int,float> every allowed width for this product, regardless of fulfillment */
    private array $allAllowedWidths;

    public function __construct(float $motherCoilWidth, float $motherCoilLength, array $demands)
    {
        $this->motherCoilWidth = $motherCoilWidth;
        $this->motherCoilLength = $motherCoilLength;

        $this->remainingDemand = [];
        foreach ($demands as $width => $length) {
            $this->remainingDemand[(float) $width] = (float) $length;
        }

        $this->allAllowedWidths = array_map('floatval', array_keys($demands));
    }

    /**
     * Builds the proposed automatic pattern for the NEXT coil, without
     * applying/committing it. The caller can inspect leftover_width and
     * fill_suggestions, let the user pick a final fill, then call
     * applyCoil() with the confirmed pattern.
     *
     * @return array{
     *   auto_pattern: array<int, array{width:float, qty:int}>,
     *   used_width: float,
     *   leftover_width: float,
     *   fill_suggestions: array<int, array{width:float, max_qty:int, fits_in_leftover:bool}>,
     *   has_unfulfilled_demand: bool
     * }
     */
    public function proposeNextCoil(): array
    {
        if (!$this->hasUnfulfilledDemand()) {
            return [
                'auto_pattern'           => [],
                'used_width'             => 0.0,
                'leftover_width'         => $this->motherCoilWidth,
                'fill_suggestions'       => [],
                'has_unfulfilled_demand' => false,
            ];
        }

        $unfulfilled = $this->getUnfulfilledWidths(); // sorted desc by remaining demand
        $priorityWidth = $unfulfilled[0];

        // Step A: priority width slot count - closes its own demand, capped by physical fit.
        $maxSlotsForPriority = (int) floor($this->motherCoilWidth / $priorityWidth);
        $neededLength = $this->remainingDemand[$priorityWidth];
        $neededSlots = $neededLength > 0
            ? (int) ceil($neededLength / $this->motherCoilLength)
            : 0;
        $priorityQty = max(0, min($neededSlots, $maxSlotsForPriority));

        $usedWidthByPriority = $priorityQty * $priorityWidth;
        $leftoverAfterPriority = $this->motherCoilWidth - $usedWidthByPriority;

        // Step B: combinatorial fill of remaining unfulfilled widths, each capped
        // at its own remaining demand (so the AUTO suggestion never overshoots).
        $neededSlotsCap = [];
        foreach ($unfulfilled as $w) {
            $demandLeft = $this->remainingDemand[$w];
            $neededSlotsCap[$w] = $demandLeft > 0
                ? (int) ceil($demandLeft / $this->motherCoilLength)
                : 0;
        }
        if (isset($neededSlotsCap[$priorityWidth])) {
            $neededSlotsCap[$priorityWidth] = max(0, $neededSlotsCap[$priorityWidth] - $priorityQty);
        }

        $fillQuantities = $this->bestCombinationForLeftover($leftoverAfterPriority, $unfulfilled, $neededSlotsCap);

        $patternMap = [];
        if ($priorityQty > 0) {
            $patternMap[$priorityWidth] = $priorityQty;
        }
        foreach ($fillQuantities as $width => $qty) {
            if ($qty <= 0) {
                continue;
            }
            $patternMap[$width] = ($patternMap[$width] ?? 0) + $qty;
        }

        // Fallback: nothing placed at all (e.g. priority width itself > W_mc and
        // nothing else fits) - place 1 of the smallest unfulfilled width that fits,
        // to guarantee forward progress.
        if (empty($patternMap)) {
            $sortedUnfulfilled = $unfulfilled;
            sort($sortedUnfulfilled);
            foreach ($sortedUnfulfilled as $w) {
                if ($w <= $this->motherCoilWidth) {
                    $patternMap[$w] = 1;
                    break;
                }
            }
        }

        $usedWidth = 0.0;
        $autoPattern = [];
        foreach ($patternMap as $width => $qty) {
            $autoPattern[] = ['width' => $width, 'qty' => $qty];
            $usedWidth += $width * $qty;
        }

        $leftoverWidth = $this->motherCoilWidth - $usedWidth;

        // Fill suggestions: EVERY allowed width for this product (including
        // already-fulfilled ones), with the max quantity that still physically
        // fits in the leftover space - so the user can choose to overproduce
        // instead of accepting trim.
        $fillSuggestions = [];
        foreach ($this->allAllowedWidths as $w) {
            $maxQty = $leftoverWidth > 0 ? (int) floor($leftoverWidth / $w) : 0;
            $fillSuggestions[] = [
                'width'             => $w,
                'max_qty'           => $maxQty,
                'fits_in_leftover'  => $maxQty > 0,
            ];
        }

        return [
            'auto_pattern'           => $autoPattern,
            'used_width'             => round($usedWidth, 2),
            'leftover_width'         => round($leftoverWidth, 2),
            'fill_suggestions'       => $fillSuggestions,
            'has_unfulfilled_demand' => true,
        ];
    }

    /**
     * Commits a coil to the simulation using the FINAL pattern (auto pattern
     * merged with any user-chosen leftover fill). Mutates remaining demand.
     *
     * @param array<int, array{width:float, qty:int}> $finalPattern
     * @return array{
     *   pattern: array<int, array{width:float, qty:int, output_length:float}>,
     *   used_width: float,
     *   trim: float,
     *   remaining_after: array<float,float>
     * }
     */
    public function applyCoil(array $finalPattern): array
    {
        $usedWidth = 0.0;
        $appliedPattern = [];

        foreach ($finalPattern as $row) {
            $width = (float) $row['width'];
            $qty = (int) $row['qty'];
            if ($qty <= 0) {
                continue;
            }

            $outputLength = $qty * $this->motherCoilLength;
            $usedWidth += $width * $qty;

            if (!isset($this->remainingDemand[$width])) {
                $this->remainingDemand[$width] = 0.0;
            }
            $this->remainingDemand[$width] -= $outputLength;

            $appliedPattern[] = [
                'width'         => $width,
                'qty'           => $qty,
                'output_length' => $outputLength,
            ];
        }

        $trim = $this->motherCoilWidth - $usedWidth;

        return [
            'pattern'         => $appliedPattern,
            'used_width'      => round($usedWidth, 2),
            'trim'            => round($trim, 2),
            'remaining_after' => $this->snapshotRemaining(),
        ];
    }

    public function hasUnfulfilledDemand(): bool
    {
        foreach ($this->remainingDemand as $length) {
            if ($length > 0.0) {
                return true;
            }
        }
        return false;
    }

    public function snapshotRemaining(): array
    {
        $snap = [];
        foreach ($this->remainingDemand as $width => $length) {
            $snap[$width] = round($length, 2);
        }
        return $snap;
    }

    /**
     * Returns widths with remaining demand > 0, sorted descending by demand.
     */
    private function getUnfulfilledWidths(): array
    {
        $widths = [];
        foreach ($this->remainingDemand as $width => $length) {
            if ($length > 0.0) {
                $widths[$width] = $length;
            }
        }
        arsort($widths);
        return array_keys($widths);
    }

    /**
     * True combinatorial search: given a leftover width budget and candidate
     * widths (each capped at $maxSlotsCap slots), find the combination that
     * maximizes total width used without exceeding the budget. Brute-force is
     * safe since allowed widths per product are small in number (2-4 typically).
     *
     * @param float $budget
     * @param array<int,float> $widths
     * @param array<float,int> $maxSlotsCap width => max allowed slots
     * @return array<float,int> width => qty
     */
    private function bestCombinationForLeftover(float $budget, array $widths, array $maxSlotsCap = []): array
    {
        if ($budget <= 0 || empty($widths)) {
            return [];
        }

        $candidateWidths = $widths;
        rsort($candidateWidths);

        $bestUsed = 0.0;
        $bestCombo = [];

        $maxSlotsPerWidth = [];
        foreach ($candidateWidths as $w) {
            $byWidth = (int) floor($budget / $w);
            $byDemand = $maxSlotsCap[$w] ?? PHP_INT_MAX;
            $maxSlotsPerWidth[$w] = min($byWidth, $byDemand);
        }

        $current = [];

        $search = function (int $index) use (
            &$search,
            &$bestUsed,
            &$bestCombo,
            &$current,
            $candidateWidths,
            $maxSlotsPerWidth,
            $budget
        ) {
            if ($index >= count($candidateWidths)) {
                $usedNow = 0.0;
                foreach ($current as $w => $q) {
                    $usedNow += $w * $q;
                }
                if ($usedNow > $bestUsed) {
                    $bestUsed = $usedNow;
                    $bestCombo = $current;
                }
                return;
            }

            $width = $candidateWidths[$index];

            $usedSoFar = 0.0;
            foreach ($current as $w => $q) {
                $usedSoFar += $w * $q;
            }
            $remainingBudget = $budget - $usedSoFar;
            $maxQtyByBudget = $remainingBudget > 0 ? (int) floor($remainingBudget / $width) : 0;
            $maxQtyHere = min($maxQtyByBudget, $maxSlotsPerWidth[$width]);

            for ($qty = $maxQtyHere; $qty >= 0; $qty--) {
                if ($qty > 0) {
                    $current[$width] = $qty;
                } else {
                    unset($current[$width]);
                }
                $search($index + 1);
            }
            unset($current[$width]);
        };

        $search(0);

        return $bestCombo;
    }
}