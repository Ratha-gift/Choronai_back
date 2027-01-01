<?php

namespace App\Services;

use App\Models\ComboItem;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\Register;
use App\Models\StockLevel;
use App\Models\User;
use App\Support\Audit;
use App\Support\References;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class OnlineOrderService
{
    public function __construct(private SaleService $sales) {}

    public function create(array $data, User $user): OnlineOrder
    {
        return DB::transaction(function () use ($data, $user) {
            $date = now();
            $quote = $this->sales->quote($data['items'], $data['warehouse_id'], $date);
            $lines = $quote['lines'];
            $itemNotes = array_map(
                fn ($item) => trim((string) ($item['note'] ?? '')),
                array_values($data['items'] ?? []),
            );
            foreach ($lines as $index => &$line) {
                if (($itemNotes[$index] ?? '') !== '') {
                    $line['note'] = $itemNotes[$index];
                }
            }
            unset($line);

            $total = (int) round(collect($lines)->sum(fn ($line) => $line['quantity'] * $line['price']));
            $orderTax = (int) round($data['order_tax'] ?? 0);
            $discount = (int) round($data['discount'] ?? 0);
            $shipping = (int) round($data['shipping'] ?? 0);
            $payable = max(0, $total + $orderTax - $discount + $shipping);

            $customer = isset($data['customer_id']) ? Customer::find($data['customer_id']) : null;
            $customerName = trim((string) ($data['customer_name'] ?? '')) ?: (string) ($customer?->name ?? '');
            $warnings = $this->stockWarnings($lines, $data['warehouse_id']);

            $reference = References::next('online_order_prefix', $date);
            while (OnlineOrder::where('reference', $reference)->exists()) {
                $reference = References::next('online_order_prefix', $date);
            }

            $order = OnlineOrder::create([
                'reference' => $reference,
                'warehouse_id' => $data['warehouse_id'],
                'created_by' => $user->id,
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $customerName,
                'customer_phone' => trim((string) ($data['customer_phone'] ?? '')),
                'channel' => $data['channel'] ?? 'online',
                'delivery_address' => trim((string) ($data['delivery_address'] ?? '')),
                'house_no' => trim((string) ($data['house_no'] ?? '')),
                'street_no' => trim((string) ($data['street_no'] ?? '')),
                'note' => isset($data['note']) ? trim((string) $data['note']) : null,
                'items' => $lines,
                'total' => $total,
                'order_tax' => $orderTax,
                'discount' => $discount,
                'shipping' => $shipping,
                'total_before_rounding' => $payable,
                'grand_total' => $payable,
                'status' => 'new',
                'warnings' => $warnings ?: null,
            ]);
            Audit::log('create', 'online_order', $order->id, null, [
                'reference' => $order->reference,
                'warehouse_id' => $order->warehouse_id,
                'grand_total' => $order->grand_total,
            ]);

            return $order->loadApi();
        });
    }

    public function accept(OnlineOrder $order, User $user): OnlineOrder
    {
        return DB::transaction(function () use ($order, $user) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'preparing') {
                return $order->loadApi();
            }
            abort_unless($order->status === 'new', 409, 'This order can no longer be accepted.');

            $order->update([
                'status' => 'preparing',
                'accepted_by' => $user->id,
                'accepted_at' => now(),
            ]);
            Audit::log('accept', 'online_order', $order->id, ['status' => 'new'], ['status' => 'preparing']);

            return $order->loadApi();
        });
    }

    public function ready(OnlineOrder $order, User $user): OnlineOrder
    {
        return DB::transaction(function () use ($order, $user) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'ready') {
                return $order->loadApi();
            }
            abort_unless(in_array($order->status, ['new', 'preparing'], true), 409, 'This order can no longer be marked ready.');

            $now = now();
            $order->update([
                'status' => 'ready',
                'accepted_by' => $order->accepted_by ?? $user->id,
                'accepted_at' => $order->accepted_at ?? $now,
                'ready_by' => $user->id,
                'ready_at' => $now,
            ]);
            Audit::log('ready', 'online_order', $order->id, null, ['status' => 'ready']);

            return $order->loadApi();
        });
    }

    public function cancel(OnlineOrder $order, User $user, ?string $reason = null): OnlineOrder
    {
        return DB::transaction(function () use ($order, $user, $reason) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'cancelled') {
                return $order->loadApi();
            }
            abort_if($order->status === 'completed', 409, 'A completed order cannot be cancelled.');
            abort_unless(in_array($order->status, OnlineOrder::ACTIVE_STATUSES, true), 409, 'This order can no longer be cancelled.');

            $before = $order->status;
            $order->update([
                'status' => 'cancelled',
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancel_reason' => trim((string) ($reason ?? '')),
            ]);
            Audit::log('cancel', 'online_order', $order->id, ['status' => $before], [
                'status' => 'cancelled',
                'reason' => $order->cancel_reason,
            ]);

            return $order->loadApi();
        });
    }

    /**
     * Claims the automatic order-slip print once across all branch screens.
     * A later claim returns claimed=false so a second terminal does not print
     * the same new order; the reprint button prints without claiming.
     *
     * @return array{claimed: bool, order: OnlineOrder}
     */
    public function claimSlip(OnlineOrder $order, User $user): array
    {
        return DB::transaction(function () use ($order, $user) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->slip_printed_at) {
                return ['claimed' => false, 'order' => $order->loadApi()];
            }

            $order->update([
                'slip_printed_at' => now(),
                'slip_printed_by' => $user->id,
            ]);
            Audit::log('print_slip', 'online_order', $order->id);

            return ['claimed' => true, 'order' => $order->loadApi()];
        });
    }

    /** Frees a slip claim when the automatic print failed, so polling retries it. */
    public function releaseSlip(OnlineOrder $order, User $user): OnlineOrder
    {
        return DB::transaction(function () use ($order, $user) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->slip_printed_at && $order->slip_printed_by === $user->id) {
                $order->update([
                    'slip_printed_at' => null,
                    'slip_printed_by' => null,
                ]);
                Audit::log('release_slip', 'online_order', $order->id);
            }

            return $order->loadApi();
        });
    }

    /**
     * Creates the real Sale for an order exactly once. The current user's open
     * register at the order's branch supplies the warehouse, cashier and stock,
     * so stock, payments, rewards and reports flow through the POS pipeline.
     * The prices quoted when the order was entered stay locked.
     *
     * @return array{order: OnlineOrder, sale: array<string, mixed>}
     */
    public function confirmPayment(OnlineOrder $order, array $data, User $user): array
    {
        return DB::transaction(function () use ($order, $data, $user) {
            $order = OnlineOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'completed' && $order->sale_id) {
                $sale = $order->sale()->with('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard')->first();
                abort_unless($sale, 409, 'The sale for this order no longer exists.');

                return ['order' => $order->loadApi(), 'sale' => $sale->toApi()];
            }
            abort_if($order->status === 'cancelled', 409, 'This order was cancelled.');
            abort_unless(in_array($order->status, OnlineOrder::ACTIVE_STATUSES, true), 409, 'This order cannot be paid.');

            $register = Register::where('user_id', $user->id)->where('status', 'open')->lockForUpdate()->first();
            abort_unless($register, 409, 'Open the register before confirming payment.');
            abort_unless(
                $register->warehouse_id === $order->warehouse_id,
                409,
                'Open a register at this order\'s branch before confirming payment.',
            );
            $user->assertWarehouse($order->warehouse_id);

            $date = isset($data['date']) ? Carbon::parse($data['date']) : now();
            $lockedPrices = [];
            foreach ($order->items ?? [] as $item) {
                $lockedPrices[(string) $item['product_id']][] = (int) $item['price'];
            }
            $sale = $this->sales->create([
                'date' => $date,
                'customer_id' => $order->customer_id,
                'items' => array_map(fn ($item) => [
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'cost' => $item['cost'] ?? 0,
                    'name' => $item['name'] ?? null,
                    'unit' => $item['unit'] ?? null,
                ], $order->items ?? []),
                'order_tax' => $order->order_tax,
                'discount' => $order->discount,
                'shipping' => $order->shipping,
                'note' => $data['note'] ?? ($order->note ?: "Online order {$order->reference}"),
                'payment' => $data['payment'],
                'payments' => $data['payments'] ?? [],
            ], $register, false, $lockedPrices);
            if ($sale->payment_status !== 'paid') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'payment' => ['Payment does not cover the order total.'],
                ]);
            }

            $completedAt = now();
            $order->update([
                'status' => 'completed',
                'sale_id' => $sale->id,
                'completed_by' => $user->id,
                'completed_at' => $completedAt,
                'accepted_by' => $order->accepted_by ?? $user->id,
                'accepted_at' => $order->accepted_at ?? $completedAt,
                'ready_by' => $order->ready_by ?? $user->id,
                'ready_at' => $order->ready_at ?? $completedAt,
            ]);
            Audit::log('confirm_payment', 'online_order', $order->id, null, [
                'sale_id' => $sale->id,
                'sale_reference' => $sale->reference,
                'grand_total' => $sale->grand_total,
            ]);

            return ['order' => $order->loadApi(), 'sale' => $sale->toApi()];
        });
    }

    /**
     * Warns which items do not have enough stock at the order's branch right
     * now. Nothing is deducted until Confirm Payment, so two orders can both
     * pass this check for the same last kilogram.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return string[]
     */
    private function stockWarnings(array $lines, string $warehouseId): array
    {
        $products = Product::withTrashed()->with('comboItems')
            ->whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
        $needs = [];
        foreach ($lines as $line) {
            $product = $products[$line['product_id']] ?? null;
            if ($product && $product->type === 'service') {
                continue;
            }
            $parts = $product && $product->comboItems->isNotEmpty()
                ? $product->comboItems->map(fn ($item) => ['product_id' => $item->product_id, 'quantity' => (float) $item->quantity])->all()
                : [['product_id' => $line['product_id'], 'quantity' => 1.0]];
            foreach ($parts as $part) {
                $needs[$part['product_id']] = ($needs[$part['product_id']] ?? 0) + $line['quantity'] * $part['quantity'];
            }
        }
        if (! $needs) {
            return [];
        }

        $levels = StockLevel::where('warehouse_id', $warehouseId)
            ->whereIn('product_id', array_keys($needs))->pluck('quantity', 'product_id');
        $labels = Product::withTrashed()->whereIn('id', array_keys($needs))->pluck('name', 'id');
        $warnings = [];
        foreach ($needs as $productId => $needed) {
            $have = (float) ($levels[$productId] ?? 0);
            if (round($needed, 3) > round($have, 3) + 0.0005) {
                $name = $labels[$productId] ?? $productId;
                $warnings[] = "{$name}: only {$have} left at this branch (needed {$needed}).";
            }
        }

        return $warnings;
    }
}
