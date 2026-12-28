<?php

namespace App\Support;

use App\Models;

/**
 * Simple lists handled by CrudController: model, validation rules, the
 * permission needed to change them, and the columns searched by ?search=.
 * The last element lists the permissions that may READ the list; a trailing
 * `.*` matches any permission inside a module. The POS-critical lists also
 * accept `sales.pos`, because the till loads them while it sells.
 */
class Resources
{
    public static function all(): array
    {
        $settings = 'settings.edit';

        return [
            'branches' => [Models\Branch::class, $settings, ['name', 'name_km', 'city'], [
                'name' => 'required|string|max:120', 'name_km' => 'nullable|string', 'vat' => 'nullable|string',
                'phone' => 'nullable|string', 'email' => 'nullable|email', 'city' => 'nullable|string', 'country' => 'nullable|string',
                'logo' => 'nullable|string', 'address' => 'nullable|string|max:255', 'prefix' => 'nullable|string|max:30', 'invoice_footer' => 'nullable|string',
                'parent_id' => 'nullable|uuid|exists:branches,id',
                'kind' => 'sometimes|in:company,unit,area,branch',
                'unit_type' => 'nullable|in:toub,shop',
                'area_type' => 'nullable|in:province,phnom_penh',
            ], ['settings.*', 'users.view', 'sales.pos', 'stock.view', 'onlineOrders.*']],
            'warehouses' => [Models\Warehouse::class, $settings, ['code', 'name'], [
                'code' => 'required|string|max:30', 'name' => 'required|string|max:120', 'type' => 'required|in:main,branch',
                'branch_id' => 'nullable|uuid|exists:branches,id', 'price_group' => 'nullable|string',
                'phone' => 'nullable|string', 'email' => 'nullable|email', 'address' => 'nullable|string',
            ], ['settings.*', 'stock.view', 'sales.pos', 'onlineOrders.*']],
            'categories' => [Models\Category::class, 'settings.categories', ['code', 'name'], [
                'code' => 'required|string|max:30', 'name' => 'required|string|max:120', 'parent' => 'nullable|string',
            ], ['settings.*', 'products.view', 'stock.view']],
            'units' => [Models\Unit::class, $settings, ['code', 'name'], [
                'code' => 'required|string|max:20', 'name' => 'required|string', 'base_unit' => 'nullable|string',
                'operator' => 'nullable|in:,*,/', 'value' => 'nullable|string',
            ], ['settings.*', 'products.view', 'stock.view']],
            'brands' => [Models\Brand::class, $settings, ['code', 'name'], [
                'code' => 'nullable|string', 'name' => 'required|string', 'slug' => 'nullable|string', 'description' => 'nullable|string',
            ], ['settings.*', 'products.view']],
            'customer-groups' => [Models\CustomerGroup::class, $settings, ['name'], [
                'name' => 'required|string', 'percentage' => 'numeric',
            ], ['settings.*', 'customers.view']],
            'price-groups' => [Models\PriceGroup::class, $settings, ['name'], ['name' => 'required|string'], ['settings.*', 'products.view', 'customers.view', 'sales.pos']],
            'area-catalogs' => [Models\AreaCatalog::class, 'catalog.assign', ['branch_id'], [
                'branch_id' => 'required|uuid|exists:branches,id',
                'price_group' => 'nullable|string|max:120',
                'categories' => 'nullable|array',
                'items' => 'nullable|array',
            ], ['settings.*', 'products.view', 'sales.pos', 'stock.view', 'catalog.assign', 'onlineOrders.*']],
            'payment-terms' => [Models\PaymentTerm::class, $settings, ['description'], [
                'description' => 'required|string', 'due_days' => 'integer|min:0', 'due_day_discount' => 'integer|min:0', 'discount' => 'nullable|string',
            ], ['settings.*', 'sales.view', 'sales.pos', 'customers.view']],
            'currencies' => [Models\Currency::class, 'settings.currencies', ['code', 'name'], [
                'code' => 'required|string|max:10', 'name' => 'required|string', 'rate' => 'required|numeric|gt:0',
            ], ['settings.*', 'sales.pos', 'onlineOrders.*']],
            'tax-rates' => [Models\TaxRate::class, 'settings.taxRates', ['name', 'code'], [
                'name' => 'required|string', 'code' => 'nullable|string', 'rate' => 'required|numeric|min:0', 'type' => 'required|in:Fixed,Percentage',
            ], ['settings.*', 'sales.pos']],
            'printers' => [Models\Printer::class, $settings, ['title'], [
                'title' => 'required|string', 'type' => 'nullable|string', 'profile' => 'nullable|string',
                'path' => 'nullable|string', 'ip' => 'nullable|string', 'port' => 'nullable|string',
            ], ['settings.*', 'sales.pos']],
            'product-rewards' => [Models\ProductReward::class, 'products.edit', ['code', 'name'], [
                'product_id' => 'nullable|uuid|exists:products,id', 'quantity' => 'sometimes|numeric|min:0.001|decimal:0,3',
                'code' => 'required|string', 'name' => 'required|string', 'type' => 'nullable|string', 'points' => 'required|integer|min:0',
                'image' => 'nullable|string',
            ], ['products.view', 'memberCards.view', 'sales.pos']],
            'suppliers' => [Models\Supplier::class, 'suppliers.edit', ['company', 'name', 'phone'], [
                'company' => 'nullable|string', 'name' => 'required|string', 'phone' => 'nullable|string',
                'email' => 'nullable|email', 'city' => 'nullable|string', 'country' => 'nullable|string',
            ], ['suppliers.view', 'stock.view']],
            'customers' => [Models\Customer::class, 'customers.edit', ['code', 'name', 'phone', 'company'], [
                'code' => 'nullable|string', 'company' => 'nullable|string', 'name' => 'required|string', 'phone' => 'nullable|string',
                'email' => 'nullable|email', 'customer_group' => 'nullable|string', 'price_group' => 'nullable|string', 'address' => 'nullable|string',
                // People → Mobile Accounts: the app password (hashed by the model) and switch.
                'mobile_password' => 'nullable|string|min:6', 'mobile_enabled' => 'sometimes|boolean',
            ], ['customers.view', 'sales.pos', 'onlineOrders.*']],
            'member-cards' => [Models\MemberCard::class, 'memberCards.edit', ['card_no'], [
                'card_no' => 'required|string', 'customer_id' => 'nullable|uuid|exists:customers,id', 'expiry' => 'nullable|date',
            ], ['memberCards.view', 'sales.pos']],
        ];
    }

    public static function find(string $name): array
    {
        return self::all()[$name] ?? abort(404);
    }
}
