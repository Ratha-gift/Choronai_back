<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model as Eloquent;

/** One product's selling price inside one price group. */
class ProductPrice extends Eloquent
{
    protected $guarded = [];

    protected $casts = ['price' => 'integer'];
}
