<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockDocument extends Model
{
    use SoftDeletes;

    protected $casts = ['date' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(StockDocumentLine::class, 'document_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Frontend `Transaction` shape. */
    public function toApi(): array
    {
        $out = $this->attributesToArray();
        unset($out['lines'], $out['warehouse'], $out['to_warehouse'], $out['creator'], $out['deleted_at']);

        $items = [];
        foreach ($this->lines as $line) {
            $item = $line->toArray();
            unset($item['id'], $item['document_id']);
            $items[] = $item;
        }

        $out['warehouse'] = $this->warehouse?->name;
        $out['to_warehouse'] = $this->toWarehouse?->name;
        $out['grand_total'] = $this->total;
        $out['created_by'] = $this->creator?->username;
        $out['items'] = $items;

        return $out;
    }
}
