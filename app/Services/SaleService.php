<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\MemberCard;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Support\AreaPricing;
use App\Support\Audit;
use App\Support\References;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(private StockService $stock) {}

    /**
     * Saves a POS sale with its lines, payment, stock and points in one
     * transaction. `$offline` sales (synced later) are never refused for low
     * stock: they are saved and flagged for review instead.
     */
    public function create(array $data, Register $register, bool $offline = false): Sale
    {
        return DB::transaction(function () use ($data, $register, $offline) {
            $register = Register::whereKey($register->id)->lockForUpdate()->firstOrFail();
            abort_unless($register->user_id === auth()->id(), 403, 'This register belongs to another cashier.');
            if (isset($data['id']) && ($existing = Sale::withTrashed()->find($data['id']))) {
                abort_unless($existing->register_id === $register->id, 409, 'Sale ID is already in use.');

                return $existing->load('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard');
            }
            abort_unless($register->status === 'open', 409, 'Register is closed.');
            $date = isset($data['date']) ? Carbon::parse($data['date']) : now();
            $lines = $this->lines($data['items']);
            [$lines, $reasons] = $this->reprice($lines, $register->warehouse_id, $date);
            $reasons = [...$this->areaCatalogReasons($lines, $register->warehouse_id), ...$reasons];
            $total = (int) round(collect($lines)->sum(fn ($line) => $line['quantity'] * $line['price']));
            // The browser may send 1,234.5 from a percentage; store whole riel.
            $orderTax = (int) round($data['order_tax'] ?? 0);
            $discount = (int) round($data['discount'] ?? 0);
            $shipping = (int) round($data['shipping'] ?? 0);
            $totalBeforeRounding = max(0, $total + $orderTax - $discount + $shipping);
            // Only cash in riel goes by the 100 ៛ note; dollars, cards and
            // bank payments are exact. Older clients send no flag and keep
            // the old rounded charge.
            $payment = $data['payment'] ?? [];
            $roundCash = (bool) ($payment['round'] ?? true);
            $grandTotal = $roundCash ? $this->charge($totalBeforeRounding) : $totalBeforeRounding;
            $rate = (float) ($payment['rate'] ?? Settings::usdRate());
            $tendered = (int) round(($payment['tendered_riel'] ?? 0) + ($payment['tendered_usd'] ?? 0) * $rate);
            $parts = array_values(array_filter($data['payments'] ?? [], fn ($part) => (int) round($part['amount']) > 0));
            $paid = min($parts ? (int) round(collect($parts)->sum(fn ($part) => round($part['amount']))) : $tendered, $grandTotal);
            // Change comes from the cash handed over, not the payment rows.
            $changeBeforeRounding = max(0, $tendered - $grandTotal);
            $changeDue = $roundCash ? $this->change($changeBeforeRounding) : (int) round($changeBeforeRounding);

            $card = isset($data['member_card_no'])
                ? MemberCard::where('card_no', $data['member_card_no'])->lockForUpdate()->first()
                : null;
            abort_if($card?->expiry && $card->expiry->endOfDay()->isPast(), 422, 'Member card has expired.');
            abort_if($card && isset($data['customer_id']) && $data['customer_id'] !== $card->customer_id, 422, 'Card belongs to a different customer.');
            $customerId = $data['customer_id'] ?? $card?->customer_id;

            // Offline sales carry a client reference; two devices offline can
            // pick the same one. Keep drawing the next number until it is free,
            // so a clash never hits the unique index (which would 500 and wedge
            // the device's sync). References::next advances the counter each call.
            $reference = $data['reference'] ?? null;
            while (! $reference || Sale::withTrashed()->where('reference', $reference)->exists()) {
                $reference = References::next('sale_prefix', $date);
            }

            $sale = Sale::create([
                ...(isset($data['id']) ? ['id' => $data['id']] : []),
                'reference' => $reference,
                'date' => $date,
                'warehouse_id' => $register->warehouse_id,
                'customer_id' => $customerId,
                'member_card_id' => $card?->id,
                'register_id' => $register->id,
                'device_id' => $data['device_id'] ?? null,
                'total' => $total,
                'order_tax' => $orderTax,
                'discount' => $discount,
                'shipping' => $shipping,
                'total_before_rounding' => $totalBeforeRounding,
                'rounding' => $grandTotal - $totalBeforeRounding,
                'round_cash' => $roundCash,
                'grand_total' => $grandTotal,
                'paid' => $paid,
                'change_before_rounding' => $changeBeforeRounding,
                'change_due' => $changeDue,
                'payment_status' => $paid >= $grandTotal ? 'paid' : ($paid > 0 ? 'partial' : 'due'),
                'payment_method' => $payment['method'] ?? 'Cash',
                'note' => $data['note'] ?? null,
                'created_by' => $register->user_id,
                'needs_review' => (bool) $reasons,
                'review_reason' => $reasons ? implode('; ', $reasons) : '',
            ]);
            $sale->lines()->createMany($lines);
            // One payment row per method of a split payment; a credit sale has none.
            $left = $paid;
            foreach ($parts ?: ($paid > 0 ? [['method' => $payment['method'] ?? 'Cash', 'amount' => $paid]] : []) as $part) {
                $amount = min((int) round($part['amount']), $left);
                $left -= $amount;
                $sale->payments()->create([
                    'method' => $part['method'],
                    'amount' => $amount,
                    'tendered_riel' => $parts ? $amount : (int) round($payment['tendered_riel'] ?? 0),
                    'tendered_usd' => $parts ? 0 : (float) ($payment['tendered_usd'] ?? 0),
                    'rate' => $rate,
                    'paid_at' => $date,
                    'created_by' => $register->user_id,
                ]);
            }

            $negative = $this->stock->apply('sale', $sale->id, 'sale', $register->warehouse_id, array_map(
                fn ($line) => ['product_id' => $line['product_id'], 'quantity' => -$line['quantity']],
                $lines,
            ), $offline ? true : null);
            $this->recordSaleExpiries($sale);

            if ($expired = $this->expiredBatches($sale)) {
                $reasons[] = $expired;
            }
            if ($negative) {
                $reasons[] = 'Stock below zero: '.collect($negative)->map(fn ($qty, $name) => "{$name} ({$qty})")->join(', ');
            }
            if ($reasons) {
                $sale->update(['needs_review' => true, 'review_reason' => implode('; ', $reasons)]);
                Audit::log('price_or_stock_warning', 'sale', $sale->id, null, ['reasons' => $reasons]);
            }

            app(RewardService::class)->earn($sale);

            return $sale->load('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard');
        });
    }

    /**
     * Re-cut a posted sale in place (owner or a group with sales.edit): fix
     * its items, customer, discount, payment, and the invoice details (date,
     * reference, warehouse, attachment). The old stock and points are
     * reversed and the new ones applied. A sale with linked returns is left
     * alone — undo the returns first. Every changed field goes to the audit
     * log with readable values (names, not ids).
     */
    public function updateSale(Sale $sale, array $data): Sale
    {
        return DB::transaction(function () use ($sale, $data) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            abort_if($sale->returns()->exists(), 409, 'Remove the linked returns before editing this sale.');

            $rewards = app(RewardService::class);
            $date = isset($data['date']) ? Carbon::parse($data['date']) : $sale->date;
            $reference = trim((string) ($data['reference'] ?? $sale->reference)) ?: $sale->reference;
            $warehouseId = $data['warehouse_id'] ?? $sale->warehouse_id;
            $attachment = (string) ($data['attachment'] ?? $sale->attachment ?? '');
            $before = $this->auditValues($sale);

            // An edit keeps the prices the sale already recorded (so fixing a
            // note never re-prices an old sale) and accepts today's prices;
            // nothing else is taken from the browser.
            $previousPrices = [];
            foreach ($sale->lines()->get() as $line) {
                $previousPrices[$line->product_id][] = (int) $line->price;
            }

            // Undo the old sale's stock and points, then clear its lines/payments.
            $this->stock->reverse('sale', $sale->id);
            $rewards->reverseEarn($sale);
            $sale->payments()->delete();
            $sale->lines()->delete();

            // Recompute from the edited data (the shape create() uses).
            $lines = $this->lines($data['items']);
            [$lines, $reasons] = $this->reprice($lines, $warehouseId, $date, $previousPrices);
            $reasons = [...$this->areaCatalogReasons($lines, $warehouseId), ...$reasons];
            $total = (int) round(collect($lines)->sum(fn ($line) => $line['quantity'] * $line['price']));
            // The browser may send 1,234.5 from a percentage; store whole riel.
            $orderTax = (int) round($data['order_tax'] ?? 0);
            $discount = (int) round($data['discount'] ?? 0);
            $shipping = (int) round($data['shipping'] ?? 0);
            $totalBeforeRounding = max(0, $total + $orderTax - $discount + $shipping);
            // An edit keeps the sale's original rounding rule when the browser
            // does not repeat it: a cash-in-riel sale rounds, an exact one stays exact.
            $payment = $data['payment'] ?? [];
            $roundCash = (bool) ($payment['round'] ?? $sale->round_cash ?? true);
            $grandTotal = $roundCash ? $this->charge($totalBeforeRounding) : $totalBeforeRounding;
            $rate = (float) ($payment['rate'] ?? Settings::usdRate());
            $tendered = (int) round(($payment['tendered_riel'] ?? 0) + ($payment['tendered_usd'] ?? 0) * $rate);
            $parts = array_values(array_filter($data['payments'] ?? [], fn ($part) => (int) round($part['amount']) > 0));
            $paid = min($parts ? (int) round(collect($parts)->sum(fn ($part) => round($part['amount']))) : $tendered, $grandTotal);
            // Change comes from the cash handed over, not the payment rows.
            $changeBeforeRounding = max(0, $tendered - $grandTotal);
            $changeDue = $roundCash ? $this->change($changeBeforeRounding) : (int) round($changeBeforeRounding);

            $card = isset($data['member_card_no'])
                ? MemberCard::where('card_no', $data['member_card_no'])->lockForUpdate()->first()
                : null;
            abort_if($card?->expiry && $card->expiry->endOfDay()->isPast(), 422, 'Member card has expired.');
            abort_if($card && isset($data['customer_id']) && $data['customer_id'] !== $card->customer_id, 422, 'Card belongs to a different customer.');
            $customerId = $data['customer_id'] ?? $card?->customer_id;

            // A sale moved to another warehouse leaves its old cashier shift;
            // it joins that cashier's open shift there when one exists.
            $registerId = $sale->register_id;
            if ($warehouseId !== $sale->warehouse_id) {
                $registerId = Register::where('warehouse_id', $warehouseId)
                    ->where('user_id', $sale->created_by)
                    ->where('status', 'open')
                    ->value('id');
            }

            // Quiet save: the Audited trait would log raw ids and ISO dates;
            // the readable field diff is logged by hand below instead.
            $sale->fill([
                'date' => $date,
                'reference' => $reference,
                'warehouse_id' => $warehouseId,
                'register_id' => $registerId,
                'attachment' => $attachment,
                'customer_id' => $customerId,
                'member_card_id' => $card?->id,
                'total' => $total,
                'order_tax' => $orderTax,
                'discount' => $discount,
                'shipping' => $shipping,
                'total_before_rounding' => $totalBeforeRounding,
                'rounding' => $grandTotal - $totalBeforeRounding,
                'round_cash' => $roundCash,
                'grand_total' => $grandTotal,
                'paid' => $paid,
                'change_before_rounding' => $changeBeforeRounding,
                'change_due' => $changeDue,
                'payment_status' => $paid >= $grandTotal ? 'paid' : ($paid > 0 ? 'partial' : 'due'),
                'payment_method' => $payment['method'] ?? 'Cash',
                'note' => $data['note'] ?? null,
                'needs_review' => (bool) $reasons,
                'review_reason' => $reasons ? implode('; ', $reasons) : '',
            ])->saveQuietly();
            $sale->lines()->createMany($lines);

            // One payment row per method of a split payment; a credit sale has none.
            $left = $paid;
            foreach ($parts ?: ($paid > 0 ? [['method' => $payment['method'] ?? 'Cash', 'amount' => $paid]] : []) as $part) {
                $amount = min((int) round($part['amount']), $left);
                $left -= $amount;
                $sale->payments()->create([
                    'method' => $part['method'],
                    'amount' => $amount,
                    'tendered_riel' => $parts ? $amount : (int) round($payment['tendered_riel'] ?? 0),
                    'tendered_usd' => $parts ? 0 : (float) ($payment['tendered_usd'] ?? 0),
                    'rate' => $rate,
                    'paid_at' => $sale->date,
                    'created_by' => $sale->created_by,
                ]);
            }

            // An owner correction is never blocked by stock (allow negative).
            $this->stock->apply('sale', $sale->id, 'sale', $sale->warehouse_id, array_map(
                fn ($line) => ['product_id' => $line['product_id'], 'quantity' => -$line['quantity']],
                $lines,
            ), true);
            $this->recordSaleExpiries($sale);
            if ($expired = $this->expiredBatches($sale)) {
                $reasons[] = $expired;
                $sale->update(['needs_review' => true, 'review_reason' => implode('; ', $reasons)]);
            }
            if ($reasons) {
                Audit::log('price_or_stock_warning', 'sale', $sale->id, null, ['reasons' => $reasons]);
            }

            $rewards->earn($sale->refresh());

            // Log only what actually changed, with names a person can read.
            $after = $this->auditValues($sale->refresh());
            $changedBefore = [];
            $changedAfter = [];
            foreach ($after as $field => $value) {
                if ((string) ($before[$field] ?? '') !== (string) ($value ?? '')) {
                    $changedBefore[$field] = $before[$field] ?? null;
                    $changedAfter[$field] = $value;
                }
            }
            if ($changedAfter) {
                Audit::log('update', 'sale', $sale->id, $changedBefore, $changedAfter);
            }

            return $sale->load('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard');
        });
    }

    /** The sale fields shown in the audit log, as names rather than ids. */
    private function auditValues(Sale $sale): array
    {
        return [
            'date' => $sale->date?->format('Y-m-d H:i'),
            'reference' => $sale->reference,
            'warehouse' => Warehouse::whereKey($sale->warehouse_id)->value('name'),
            'customer' => Customer::whereKey($sale->customer_id)->value('name'),
            'grand_total' => $sale->grand_total,
            'paid' => $sale->paid,
            'note' => $sale->note,
            'attachment' => $sale->attachment,
        ];
    }

    public function createReturn(array $data, string $warehouseId): SaleReturn
    {
        return DB::transaction(function () use ($data, $warehouseId) {
            $register = Register::where('user_id', auth()->id())->where('status', 'open')->lockForUpdate()->first();
            abort_unless($register, 409, 'Open a register before issuing a refund.');
            // The owner (and anyone with "Refund Any Branch") refunds across
            // branches: the goods go back to the sale's own warehouse while the
            // cash comes from whichever till is open. A cashier still refunds
            // only at their own register's warehouse.
            $user = auth()->user();
            $crossBranch = $user->isOwner() || $user->hasPermission('sales.refundAnyBranch');
            abort_unless(
                $crossBranch || $register->warehouse_id === $warehouseId,
                422,
                'Refund warehouse must match the open register.',
            );
            abort_unless(
                $crossBranch || $user->mayUseWarehouse($register->warehouse_id),
                403,
                'This warehouse belongs to another branch.',
            );
            $date = isset($data['date']) ? Carbon::parse($data['date']) : now();
            $lines = $this->lines($data['items']);
            $gross = (int) round(collect($lines)->sum(fn ($line) => $line['quantity'] * $line['price']));
            $sale = Sale::whereKey($data['sale_id'])->lockForUpdate()->firstOrFail();
            abort_unless(
                $crossBranch || $user->mayUseWarehouse($sale->warehouse_id),
                403,
                'This sale belongs to another branch.',
            );
            $sold = $sale->lines->groupBy('product_id');
            $before = [];
            $now = [];
            foreach ($lines as $line) {
                $original = $sold->get($line['product_id']);
                $returned = DB::table('sale_return_lines as lines')
                    ->join('sale_returns as returns', 'returns.id', '=', 'lines.document_id')
                    ->where('returns.sale_id', $sale->id)->where('lines.product_id', $line['product_id'])->sum('lines.quantity');
                abort_unless($original && round($returned + $line['quantity'], 3) <= round($original->sum('quantity'), 3), 422, 'Returned quantity exceeds the original sale.');
                abort_if($line['price'] > $original->min('price'), 422, 'Refund unit price exceeds the original sale price.');
                $before[$line['product_id']] = (float) $returned;
                $now[$line['product_id']] = ($now[$line['product_id']] ?? 0) + $line['quantity'];
            }
            // Everything comes back: refund what the customer still has paid
            // instead of the pro-rata value. The till charged cash rounded up
            // to the 100 ៛ note (48,620 → 48,700); a full return must give that
            // rounding back too, so paid − returned is what is left to refund.
            $complete = $sold->every(
                fn ($original, $productId) => round(($before[$productId] ?? 0) + ($now[$productId] ?? 0), 3) >= round($original->sum('quantity'), 3)
            );
            // The refund is not the gross line value: the sale's order discount
            // and tax follow the part being returned, and a return can add its
            // own shipping / surcharge. The browser computes this the same way
            // (`return-form.tsx`), so both write the same amount.
            $share = $sale->total > 0 ? $gross / $sale->total : 0;
            $discount = (int) round($sale->discount * $share);
            $orderTax = (int) round($sale->order_tax * $share);
            $shipping = (int) round($data['shipping'] ?? 0);
            $surcharge = (int) round($data['surcharge'] ?? 0);
            $refund = $complete
                ? max(0, $sale->paid - $sale->returned)
                : max(0, $gross - $discount + $orderTax + $shipping - $surcharge);
            abort_if($refund > max(0, $sale->paid - $sale->returned), 422, 'Refund exceeds the remaining amount paid.');

            $return = SaleReturn::create([
                'reference' => References::next('return_sale_prefix', $date),
                'date' => $date,
                'warehouse_id' => $warehouseId,
                'customer_id' => $sale->customer_id,
                'sale_id' => $sale->id,
                'register_id' => $register->id,
                'refund_method' => $data['refund_method'] ?? 'Cash',
                'restock' => $data['restock'] ?? true,
                'total' => $gross,
                'discount' => $discount,
                'order_tax' => $orderTax,
                'shipping' => $shipping,
                'surcharge' => $surcharge,
                'grand_total' => $refund,
                'paid' => $refund,
                'note' => $data['note'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $return->lines()->createMany($lines);
            // `returned` is money the shop gave back, so it follows the refund
            // (net), exactly what the browser adds to the sale row.
            $sale?->increment('returned', $refund);
            app(RewardService::class)->reverseReturn($sale->refresh(), $return->id, $refund);

            if ($data['restock'] ?? true) {
                // Put the goods back on the batches the sale took them from,
                // so the batch balances stay true after a refund.
                $soldLots = StockMovement::where(['document_type' => 'sale', 'document_id' => $sale->id])
                    ->whereIn('product_id', collect($lines)->pluck('product_id')->unique())
                    ->get()->groupBy('product_id');
                $changes = [];
                foreach ($lines as $line) {
                    foreach ($this->restoreLots($soldLots->get($line['product_id']), $line['quantity']) as $lot) {
                        $changes[] = ['product_id' => $line['product_id'], 'quantity' => $lot['quantity'], 'expiry' => $lot['expiry']];
                    }
                }
                $this->stock->apply('sale_return', $return->id, 'sale_return', $warehouseId, $changes);
                $this->recordReturnExpiries($return);
            }
            Audit::log('refund', 'sale_return', $return->id, null, ['sale_id' => $sale->id, 'register_id' => $register->id, 'amount' => $refund]);

            return $return->load('lines', 'warehouse', 'customer', 'creator');
        });
    }

    /**
     * Deletes a sale and undoes everything it caused: its linked returns (their
     * restock and point reversal), the sale's own stock, points and payments.
     * Stock and points end up as if the sale had never been posted. The
     * permission to do this (sales.delete / sales.cancel) is checked at the
     * route; the sale and its returns are soft-deleted, so an Audit trail stays.
     */
    public function delete(Sale $sale): void
    {
        DB::transaction(function () use ($sale) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $rewards = app(RewardService::class);

            // Undo each linked return first: remove the stock it put back and
            // the points it took away, then drop the return record.
            foreach ($sale->returns()->lockForUpdate()->get() as $return) {
                $this->stock->reverse('sale_return', $return->id);
                $rewards->reverseReturnEntry($return->id);
                $return->lines()->delete();
                $return->delete();
            }

            // Put the sold stock back and take back any points the sale earned.
            $this->stock->reverse('sale', $sale->id);
            $rewards->reverseEarn($sale);
            Audit::log('delete', 'sale', $sale->id, [
                'reference' => $sale->reference, 'paid' => $sale->paid, 'returned' => $sale->returned,
            ], null);
            $sale->payments()->delete();
            $sale->lines()->delete();
            $sale->delete();
        });
    }

    /** Live promotion for this price group on the sale date ("" group = any). */
    private function promotionApplies(Product $product, string $priceGroup, Carbon $date): bool
    {
        if ((int) $product->promo_price <= 0) {
            return false;
        }
        if ($product->promo_price_group && $product->promo_price_group !== $priceGroup) {
            return false;
        }
        $day = $date->toDateString();

        return (! $product->promo_start || $product->promo_start->format('Y-m-d') <= $day)
            && (! $product->promo_end || $product->promo_end->format('Y-m-d') >= $day);
    }

    /**
     * The server decides what is charged. A line keeps the price the browser
     * sent only when it equals this warehouse's price (price group first, then
     * the product) or a live promotion; anything else is re-priced from the
     * server and the sale is flagged for review, so a stale or tampered
     * browser can never choose its own price (and the sync never wedges with
     * a 422 over an offline sale).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, int[]>  $alsoValid  prices already recorded on this sale (edits)
     * @return array{0: array<int, array<string, mixed>>, 1: string[]}
     */
    private function reprice(array $lines, string $warehouseId, Carbon $date, array $alsoValid = []): array
    {
        $priceGroup = AreaPricing::priceGroupForWarehouse($warehouseId);
        $productIds = array_column($lines, 'product_id');
        $groupPrices = $priceGroup
            ? ProductPrice::where('price_group', $priceGroup)->whereIn('product_id', $productIds)->pluck('price', 'product_id')
            : collect();
        $products = Product::withTrashed()->whereIn('id', $productIds)->get()->keyBy('id');
        $reasons = [];

        foreach ($lines as $index => $line) {
            $product = $products[$line['product_id']] ?? null;
            $current = $groupPrices[$line['product_id']] ?? $product?->price;
            if ($current === null) {
                continue;
            }
            $current = (int) $current;
            $promo = $product && $this->promotionApplies($product, $priceGroup, $date) ? (int) $product->promo_price : null;
            $allowed = [$current, $promo, ...($alsoValid[$line['product_id']] ?? [])];
            if (in_array((int) $line['price'], array_filter($allowed, fn ($price) => $price !== null), true)) {
                continue;
            }
            $reasons[] = "{$line['name']} sold at {$line['price']} (price ".($promo ?? $current).')';
            $lines[$index]['price'] = $promo ?? $current;
        }

        return [$lines, $reasons];
    }

    /**
     * A shop warehouse only sells products in its Area catalog. A line outside
     * it still saves (offline sales must sync) but is flagged for review.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return string[]
     */
    private function areaCatalogReasons(array $lines, string $warehouseId): array
    {
        $allowed = AreaPricing::allowedProductIdsForWarehouse($warehouseId);
        if ($allowed === null) {
            return [];
        }
        $allowed = array_flip(array_map('strval', $allowed));
        $reasons = [];
        foreach ($lines as $line) {
            if (! isset($allowed[(string) $line['product_id']])) {
                $reasons[] = "{$line['name']} is not in this area's product list";
            }
        }

        return $reasons;
    }

    /** What the customer is charged: cash goes up to the 100 ៛ note (12,340 → 12,400). */
    private function charge(int $riel): int
    {
        return intdiv(max(0, $riel) + 99, 100) * 100;
    }

    /** What the customer is given back: change goes down to the 100 ៛ note (1,260 → 1,200). */
    private function change(int $riel): int
    {
        return intdiv(max(0, $riel), 100) * 100;
    }

    /** Copies name, code and unit from the product so old invoices never change. */
    private function lines(array $items): array
    {
        $products = Product::withTrashed()->with('comboItems')->whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        // A combo with no cost of its own costs the sum of its parts. The
        // browser often has no cost at all (cashiers lack `products.cost`),
        // so the server fills it in rather than storing a zero.
        $partCosts = Product::withTrashed()
            ->whereIn('id', $products->flatMap(fn ($product) => $product->comboItems->pluck('product_id'))->unique())
            ->pluck('cost', 'id');

        return array_map(function ($item) use ($products, $partCosts) {
            $product = $products[$item['product_id']] ?? throw ValidationException::withMessages(['items' => ["Unknown product {$item['product_id']}."]]);
            $cost = (int) round($item['cost'] ?? 0);
            if ($cost <= 0) {
                $cost = (int) round($product->cost ?? 0);
                if ($cost <= 0 && $product->type === 'combo') {
                    $cost = (int) round($product->comboItems->sum(
                        fn ($part) => (int) round($partCosts[$part->product_id] ?? 0) * $part->quantity
                    ));
                }
            }

            return [
                'product_id' => $product->id,
                'code' => $product->sku,
                'name' => $item['name'] ?? $product->name,
                'unit' => $item['unit'] ?? $product->unit,
                'quantity' => round((float) $item['quantity'], 3),
                'price' => (int) round($item['price'] ?? $product->price),
                // Copied at sale time so a later cost edit cannot rewrite profits.
                'cost' => $cost,
            ];
        }, $items);
    }

    /** Copies the batches the stock service actually consumed onto each line. */
    private function recordSaleExpiries(Sale $sale): void
    {
        $this->recordExpiries('sale', $sale->id, $sale->lines()->get());
    }

    /** A readable reason when the sale took stock past its expiry date. */
    private function expiredBatches(Sale $sale): ?string
    {
        $rows = StockMovement::where(['document_type' => 'sale', 'document_id' => $sale->id])
            ->where('quantity', '<', 0)
            ->whereNotNull('expiry')
            ->where('expiry', '<', now()->startOfDay())
            ->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $names = Product::withTrashed()->whereIn('id', $rows->pluck('product_id')->unique())->pluck('name', 'id');
        $parts = $rows->groupBy('product_id')->map(fn ($items, $id) => sprintf(
            '%s (exp %s, %s)', $names[$id] ?? $id,
            $items->pluck('expiry')->map(fn ($date) => $date->format('Y-m-d'))->min(),
            round($items->sum(fn ($movement) => -$movement->quantity), 3),
        ));

        return 'Expired stock sold: '.$parts->join(', ');
    }

    private function recordReturnExpiries(SaleReturn $return): void
    {
        $this->recordExpiries('sale_return', $return->id, $return->lines()->get());
    }

    private function recordExpiries(string $documentType, string $documentId, $lines): void
    {
        $byProduct = StockMovement::where(['document_type' => $documentType, 'document_id' => $documentId])
            ->get()->groupBy('product_id');
        foreach ($lines as $line) {
            $movements = $byProduct->get($line->product_id);
            if (! $movements) {
                continue;
            }
            $line->update(['expiries' => $movements->map(fn ($movement) => [
                'expiry' => $movement->expiry?->format('Y-m-d'),
                'quantity' => round(abs((float) $movement->quantity), 3),
            ])->values()->all()]);
        }
    }

    /**
     * Split a refund over the batches the sale took from, earliest expiry
     * first; goods the sale never recorded a batch for come back undated.
     *
     * @param  \Illuminate\Support\Collection<int, StockMovement>|null  $movements
     * @return array<int, array{expiry: ?string, quantity: float}>
     */
    private function restoreLots($movements, float $quantity): array
    {
        $lots = [];
        foreach ($movements ?? [] as $movement) {
            $key = $movement->expiry ? $movement->expiry->format('Y-m-d') : '';
            $lots[$key] = round(($lots[$key] ?? 0) + abs((float) $movement->quantity), 3);
        }
        $keys = array_values(array_filter(array_keys($lots), fn ($key) => $key !== ''));
        sort($keys);
        if (array_key_exists('', $lots)) {
            $keys[] = '';
        }

        $need = round($quantity, 3);
        $out = [];
        foreach ($keys as $key) {
            if ($need <= 0.0005) {
                break;
            }
            $take = min($need, $lots[$key]);
            if ($take <= 0.0005) {
                continue;
            }
            $out[] = ['expiry' => $key === '' ? null : $key, 'quantity' => $take];
            $need = round($need - $take, 3);
        }
        if ($need > 0.0005) {
            foreach ($out as $index => $lot) {
                if ($lot['expiry'] === null) {
                    $out[$index]['quantity'] = round($lot['quantity'] + $need, 3);
                    $need = 0;

                    break;
                }
            }
        }
        if ($need > 0.0005) {
            $out[] = ['expiry' => null, 'quantity' => $need];
        }

        return $out;
    }

    /** Every `customer_spent` riel earns `customer_points` (negative amount takes them back). */
    private function awardPoints(int $amount, ?string $customerId, ?MemberCard $card): void
    {
        $spent = (int) Settings::get('system', 'customer_spent', 0);
        $points = $spent > 0 ? intdiv(abs($amount), $spent) * (int) Settings::get('system', 'customer_points', 0) : 0;
        $points *= $amount < 0 ? -1 : 1;

        if ($points && $customerId) {
            Customer::whereKey($customerId)->increment('award_points', $points);
        }
        if ($card) {
            $card->increment('award_points', $points);
            $card->increment('spent', $amount);
        }
    }
}
