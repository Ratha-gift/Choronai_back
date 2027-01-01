<?php

namespace App\Http\Controllers;

use App\Models\OnlineOrder;
use App\Services\OnlineOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class OnlineOrderController extends Controller
{
    public function __construct(private OnlineOrderService $orders) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $scope = $user->allowedWarehouseIds();
        $canSeeAll = $user->hasPermission('onlineOrders.fulfill') || $user->hasPermission('onlineOrders.view');
        $query = OnlineOrder::with(
            'warehouse.branch', 'customer', 'sale', 'creator', 'slipPrinter',
            'acceptor', 'readyBy', 'completer', 'canceller',
        )
            ->when($scope !== null, fn ($query) => $query->whereIn('warehouse_id', $scope))
            ->when(! $canSeeAll, fn ($query) => $query->where('created_by', $user->id))
            ->when($request->query('warehouse_id'), fn ($query, $id) => $query->where('warehouse_id', $id))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('from'), fn ($query, $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($request->query('to'), fn ($query, $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()));

        return CrudController::paginate(
            $request,
            $query,
            ['reference', 'customer_name', 'customer_phone'],
            fn (OnlineOrder $order) => $order->toApi(),
        );
    }

    public function show(Request $request, OnlineOrder $onlineOrder)
    {
        $this->ensureVisible($request, $onlineOrder);

        return $onlineOrder->loadApi()->toApi();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'uuid', 'exists:warehouses,id'],
            'customer_id' => ['nullable', 'uuid', 'exists:customers,id'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'channel' => ['nullable', Rule::in(OnlineOrder::CHANNELS)],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'house_no' => ['nullable', 'string', 'max:60'],
            'street_no' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            // The server prices the order from the branch's Area/price group
            // and live promotions; a browser price is only a hint.
            'items.*.price' => ['nullable', 'integer', 'min:0'],
            'items.*.name' => ['nullable', 'string'],
            'items.*.unit' => ['nullable', 'string'],
            // Prep choices written on the paper form (slice, sugar, ...).
            'items.*.note' => ['nullable', 'string', 'max:255'],
            'order_tax' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'shipping' => ['nullable', 'numeric', 'min:0'],
        ]);
        $request->user()->assertWarehouse($data['warehouse_id']);

        return response()->json($this->orders->create($data, $request->user())->toApi(), 201);
    }

    /** Branch waiting screen: active orders for the branch(es), polled often. */
    public function feed(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'uuid', 'exists:warehouses,id'],
        ]);
        if (! empty($data['warehouse_id'])) {
            $user->assertWarehouse($data['warehouse_id']);
        }
        $scope = $user->allowedWarehouseIds();
        $orders = OnlineOrder::with(
            'warehouse.branch', 'customer', 'sale', 'creator', 'slipPrinter',
            'acceptor', 'readyBy', 'completer', 'canceller',
        )
            ->whereIn('status', OnlineOrder::ACTIVE_STATUSES)
            ->when($scope !== null, fn ($query) => $query->whereIn('warehouse_id', $scope))
            ->when($data['warehouse_id'] ?? null, fn ($query, $id) => $query->where('warehouse_id', $id))
            ->orderByDesc('created_at')
            ->get();

        return [
            'orders' => $orders->map(fn (OnlineOrder $order) => $order->toApi())->values()->all(),
            'server_time' => now()->toIso8601String(),
        ];
    }

    public function accept(Request $request, OnlineOrder $onlineOrder)
    {
        $request->user()->assertWarehouse($onlineOrder->warehouse_id);

        return $this->orders->accept($onlineOrder, $request->user())->toApi();
    }

    public function ready(Request $request, OnlineOrder $onlineOrder)
    {
        $request->user()->assertWarehouse($onlineOrder->warehouse_id);

        return $this->orders->ready($onlineOrder, $request->user())->toApi();
    }

    public function cancel(Request $request, OnlineOrder $onlineOrder)
    {
        $user = $request->user();
        $user->assertWarehouse($onlineOrder->warehouse_id);
        abort_unless(
            $user->hasPermission('onlineOrders.fulfill')
                || ($user->hasPermission('onlineOrders.create') && $onlineOrder->created_by === $user->id),
            403,
            'You cannot cancel this order.',
        );
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->orders->cancel($onlineOrder, $user, $data['reason'] ?? null)->toApi();
    }

    public function slipPrinted(Request $request, OnlineOrder $onlineOrder)
    {
        $request->user()->assertWarehouse($onlineOrder->warehouse_id);
        $result = $this->orders->claimSlip($onlineOrder, $request->user());

        return ['claimed' => $result['claimed'], 'order' => $result['order']->toApi()];
    }

    public function releaseSlip(Request $request, OnlineOrder $onlineOrder)
    {
        $request->user()->assertWarehouse($onlineOrder->warehouse_id);

        return $this->orders->releaseSlip($onlineOrder, $request->user())->toApi();
    }

    public function confirmPayment(Request $request, OnlineOrder $onlineOrder)
    {
        $user = $request->user();
        $user->assertWarehouse($onlineOrder->warehouse_id);
        abort_unless(
            $user->hasPermission('sales.pos'),
            403,
            'You need Sales → POS permission to confirm payment.',
        );
        $data = $request->validate([
            'date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
            'payment' => ['required', 'array'],
            'payment.method' => ['required', 'in:Cash,ABA / KHQR,Card,Bank transfer,Delivery,Other,Mixed'],
            'payment.tendered_riel' => ['nullable', 'numeric', 'min:0'],
            'payment.tendered_usd' => ['nullable', 'numeric', 'min:0'],
            'payment.rate' => ['nullable', 'numeric', 'gt:0'],
            'payment.round' => ['sometimes', 'boolean'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required', 'in:Cash,ABA / KHQR,Card,Bank transfer,Delivery,Other'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        $result = $this->orders->confirmPayment($onlineOrder, $data, $user);

        return ['order' => $result['order']->toApi(), 'sale' => $result['sale']];
    }

    private function ensureVisible(Request $request, OnlineOrder $order): void
    {
        $user = $request->user();
        $user->assertWarehouse($order->warehouse_id);
        abort_unless(
            $user->hasPermission('onlineOrders.fulfill')
                || $user->hasPermission('onlineOrders.view')
                || $order->created_by === $user->id,
            403,
            'You can only view your own online orders.',
        );
    }
}
