<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SaleReturn extends Model
{
    use SoftDeletes, Concerns\Audited;

    protected $casts = ['date' => 'datetime', 'needs_review' => 'boolean', 'restock' => 'boolean'];

    public function lines(): HasMany
    {
        return $this->hasMany(SaleReturnLine::class, 'document_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Frontend `Transaction` shape. */
    public function toApi(): array
    {
        // Cost follows `products.cost`, like the product catalog.
        $cost = auth()->user()?->hasPermission('products.cost') ?? true;

        return [
            ...collect($this->attributesToArray())->except(['lines', 'warehouse', 'customer', 'creator', 'payments', 'register', 'member_card', 'deleted_at'])->all(),
            'warehouse' => $this->warehouse?->name,
            'customer' => $this->customer?->name,
            'balance' => $this->grand_total - $this->paid,
            'document' => $this->attachment,
            'created_by' => $this->creator?->username,
            'items' => $this->lines->map(function ($line) use ($cost) {
                $item = collect($line->toArray())->except(['id', 'document_id'])->all();
                if (! $cost) {
                    unset($item['cost']);
                }

                return $item;
            })->values(),

        ];
    }
}
