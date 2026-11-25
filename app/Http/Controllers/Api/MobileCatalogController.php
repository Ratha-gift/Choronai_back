<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CrudController;
use App\Models\Product;
use Illuminate\Http\Request;

/**
 * Read-only catalog for the customer app: no cost, stock or supplier data.
 */
class MobileCatalogController extends Controller
{
    public function __invoke(Request $request)
    {
        $products = Product::query()
            ->when($request->query('category'), fn ($query, $category) => $query->where('category', $category));

        return [
            'products' => CrudController::paginate($request, $products, ['name', 'sku', 'plu_code'], fn (Product $product) => $this->present($product)),
            'categories' => app(CrudController::class)->index($request, 'categories'),
            'currencies' => app(CrudController::class)->index($request, 'currencies'),
        ];
    }

    private function present(Product $product): array
    {
        // The app shows base prices; a promotion limited to one shop's price
        // group would quote a price the customer cannot get there.
        $promotion = $product->promo_price !== null && ! $product->promo_price_group
            ? [
                'price' => (int) $product->promo_price,
                'start' => $product->promo_start?->format('Y-m-d'),
                'end' => $product->promo_end?->format('Y-m-d'),
            ]
            : null;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'category' => $product->category,
            'price' => (int) $product->price,
            'image' => $product->image !== '' ? $product->image : null,
            'promotion' => $promotion,
        ];
    }
}
