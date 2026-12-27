<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sale extends Model
{
    use SoftDeletes, Concerns\Audited;

    protected $casts = ['date' => 'datetime', 'needs_review' => 'boolean', 'round_cash' => 'boolean'];

    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class, 'document_id');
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

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class, 'sale_id');
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    public function memberCard(): BelongsTo
    {
        return $this->belongsTo(MemberCard::class);
    }

    /** Frontend `Transaction` shape. */
    public function toApi(?bool $cost = null, ?array $payments = null): array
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
        $out['balance'] = max(0, $this->grand_total - $this->paid - $this->returned);
        $out['created_by'] = $this->creator?->username;
        $out['items'] = $items;
        $out['member_card'] = $this->memberCard?->card_no;
        $out['payments'] = $payments ?? ($this->relationLoaded('payments') ? $this->payments : []);

        return $out;
    }
}
