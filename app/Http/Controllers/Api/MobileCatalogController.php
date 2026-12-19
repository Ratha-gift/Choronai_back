<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CrudController;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductReward;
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
            // Customers have no staff permissions, so read the two lookups directly.
            'categories' => CrudController::paginate($request, Category::query(), ['code', 'name']),
            'currencies' => CrudController::paginate($request, Currency::query(), ['code', 'name']),
            'rewards' => $this->rewards(),
        ];
    }

    private function rewards(): array
    {
        $rewards = ProductReward::query()
            ->orderBy('points')
            ->orderBy('name')
            ->get();
        if ($rewards->isEmpty()) {
            return [];
        }

        $productIds = $rewards->pluck('product_id')->filter()->unique()->values();
        $products = $productIds->isEmpty()
            ? collect()
            : Product::query()
                ->whereIn('id', $productIds)
                ->get()
                ->keyBy('id');

        return $rewards->map(function (ProductReward $reward) use ($products) {
            $product = $reward->product_id ? $products->get($reward->product_id) : null;

            return [
                'id' => $reward->id,
                'code' => (string) $reward->code,
                'name' => (string) ($reward->name !== '' ? $reward->name : ($product?->name ?? $reward->code)),
                'type' => (string) ($reward->type ?: 'standard'),
                'points' => (int) $reward->points,
                'quantity' => (float) $reward->quantity,
                'image' => (string) ($reward->image ?? '') !== '' ? $reward->image : null,
                'product' => $product ? [
                    'id' => $product->id,
                    'name' => $product->name,
                    'image' => $product->image !== '' ? $product->image : null,
                    'unit' => $product->unit,
                ] : null,
            ];
        })->values()->all();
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
