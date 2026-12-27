<?php

namespace App\Services;

use App\Models\Register;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

class RegisterService
{
    public const METHODS = ['Cash', 'ABA / KHQR', 'Card', 'Bank transfer'];

    /** Same numbers as `summarize` in src/features/pos/register.ts. */
    public function summary(Register $register): array
    {
        if ($register->status === 'closed' && $register->closing_summary) {
            return $register->closing_summary;
        }
        $sales = fn () => DB::table('sales')
            ->where('register_id', $register->id)
            ->whereNull('deleted_at');

        $totals = $sales()->selectRaw(
            'count(*) as invoices, coalesce(sum(grand_total), 0) as total_sales, '
            .'coalesce(sum(discount), 0) as discounts, '
            .'coalesce(sum(case when grand_total - paid - returned > 0 then grand_total - paid - returned else 0 end), 0) as not_paid'
        )->first();

        $byMethod = array_fill_keys(self::METHODS, 0);
        // Older sales have no payment rows: their one method sits on the sale.
        $legacy = $sales()
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('payments')
                ->whereColumn('payments.sale_id', 'sales.id'))
            ->selectRaw('payment_method as method, sum(paid) as total')
            ->groupBy('payment_method')->get();
        foreach ($legacy as $row) {
            if (isset($byMethod[$row->method])) {
                $byMethod[$row->method] += (int) $row->total;
            }
        }
        // A split ("Mixed") sale is counted per payment, so the cash part
        // is part of the expected cash.
        $parts = DB::table('payments')
            ->join('sales', 'sales.id', '=', 'payments.sale_id')
            ->where('sales.register_id', $register->id)
            ->whereNull('sales.deleted_at')
            ->selectRaw('payments.method as method, sum(payments.amount) as total')
            ->groupBy('payments.method')->get();
        foreach ($parts as $row) {
            if (isset($byMethod[$row->method])) {
                $byMethod[$row->method] += (int) $row->total;
            }
        }

        $refundQuery = function () use ($register) {
            return DB::table('sale_returns')
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query->where('register_id', $register->id)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('register_id')->where('created_by', $register->user_id)
                        ->where('date', '>=', $register->opened_at)
                        ->when($register->closed_at, fn ($query) => $query->where('date', '<=', $register->closed_at))));
        };
        $refunds = (int) $refundQuery()->sum('grand_total');
        $cashRefunds = (int) $refundQuery()->where('refund_method', 'Cash')->sum('paid');

        return [
            'by_method' => $byMethod,
            'not_paid' => (int) $totals->not_paid,
            'discounts' => (int) $totals->discounts,
            'total_sales' => (int) $totals->total_sales,
            'refunds' => $refunds,
            'cash_refunds' => $cashRefunds,
            'expected_cash' => $register->cash_in_hand + $byMethod['Cash'] - $cashRefunds,
            'invoices' => (int) $totals->invoices,
        ];
    }

    /** Saves the counted cash; the expected cash is calculated here, not by the browser. */
    public function close(Register $register, array $data): array
    {
        return DB::transaction(function () use ($register, $data) {
        $register = Register::whereKey($register->id)->lockForUpdate()->firstOrFail();
        abort_unless($register->status === 'open', 409, 'Register is already closed.');
        $summary = $this->summary($register);
        $counted = (int) $data['counted_riel'] + (int) round(($data['counted_usd'] ?? 0) * ($data['rate'] ?? Settings::usdRate()));
        $register->update([
            'status' => 'closed',
            'closed_at' => $data['closed_at'] ?? now(),
            'counted_riel' => $data['counted_riel'],
            'counted_usd' => $data['counted_usd'] ?? 0,
            'counted_total' => $counted,
            'card_slips' => $data['card_slips'] ?? 0,
            'expected_cash' => $summary['expected_cash'],
            'difference' => $counted - $summary['expected_cash'],
            'total_sales' => $summary['total_sales'],
            'invoices' => $summary['invoices'],
            'note' => $data['note'] ?? null,
            'closing_summary' => $summary,
        ]);
        Audit::log('close', 'register', $register->id, null, $register->only(['expected_cash', 'counted_total', 'difference']));

        return $summary;
        });
    }
}
