<?php

namespace App\Services;

use App\Models\Register;
use App\Models\SaleReturn;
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
        $sales = $register->sales()->with('payments')->get();
        $byMethod = array_fill_keys(self::METHODS, 0);
        foreach ($sales as $sale) {
            if ($sale->payments->isEmpty()) {
                // Older sales have one method and one paid amount.
                $method = $sale->payment_method;
                if (isset($byMethod[$method])) {
                    $byMethod[$method] += (int) $sale->paid;
                }

                continue;
            }
            // A split ("Mixed") sale is counted per payment, so the cash part
            // is part of the expected cash.
            foreach ($sale->payments as $payment) {
                if (isset($byMethod[$payment->method])) {
                    $byMethod[$payment->method] += (int) $payment->amount;
                }
            }
        }
        $refundQuery = SaleReturn::where(fn ($query) => $query->where('register_id', $register->id)
            ->orWhere(fn ($legacy) => $legacy->whereNull('register_id')->where('created_by', $register->user_id)
            ->where('date', '>=', $register->opened_at)
            ->when($register->closed_at, fn ($query) => $query->where('date', '<=', $register->closed_at))));
        $refunds = (int) (clone $refundQuery)->sum('grand_total');
        $cashRefunds = (int) $refundQuery->where('refund_method', 'Cash')->sum('paid');

        return [
            'by_method' => $byMethod,
            'not_paid' => (int) $sales->sum(fn ($sale) => $sale->grand_total - $sale->paid),
            'discounts' => (int) $sales->sum('discount'),
            'total_sales' => (int) $sales->sum('grand_total'),
            'refunds' => $refunds,
            'cash_refunds' => $cashRefunds,
            'expected_cash' => $register->cash_in_hand + $byMethod['Cash'] - $cashRefunds,
            'invoices' => $sales->count(),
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
