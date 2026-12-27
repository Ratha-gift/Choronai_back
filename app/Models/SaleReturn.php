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
    public function toApi(?bool $cost = null): array
    {
        // Cost follows `products.cost`, like the product catalog.
        $cost ??= auth()->user()?->hasPermission('products.cost') ?? true;

        $out = $this->attributesToArray();
        unset($out['lines'], $out['warehouse'], $out['customer'], $out['creator'], $out['payments'], $out['register'], $out['member_card'], $out['deleted_at']);

        $items = [];
        foreach ($this->lines as $line) {
            $item = $line->toArray();
            unset($item['id'], $item['document_id']);
            if (! $cost) {
                unset($item['cost']);
            }
            $items[] = $item;
        }

        $out['warehouse'] = $this->warehouse?->name;
        $out['customer'] = $this->customer?->name;
        $out['balance'] = $this->grand_total - $this->paid;
        $out['document'] = $this->attachment;
        $out['created_by'] = $this->creator?->username;
        $out['items'] = $items;

        return $out;
    }
}
