<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\SuspendedSale;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SuspendedSaleController extends Controller
{
    public function index(Request $request)
    {
        $scope = $request->user()->allowedWarehouseIds();
        $rows = SuspendedSale::where('created_by', $request->user()->id)
            ->when($scope !== null, fn ($query) => $query->whereIn('warehouse_id', $scope))
            ->when($request->query('warehouse_id'), fn ($query, $id) => $query->where('warehouse_id', $id))
            ->latest()->get();

        return ['rows' => $rows, 'total' => $rows->count()];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            // The browser's row id, so the workspace patch finds the saved row.
            'id' => ['sometimes', 'uuid', Rule::unique('suspended_sales', 'id')],
            'warehouse_id' => ['required', 'uuid', 'exists:warehouses,id'],
            'customer_id' => ['nullable', 'uuid', 'exists:customers,id'],
            'note' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'adjustments' => ['nullable', 'array'],
            'total' => ['required', 'integer', 'min:0'],
        ]);
        $request->user()->assertWarehouse($data['warehouse_id']);

        return response()->json(SuspendedSale::create($data + ['created_by' => $request->user()->id]), 201);
    }

    public function destroy(Request $request, SuspendedSale $suspendedSale)
    {
        $user = $request->user();
        abort_unless(
            $suspendedSale->created_by === $user->id
                || ($user->hasPermission('sales.edit') && $user->mayUseWarehouse($suspendedSale->warehouse_id)),
            403,
            'This suspended sale belongs to another cashier.',
        );
        // The shared PIN cannot tell who entered it; the signed-in user and
        // the order itself are therefore written to the audit log.
        Audit::log('delete', 'suspended_sale', $suspendedSale->id, [
            'cashier' => User::whereKey($suspendedSale->created_by)->value('username'),
            'customer' => Customer::whereKey($suspendedSale->customer_id)->value('name'),
            'total' => (int) $suspendedSale->total,
            'items' => count($suspendedSale->items ?? []),
            'note' => $suspendedSale->note,
        ], null);
        $suspendedSale->delete();

        return response()->noContent();
    }
}
