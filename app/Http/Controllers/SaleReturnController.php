<?php

namespace App\Http\Controllers;

use App\Models\SaleReturn;
use App\Services\SaleService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleReturnController extends Controller
{
    public function __construct(private SaleService $sales, private StockService $stock) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $scope = $user->allowedWarehouseIds();
        $query = SaleReturn::with('lines', 'warehouse', 'customer', 'creator')
            ->when(! $user->hasPermission('sales.view'), fn ($query) => $query->where('created_by', $user->id))
            ->when($scope !== null, fn ($query) => $query->whereIn('warehouse_id', $scope));

        return CrudController::paginate($request, $query, ['reference', 'note'], fn (SaleReturn $return) => $return->toApi());
    }

    public function show(Request $request, SaleReturn $saleReturn)
    {
        $user = $request->user();
        abort_unless($user->mayUseWarehouse($saleReturn->warehouse_id), 403,
            'This refund belongs to another branch.');
        abort_unless($user->hasPermission('sales.view') || $saleReturn->created_by === $user->id, 403,
            'You can only view your own refunds.');

        return $saleReturn->load('lines', 'warehouse', 'customer', 'creator')->toApi();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'sale_id' => ['required', 'uuid', 'exists:sales,id'],
            'refund_method' => ['sometimes', 'in:Cash,ABA / KHQR,Card,Bank transfer'],
            'restock' => ['sometimes', 'boolean'],
            'attachment' => ['nullable', 'string', 'max:255'],
            'customer_id' => ['nullable', 'uuid', 'exists:customers,id'],
            'warehouse_id' => ['required', 'uuid', 'exists:warehouses,id'],
            'date' => ['nullable', 'date'],
            'note' => ['nullable', 'string'],
            // Extras the browser adds to (or keeps from) this refund.
            'shipping' => ['nullable', 'numeric', 'min:0'],
            'surcharge' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'decimal:0,3'],
            'items.*.price' => ['required', 'integer', 'min:0'],
            // Per line: false when the goods do not go back into stock.
            'items.*.return_stock' => ['sometimes', 'boolean'],
            // The cost saved with the sold line, so the return takes it back.
            'items.*.cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json($this->sales->createReturn($data, $data['warehouse_id'])->toApi(), 201);
    }

    public function destroy(SaleReturn $saleReturn)
    {
        abort(409, 'Posted refunds are retained for reconciliation.');
    }
}
