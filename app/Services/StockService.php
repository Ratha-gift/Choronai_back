<?php

namespace App\Services;

use App\Models\ComboItem;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every stock change goes through here. Call inside DB::transaction: the
 * stock_levels rows are locked so two cashiers cannot sell the last kilogram.
 *
 * A deduction without an expiry consumes the shortest-dated batch first
 * (FEFO) and writes one movement per batch, so the ledger knows which expiry
 * each sale took. Batches are never stored separately: the remaining quantity
 * per expiry is replayed from the movement ledger.
 */
class StockService
{
    /** Movement reason of an expiry-date correction (see correctExpiry()). */
    public const EXPIRY_CORRECTION = 'expiry_correction';

    /** Movement reason of a stock adjustment that names its batch (even undated). */
    public const ADJUSTMENT_BATCH = 'adjustment_batch';

    /** Movement reason of a thrown-away issue that names its batch (even undated). */
    public const ISSUE_BATCH = 'issue_batch';

    /**
     * @param  array<int, array{product_id: string, quantity: float, expiry?: ?string, exact_batch?: bool}>  $changes  quantity is + (in) or − (out)
     * @param  bool|null  $allowNegative  null = follow the "over_selling" setting
     * @param  bool  $expand  false when the caller already split combo components
     * @return array<string, float> stock levels that went below zero
     */
    public function apply(string $documentType, string $documentId, string $reason, string $warehouseId, array $changes, ?bool $allowNegative = null, bool $expand = true): array
    {
        $allowNegative ??= Settings::get('system', 'over_selling', 'yes') === 'yes';
        $negative = [];

        foreach (($expand ? $this->expandCombos($changes) : $changes) as $change) {
            if (abs($change['quantity']) < 0.0005) {
                continue;
            }
            $rawExpiry = $change['expiry'] ?? null;
            $expiry = $rawExpiry instanceof \DateTimeInterface
                ? Carbon::parse($rawExpiry)->format('Y-m-d')
                : ($rawExpiry ?: null);
            $exactBatch = (bool) ($change['exact_batch'] ?? false);
            $level = $this->lockLevel($change['product_id'], $warehouseId);
            $after = round($level->quantity + $change['quantity'], 3);

            if ($after < 0 && $change['quantity'] < 0) {
                $name = Product::withTrashed()->find($change['product_id'])?->name ?? $change['product_id'];
                if (! $allowNegative) {
                    throw ValidationException::withMessages([
                        'items' => ["Not enough stock for {$name}: {$level->quantity} left."],
                    ]);
                }
                $negative[$name] = $after;
            }

            if ($exactBatch && $change['quantity'] < 0) {
                $left = round($this->remainingLots($change['product_id'], $warehouseId)[$expiry ?? ''] ?? 0, 3);
                if (round(-$change['quantity'], 3) > $left + 0.0005 && ! $allowNegative) {
                    $name = Product::withTrashed()->find($change['product_id'])?->name ?? $change['product_id'];
                    $batch = $expiry ? "expiring {$expiry}" : 'without expiry';
                    throw ValidationException::withMessages([
                        'items' => ["Not enough stock for {$name} in the selected batch ({$batch}): {$left} left."],
                    ]);
                }
            }

            $level->update(['quantity' => $after]);
            if ($change['quantity'] < 0 && ! $expiry && ! $exactBatch) {
                // A sale (or any deduction without a chosen batch) takes the
                // batch that expires first. One movement per batch keeps the
                // expiry visible on the ledger.
                foreach ($this->allocate($change['product_id'], $warehouseId, -$change['quantity']) as $lot) {
                    $this->write($documentType, $documentId, $reason, $warehouseId, $change['product_id'], -$lot['quantity'], $lot['expiry']);
                }

                continue;
            }
            $this->write($documentType, $documentId, $reason, $warehouseId, $change['product_id'], $change['quantity'], $expiry);
        }

        return $negative;
    }

    /** Undoes every movement of a document (before an edit or a delete). */
    public function reverse(string $documentType, string $documentId): void
    {
        $movements = StockMovement::where(['document_type' => $documentType, 'document_id' => $documentId])->get();
        foreach ($movements as $movement) {
            $level = $this->lockLevel($movement->product_id, $movement->warehouse_id);
            $level->update(['quantity' => round($level->quantity - $movement->quantity, 3)]);
            $movement->delete();
        }
    }

    /**
     * Remaining quantity per expiry for one product in one warehouse, in the
     * order stock should leave: earliest expiry first, undated stock last.
     * The key is "Y-m-d", or "" for stock received without an expiry.
     *
     * Nothing is stored per batch: replaying the movements (oldest first) and
     * consuming each deduction the same way derives the balance, so an edit or
     * delete that removes movements also restores the batches for free.
     *
     * @return array<string, float>
     */
    public function remainingLots(string $productId, string $warehouseId): array
    {
        $lots = [];
        $movements = StockMovement::where(['product_id' => $productId, 'warehouse_id' => $warehouseId])
            ->orderBy('id')->get(['quantity', 'expiry', 'reason']);

        foreach ($movements as $movement) {
            $key = $movement->expiry ? $movement->expiry->format('Y-m-d') : '';
            $quantity = round((float) $movement->quantity, 3);
            if ($quantity > 0) {
                // A receipt first covers an earlier undated oversell, so the
                // ledger never shows a positive batch next to a negative one.
                if ($key !== '' && ($lots[''] ?? 0) < 0) {
                    $cover = min($quantity, -$lots['']);
                    $lots[''] = round($lots[''] + $cover, 3);
                    $quantity = round($quantity - $cover, 3);
                }
                if ($quantity > 0.0005) {
                    $lots[$key] = round(($lots[$key] ?? 0) + $quantity, 3);
                }

                continue;
            }

            $need = round(-$quantity, 3);
            // A movement that names its batch takes from that batch first; so
            // does a correction of undated stock (it must stay undated).
            $exactOnly = in_array($movement->reason, [self::EXPIRY_CORRECTION, self::ADJUSTMENT_BATCH, self::ISSUE_BATCH], true);
            $batchSpecific = $key !== '' || $exactOnly;
            if ($batchSpecific && ($lots[$key] ?? 0) > 0) {
                $take = min($need, $lots[$key]);
                $lots[$key] = round($lots[$key] - $take, 3);
                $need = round($need - $take, 3);
            }
            // Everything else (older sales, overselling) follows FEFO; an
            // undated correction never spills into the dated batches and a
            // batch adjustment leaves every other batch alone.
            if (! $exactOnly && (! $batchSpecific || $key !== '')) {
                foreach ($this->expiryOrder($lots) as $lotKey) {
                    if ($need <= 0.0005) {
                        break;
                    }
                    if ($lotKey === $key || ($lots[$lotKey] ?? 0) <= 0) {
                        continue;
                    }
                    $take = min($need, $lots[$lotKey]);
                    $lots[$lotKey] = round($lots[$lotKey] - $take, 3);
                    $need = round($need - $take, 3);
                }
            }
            if ($need > 0.0005) {
                $lots[''] = round(($lots[''] ?? 0) - $need, 3);
            }
        }

        $out = [];
        foreach ($this->expiryOrder($lots) as $key) {
            if (abs($lots[$key]) >= 0.0005) {
                $out[$key] = $lots[$key];
            }
        }

        return $out;
    }

    /**
     * Split a deduction over the batches that expire first.
     *
     * @return array<int, array{expiry: ?string, quantity: float}>
     */
    public function allocate(string $productId, string $warehouseId, float $quantity): array
    {
        $need = round($quantity, 3);
        $out = [];
        foreach ($this->remainingLots($productId, $warehouseId) as $expiry => $left) {
            if ($need <= 0.0005) {
                break;
            }
            $take = min($need, round($left, 3));
            if ($take <= 0.0005) {
                continue;
            }
            $out[] = ['expiry' => $expiry === '' ? null : $expiry, 'quantity' => $take];
            $need = round($need - $take, 3);
        }
        if ($need > 0.0005) {
            // Overselling (or legacy stock with no ledger batch): keep the
            // remainder on the undated list rather than refusing the change.
            $merged = false;
            foreach ($out as $index => $lot) {
                if ($lot['expiry'] === null) {
                    $out[$index]['quantity'] = round($lot['quantity'] + $need, 3);
                    $merged = true;

                    break;
                }
            }
            if (! $merged) {
                $out[] = ['expiry' => null, 'quantity' => $need];
            }
        }

        return $out;
    }

    /**
     * Every batch with stock left, for the product detail page.
     *
     * @return array<int, array{warehouse_id: string, expiry: ?string, quantity: float}>
     */
    public function lotsForProduct(string $productId, ?string $warehouseId = null): array
    {
        $warehouses = StockMovement::where('product_id', $productId)
            ->when($warehouseId, fn ($query, $id) => $query->where('warehouse_id', $id))
            ->distinct()->pluck('warehouse_id');

        $out = [];
        foreach ($warehouses as $id) {
            foreach ($this->remainingLots($productId, $id) as $expiry => $quantity) {
                $out[] = ['warehouse_id' => $id, 'expiry' => $expiry === '' ? null : $expiry, 'quantity' => $quantity];
            }
        }
        usort($out, fn ($a, $b) => [$a['warehouse_id'], $a['expiry'] ?? '9999-12-31']
            <=> [$b['warehouse_id'], $b['expiry'] ?? '9999-12-31']);

        return $out;
    }

    /**
     * Moves what is left on one batch to another expiry date (fixing a typo).
     * Two movements keep the ledger honest; the total stock does not change.
     * Undated stock is moved on its own, never out of a dated batch.
     */
    public function correctExpiry(string $productId, string $warehouseId, ?string $oldExpiry, ?string $newExpiry, ?float $quantity = null): float
    {
        $oldKey = $oldExpiry ? Carbon::parse($oldExpiry)->format('Y-m-d') : '';
        $left = round($this->remainingLots($productId, $warehouseId)[$oldKey] ?? 0, 3);
        if ($left <= 0.0005) {
            return 0.0;
        }
        $quantity = $quantity === null ? $left : round($quantity, 3);
        if ($quantity <= 0.0005 || $quantity > $left + 0.0005) {
            throw ValidationException::withMessages([
                'quantity' => ["Move between 0.001 and {$left} of this batch."],
            ]);
        }

        $documentId = (string) Str::uuid();
        $this->write(self::EXPIRY_CORRECTION, $documentId, self::EXPIRY_CORRECTION, $warehouseId, $productId, -$quantity, $oldKey === '' ? null : $oldKey);
        $this->write(self::EXPIRY_CORRECTION, $documentId, self::EXPIRY_CORRECTION, $warehouseId, $productId, $quantity, $newExpiry);

        return $quantity;
    }

    /** Combo products move the stock of their components instead. */
    private function expandCombos(array $changes): array
    {
        $out = [];
        foreach ($changes as $change) {
            $parts = ComboItem::where('combo_id', $change['product_id'])->get();
            if ($parts->isEmpty()) {
                $out[] = $change;

                continue;
            }
            foreach ($parts as $part) {
                $out[] = [...$change, 'product_id' => $part->product_id, 'quantity' => $change['quantity'] * $part->quantity];
            }
        }

        return $out;
    }

    private function write(string $documentType, string $documentId, string $reason, string $warehouseId, string $productId, float $quantity, ?string $expiry): void
    {
        StockMovement::create([
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'quantity' => round($quantity, 3),
            'reason' => $reason,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'expiry' => $expiry,
            'created_by' => auth()->id(),
        ]);
    }

    /** Dated batches in the order they should leave, undated stock last. */
    private function expiryOrder(array $lots): array
    {
        $keys = array_values(array_filter(array_keys($lots), fn ($key) => $key !== ''));
        sort($keys);
        if (array_key_exists('', $lots)) {
            $keys[] = '';
        }

        return $keys;
    }

    private function lockLevel(string $productId, string $warehouseId): StockLevel
    {
        StockLevel::query()->insertOrIgnore(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'quantity' => 0]);

        return StockLevel::where(['product_id' => $productId, 'warehouse_id' => $warehouseId])->lockForUpdate()->first();
    }
}
