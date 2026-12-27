<?php

namespace App\Models;

/** What a Level 3 Area may sell: categories and products with area prices. */
class AreaCatalog extends Model
{
    use Concerns\Audited;

    protected $casts = [
        'categories' => 'array',
        'items' => 'array',
    ];
}
