<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlineOrder extends Model
{
    public const ACTIVE_STATUSES = ['new', 'preparing', 'ready'];

    /** Order / Shop channel on the paper order form. */
    public const CHANNELS = ['online', 'app', 'live'];

    protected $casts = [
        'items' => 'array',
        'warnings' => 'array',
        'slip_printed_at' => 'datetime',
        'accepted_at' => 'datetime',
        'ready_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function slipPrinter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'slip_printed_by');
    }

    public function acceptor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    public function readyBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ready_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function loadApi(): self
    {
        return $this->load(
            'warehouse.branch', 'customer', 'sale', 'creator', 'slipPrinter',
            'acceptor', 'readyBy', 'completer', 'canceller',
        );
    }

    /** Shape used by the Online Orders list, branch feed, slips and receipts. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'warehouse_id' => $this->warehouse_id,
            'warehouse' => $this->warehouse?->name,
            'branch' => $this->warehouse?->branch?->name,
            'customer_id' => $this->customer_id,
            'customer' => $this->customer?->name,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'channel' => $this->channel ?: 'online',
            'delivery_address' => $this->delivery_address,
            'house_no' => $this->house_no,
            'street_no' => $this->street_no,
            'note' => $this->note,
            'items' => $this->items ?? [],
            'total' => (int) $this->total,
            'order_tax' => (int) $this->order_tax,
            'discount' => (int) $this->discount,
            'shipping' => (int) $this->shipping,
            'total_before_rounding' => (int) $this->total_before_rounding,
            'grand_total' => (int) $this->grand_total,
            'status' => $this->status,
            'warnings' => $this->warnings ?? [],
            'slip_printed_at' => $this->slip_printed_at,
            'slip_printed_by' => $this->slipPrinter?->username,
            'accepted_by' => $this->acceptor?->username,
            'accepted_at' => $this->accepted_at,
            'ready_by' => $this->readyBy?->username,
            'ready_at' => $this->ready_at,
            'completed_by' => $this->completer?->username,
            'completed_at' => $this->completed_at,
            'cancelled_by' => $this->canceller?->username,
            'cancelled_at' => $this->cancelled_at,
            'cancel_reason' => $this->cancel_reason,
            'sale_id' => $this->sale_id,
            'sale_reference' => $this->sale?->reference,
            'created_by' => $this->creator?->username,
            'created_by_id' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
