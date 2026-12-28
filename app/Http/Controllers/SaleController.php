<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Sale;
use App\Services\FrontendWorkspace;
use App\Services\SaleService;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SaleController extends Controller
{
    public function __construct(private SaleService $sales) {}

    public function index(Request $request)
    {
        $scope = $request->user()->allowedWarehouseIds();
        $query = Sale::with('lines', 'warehouse', 'customer', 'creator', 'memberCard')
            ->when($scope !== null, fn ($query) => $query->whereIn('warehouse_id', $scope))
            ->when($request->query('warehouse_id'), fn ($query, $id) => $query->where('warehouse_id', $id))
            ->when($request->query('register_id'), fn ($query, $id) => $query->where('register_id', $id))
            ->when($request->boolean('needs_review'), fn ($query) => $query->where('needs_review', true))
            ->when($request->query('from'), fn ($query, $from) => $query->where('date', '>=', Carbon::parse($from)->startOfDay()))
            ->when($request->query('to'), fn ($query, $to) => $query->where('date', '<=', Carbon::parse($to)->endOfDay()));

        return CrudController::paginate($request, $query, ['reference', 'note'], fn (Sale $sale) => $sale->toApi());
    }

    public function show(Request $request, Sale $sale)
    {
        $this->ensureBranch($request, $sale);
        abort_unless(
            $request->user()->hasPermission('sales.view') || $sale->created_by === $request->user()->id,
            403,
            'You can only view your own sales.',
        );

        return $sale->load('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard')->toApi();
    }

    /**
     * A branch-limited user must not reach another branch's invoice at all,
     * even for reading: the sale's warehouse decides the branch.
     */
    private function ensureBranch(Request $request, Sale $sale): void
    {
        abort_unless($request->user()->mayUseWarehouse($sale->warehouse_id), 403,
            'This sale belongs to another branch.');
    }

    /** A POS sale. Needs an open register; stock comes from the register's warehouse. */
    public function store(Request $request)
    {
        $data = $request->validate(self::rules());
        $register = RegisterController::openFor($request->user()->id);
        abort_unless($register, 409, 'Open the register before selling.');
        $offline = $request->attributes->get('workspace_internal') === true
            && $request->header('X-Choronai-Offline') === '1';

        return response()->json($this->sales->create($data, $register, offline: $offline)->toApi(), 201);
    }

    public function destroy(Request $request, Sale $sale)
    {
        $this->ensureBranch($request, $sale);

        $this->sales->delete($sale);

        return response()->noContent();
    }

    /** A later payment on a credit / partly paid sale (Sales → Add Payment). */
    public function addPayment(Request $request, Sale $sale)
    {
        $this->ensureBranch($request, $sale);

        $data = $request->validate([
            'method' => ['required', 'in:Cash,ABA / KHQR,Card,Bank transfer,Delivery,Other'],
            'amount' => ['required', 'integer', 'min:1'],
            'paid_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return DB::transaction(function () use ($request, $sale, $data) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $owed = $sale->grand_total - $sale->returned - $sale->paid;
            abort_if($owed <= 0, 409, 'This sale is already paid.');
            $amount = min((int) $data['amount'], $owed);
            $sale->payments()->create([
                'method' => $data['method'], 'amount' => $amount, 'tendered_riel' => $amount, 'tendered_usd' => 0,
                'rate' => Settings::usdRate(), 'paid_at' => Carbon::parse($data['paid_at'] ?? now()),
                'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $paid = $sale->paid + $amount;
            $sale->update(['paid' => $paid, 'payment_status' => $paid >= $sale->grand_total - $sale->returned ? 'paid' : 'partial']);
            $this->syncPaymentMethod($sale);
            Audit::log('add_payment', 'sale', $sale->id, null, ['method' => $data['method'], 'amount' => $amount]);

            return $sale->load('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard')->toApi();
        });
    }

    /** Keeps the sale's headline method in step with its actual payment rows. */
    private function syncPaymentMethod(Sale $sale): void
    {
        $methods = $sale->payments()->pluck('method')->unique()->values();
        $headline = $methods->isEmpty() ? 'Not yet paid' : ($methods->count() === 1 ? $methods->first() : 'Mixed');
        $sale->update(['payment_method' => $headline]);
    }

    /**
     * Correct how a payment was taken (Cash → QR, …) without touching the
     * amount. The owner may fix any sale; a staff member only their own.
     */
    public function updatePayment(Request $request, Sale $sale, Payment $payment)
    {
        abort_unless($payment->sale_id === $sale->id, 404);
        // A sale the cashier made can be moved to another branch afterwards;
        // the old cashier must not keep changing it there.
        $this->ensureBranch($request, $sale);
        $user = $request->user();
        abort_unless($user->isOwner() || $sale->created_by === $user->id, 403,
            'You can only change payments on your own sales.');
        $data = $request->validate([
            'method' => ['required', 'in:Cash,ABA / KHQR,Card,Bank transfer,Delivery,Other'],
        ]);
        $before = $payment->method;
        $payment->update(['method' => $data['method']]);
        $this->syncPaymentMethod($sale);
        Audit::log('update_payment_method', 'sale', $sale->id,
            ['method' => $before], ['method' => $data['method']]);

        return $sale->load('lines', 'payments', 'warehouse', 'customer', 'creator', 'memberCard')->toApi();
    }

    /**
     * Re-cut or correct a posted sale: items, customer, discount, payment,
     * and the details the invoice carries (date, reference, warehouse,
     * attachment). The owner and groups with sales.edit may do this; every
     * changed field is written to the audit log by SaleService.
     */
    public function update(Request $request, Sale $sale)
    {
        $data = $request->validate([
            ...self::rules(),
            'reference' => [
                'nullable', 'string', 'max:60',
                Rule::unique('sales', 'reference')->ignore($sale->id),
            ],
        ]);
        $user = $request->user();
        $this->ensureBranch($request, $sale);
        if (isset($data['warehouse_id'])) {
            abort_unless($user->mayUseWarehouse($data['warehouse_id']), 403,
                'You cannot move a sale to that warehouse.');
        }

        return $this->sales->updateSale($sale, $data)->toApi();
    }

    /** Manager marks an offline sale as checked. */
    public function review(Request $request, Sale $sale)
    {
        $this->ensureBranch($request, $sale);

        $sale->update(['needs_review' => false]);
        $request->attributes->set('workspace_changes', [
            ['collection' => FrontendWorkspace::key('sales'), 'row_id' => (string) $sale->id, 'op' => 'upsert'],
        ]);

        return $sale->load('lines', 'warehouse', 'customer', 'creator', 'memberCard')->toApi();
    }

    public static function rules(): array
    {
        return [
            'id' => ['nullable', 'uuid'],
            'reference' => ['nullable', 'string', 'max:60'],
            'date' => ['nullable', 'date'],
            'customer_id' => ['nullable', 'uuid', 'exists:customers,id'],
            'member_card_no' => ['nullable', 'string', 'exists:member_cards,card_no'],
            'warehouse_id' => ['nullable', 'uuid', 'exists:warehouses,id'],
            'attachment' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'integer', 'min:0'],
            // The cost of the day, snapshotted on the line for the reports.
            'items.*.cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.name' => ['nullable', 'string'],
            'items.*.unit' => ['nullable', 'string'],
            // A percentage gives 1,234.5 riel; the service rounds it, so a
            // decimal from the browser must not fail the whole sync.
            'order_tax' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'shipping' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string'],
            'payment' => ['required', 'array'],
            // The POS methods; "Mixed" = split over several methods (see `payments`),
            // "Not yet paid" = a credit sale.
            'payment.method' => ['required', 'in:Cash,ABA / KHQR,Card,Bank transfer,Delivery,Other,Mixed,Not yet paid'],
            'payment.tendered_riel' => ['nullable', 'numeric', 'min:0'],
            'payment.tendered_usd' => ['nullable', 'numeric', 'min:0'],
            'payment.rate' => ['nullable', 'numeric', 'gt:0'],
            // Cash in riel is charged up to the 100 ៛ note; other payments are exact.
            'payment.round' => ['sometimes', 'boolean'],
            // Split payment: one entry per method, amounts in riel.
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required', 'in:Cash,ABA / KHQR,Card,Bank transfer,Delivery,Other'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
        ];
    }
}
