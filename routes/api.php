<?php

use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\MobileCatalogController;
use App\Http\Controllers\Api\MobileCustomerAuthController;
use App\Http\Controllers\Api\MobilePushController;
use App\Http\Controllers\AreaCatalogController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CrudController;
use App\Http\Controllers\FrontendWorkspaceController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\MobileConfigController;
use App\Http\Controllers\OnlineOrderController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\RewardController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleReturnController;
use App\Http\Controllers\ScaleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockDocumentController;
use App\Http\Controllers\StockLevelController;
use App\Http\Controllers\SuspendedSaleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserGroupController;
use App\Models\MemberCard;
use App\Support\Resources;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Everything is under /api/v1 (see bootstrap/app.php).
// `perm:a,b` = the user's group needs permission a or b (Settings → Group Permissions).
// `throttle:api-user` = 240 calls a minute per signed-in device: far above a busy
// cashier, low enough that a script cannot pull the whole shop quickly.

// Liveness for uptime checks and the load balancer: no auth, no details.
Route::get('health', function () {
    try {
        DB::select('select 1');
    } catch (Throwable) {
        return response()->json(['ok' => false], 503);
    }

    return response()->json(['ok' => true]);
})->middleware('throttle:60,1');

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login-ip');

// Mobile app (Expo): Sanctum bearer tokens. The web keeps its session cookie.
Route::post('mobile/login', [MobileAuthController::class, 'login'])->middleware('throttle:login-ip');
Route::post('mobile/customer/login', [MobileCustomerAuthController::class, 'login'])->middleware('throttle:login-ip');
// App settings and catalog are the same for staff and customers.
Route::get('mobile/config', MobileConfigController::class)->middleware(['auth:sanctum', 'throttle:api-user']);
Route::get('mobile/catalog', MobileCatalogController::class)->middleware(['auth:sanctum', 'throttle:api-user']);
Route::middleware(['auth:sanctum', 'active', 'throttle:api-user'])->prefix('mobile')->group(function () {
    Route::get('me', [MobileAuthController::class, 'me']);
    Route::post('logout', [MobileAuthController::class, 'logout']);
    // Push notifications: the phone registers the Expo token it was given.
    Route::post('device-token', [MobilePushController::class, 'registerToken']);
    Route::delete('device-token', [MobilePushController::class, 'unregisterToken']);
});
// Customer tokens only open these routes; ActiveUser keeps them out of
// every staff route (workspace, POS, lists ...).
Route::middleware(['auth:sanctum', 'throttle:api-user'])->prefix('mobile/customer')->group(function () {
    Route::get('me', [MobileCustomerAuthController::class, 'me']);
    Route::post('change-password', [MobileCustomerAuthController::class, 'changePassword']);
    Route::post('logout', [MobileCustomerAuthController::class, 'logout']);
    Route::post('device-token', [MobilePushController::class, 'registerToken']);
    Route::delete('device-token', [MobilePushController::class, 'unregisterToken']);
});

// Images are public like any website image (random names). Upload needs a sign-in.
Route::get('images/{path}', [ImageController::class, 'show'])->where('path', '.*')->name('images.show');

// Label scale bridge at the branch: pairs with a 6-digit code, then pulls its
// jobs with the token it received (only the hash is stored server-side).
Route::prefix('scale/bridge')->middleware('throttle:120,1')->group(function () {
    Route::post('pair', [ScaleController::class, 'bridgePair'])->middleware('throttle:20,1');
    Route::get('jobs', [ScaleController::class, 'bridgeJobs']);
    Route::post('jobs/{job}/ack', [ScaleController::class, 'bridgeAck']);
    Route::post('heartbeat', [ScaleController::class, 'bridgeHeartbeat']);
});

Route::middleware(['auth:sanctum', 'active', 'throttle:api-user'])->group(function () {
    // The Next.js frontend's collections (see FrontendWorkspaceController).
    Route::get('frontend/workspace', [FrontendWorkspaceController::class, 'show']);
    Route::post('frontend/workspace', [FrontendWorkspaceController::class, 'commit']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/change-password', [AuthController::class, 'changePassword']);

    Route::get('audit/logins', [AuthController::class, 'loginHistory'])->middleware('perm:settings.system,users.view');
    Route::get('audit/activity', [AuditController::class, 'activity'])->middleware('perm:settings.system,users.view');
    Route::get('audit/history/{id}', [AuditController::class, 'history']);

    // People
    Route::get('member-cards/{card}/history', [RewardController::class, 'history'])->middleware('perm:memberCards.view');
    Route::post('member-cards/{card}/redeem', [RewardController::class, 'redeem'])->middleware('perm:memberCards.redeem');
    Route::get('users', [UserController::class, 'index'])->middleware('perm:users.view');
    Route::get('users/{user}/registers', [UserController::class, 'registers'])->middleware('perm:users.view');
    Route::get('users/{user}', [UserController::class, 'show'])->middleware('perm:users.view');
    Route::post('users', [UserController::class, 'store'])->middleware('perm:users.add');
    // A password is set here, never inside the synced users collection.
    Route::put('users/{user}/password', [UserController::class, 'password'])->middleware('perm:users.edit');
    Route::patch('users/{user}', [UserController::class, 'update'])->middleware('perm:users.edit');
    Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware('perm:users.delete');

    Route::get('user-groups', [UserGroupController::class, 'index'])->middleware('perm:users.view');
    Route::post('user-groups', [UserGroupController::class, 'store'])->middleware('perm:users.add');
    Route::patch('user-groups/{group}', [UserGroupController::class, 'update'])->middleware('perm:users.edit');
    Route::delete('user-groups/{group}', [UserGroupController::class, 'destroy'])->middleware('perm:users.delete');
    Route::get('user-groups/{group}/permissions', [UserGroupController::class, 'permissions'])->middleware('perm:users.view');
    Route::put('user-groups/{group}/permissions', [UserGroupController::class, 'updatePermissions'])->middleware('perm:users.edit');

    // Settings
    Route::get('settings/{scope}', [SettingsController::class, 'show'])
        ->middleware('perm:settings.system,settings.edit,settings.pos,settings.mobile');
    Route::put('settings/{scope}', [SettingsController::class, 'update']);
    Route::post('settings/logo', [SettingsController::class, 'logo']);

    // Settings → Mobile App: a push message to every registered phone.
    Route::post('mobile/broadcast', [MobilePushController::class, 'broadcast'])->middleware('perm:settings.mobile');
    Route::get('mobile/broadcasts', [MobilePushController::class, 'broadcasts'])->middleware('perm:settings.mobile');

    // Images (Cloudflare R2 when configured): products, business-images,
    // business-branch-images, user-profile. ImageController checks the permission.
    Route::post('uploads/images', [ImageController::class, 'store']);
    Route::delete('uploads/images/{path}', [ImageController::class, 'destroy'])->where('path', '.*');

    // Simple lists: branches, warehouses, customers, currencies, ... (App\Support\Resources).
    // Reading needs the list's view permission; CrudController checks both read and change.
    $lists = implode('|', array_keys(Resources::all()));
    Route::get('{resource}', [CrudController::class, 'index'])->where('resource', $lists);
    Route::post('{resource}', [CrudController::class, 'store'])->where('resource', $lists);
    Route::get('{resource}/{id}', [CrudController::class, 'show'])->where('resource', $lists)->whereUuid('id');
    Route::patch('{resource}/{id}', [CrudController::class, 'update'])->where('resource', $lists)->whereUuid('id');
    Route::delete('{resource}/{id}', [CrudController::class, 'destroy'])->where('resource', $lists)->whereUuid('id');
    Route::get('member-cards/by-code/{cardNo}', fn (string $cardNo) => MemberCard::with('customer')->where('card_no', $cardNo)->firstOrFail())
        ->middleware('perm:sales.pos,memberCards.view');

    // Products (stock changes only through stock documents and sales)
    Route::get('products', [ProductController::class, 'index'])->middleware('perm:products.view,sales.pos');
    Route::get('products/{product}', [ProductController::class, 'show'])->middleware('perm:products.view,sales.pos');
    Route::post('products', [ProductController::class, 'store'])->middleware('perm:products.add');
    Route::patch('products/{product}', [ProductController::class, 'update'])->middleware('perm:products.edit');
    Route::delete('products/{product}', [ProductController::class, 'destroy'])->middleware('perm:products.delete');
    Route::get('products/{product}/price-history', [ProductController::class, 'priceHistory'])->middleware('perm:products.view');
    Route::get('products/{product}/movements', [ProductController::class, 'movements'])->middleware('perm:stock.view,products.view');
    Route::get('products/{product}/stock-lots', [ProductController::class, 'stockLots'])->middleware('perm:stock.view,products.view');
    Route::post('products/{product}/stock-lots', [ProductController::class, 'correctStockLot'])->middleware('perm:stock.edit');

    // Level 2 assigns categories, products and prices to a Level 3 Area.
    Route::put('catalog/areas/{branch}', [AreaCatalogController::class, 'update'])
        ->middleware('perm:catalog.assign')->whereUuid('branch');

    // Stock Management
    Route::post('stock/adjustments/{id}/approve', [StockDocumentController::class, 'approve'])->middleware('perm:stock.approve');
    Route::post('stock/issues/{id}/receive', [StockDocumentController::class, 'receiveTransfer'])->middleware('perm:stock.receive');
    Route::post('stock/issues/{id}/short', [StockDocumentController::class, 'reportShort'])->middleware('perm:stock.receive');
    Route::post('stock/issues/{id}/accept', [StockDocumentController::class, 'accept'])->middleware('perm:stock.approve');
    Route::post('stock/issues/{id}/reject', [StockDocumentController::class, 'reject'])->defaults('kind', 'issue')->middleware('perm:stock.approve');
    Route::post('stock/adjustments/{id}/reject', [StockDocumentController::class, 'reject'])->defaults('kind', 'adjustment')->middleware('perm:stock.approve');
    Route::get('stock/levels', [StockLevelController::class, 'index'])->middleware('perm:stock.view,products.view');
    foreach (['receives' => ['receive', 'stock.receive'], 'issues' => ['issue', 'stock.issue'], 'adjustments' => ['adjustment', 'stock.add']] as $path => [$kind, $create]) {
        Route::prefix("stock/{$path}")->controller(StockDocumentController::class)->group(function () use ($kind, $create) {
            Route::get('/', 'index')->defaults('kind', $kind)->middleware('perm:stock.view');
            Route::get('{id}', 'show')->defaults('kind', $kind)->middleware('perm:stock.view');
            Route::post('/', 'store')->defaults('kind', $kind)->middleware("perm:{$create}");
            Route::put('{id}', 'update')->defaults('kind', $kind)->middleware('perm:stock.edit');
            Route::delete('{id}', 'destroy')->defaults('kind', $kind)->middleware('perm:stock.delete');
        });
    }

    // POS
    Route::middleware('perm:sales.pos')->group(function () {
        Route::get('registers/current', [RegisterController::class, 'current']);
        Route::post('registers/open', [RegisterController::class, 'open']);
        Route::post('registers/{register}/close', [RegisterController::class, 'close']);
        Route::get('registers/{register}/summary', [RegisterController::class, 'summary']);
        Route::post('sales', [SaleController::class, 'store']);
        Route::get('suspended-sales', [SuspendedSaleController::class, 'index']);
        Route::post('suspended-sales', [SuspendedSaleController::class, 'store']);
        Route::delete('suspended-sales/{suspendedSale}', [SuspendedSaleController::class, 'destroy']);
        Route::post('pos/verify-pin', [PosController::class, 'verifyPin']);
        Route::get('pos/bootstrap', [PosController::class, 'bootstrap']);
        Route::post('pos/sync', [PosController::class, 'sync']);
    });
    Route::get('registers', [RegisterController::class, 'index'])->middleware('perm:sales.registers,users.view');
    Route::get('pos/devices', [PosController::class, 'devices'])->middleware('perm:settings.pos,settings.edit');
    Route::post('pos/devices', [PosController::class, 'registerDevice'])->middleware('perm:settings.pos,settings.edit');

    // Settings → Scale: device list, pairing code, PLU push.
    Route::middleware('perm:settings.pos,settings.edit')->group(function () {
        Route::get('scale/devices', [ScaleController::class, 'index']);
        Route::post('scale/devices', [ScaleController::class, 'store']);
        Route::patch('scale/devices/{device}', [ScaleController::class, 'update']);
        Route::delete('scale/devices/{device}', [ScaleController::class, 'destroy']);
        Route::post('scale/devices/{device}/pair', [ScaleController::class, 'pair']);
        Route::post('scale/queue', [ScaleController::class, 'queue']);
        Route::get('scale/rule', [ScaleController::class, 'rule']);
    });

    // Online Orders: online staff enter orders for a branch; the branch waits,
    // prints the order slip, prepares it and confirms payment into a real Sale.
    // Settings → System Settings → Online Orders closes all of it.
    Route::middleware('online-orders')->group(function () {
        Route::get('online-orders', [OnlineOrderController::class, 'index'])
            ->middleware('perm:onlineOrders.create,onlineOrders.fulfill,onlineOrders.view');
        Route::get('online-orders/feed', [OnlineOrderController::class, 'feed'])
            ->middleware('perm:onlineOrders.fulfill');
        Route::post('online-orders', [OnlineOrderController::class, 'store'])
            ->middleware('perm:onlineOrders.create');
        Route::get('online-orders/{onlineOrder}', [OnlineOrderController::class, 'show'])
            ->middleware('perm:onlineOrders.create,onlineOrders.fulfill,onlineOrders.view')
            ->whereUuid('onlineOrder');
        Route::post('online-orders/{onlineOrder}/accept', [OnlineOrderController::class, 'accept'])
            ->middleware('perm:onlineOrders.fulfill')->whereUuid('onlineOrder');
        Route::post('online-orders/{onlineOrder}/ready', [OnlineOrderController::class, 'ready'])
            ->middleware('perm:onlineOrders.fulfill')->whereUuid('onlineOrder');
        Route::post('online-orders/{onlineOrder}/slip-printed', [OnlineOrderController::class, 'slipPrinted'])
            ->middleware('perm:onlineOrders.fulfill')->whereUuid('onlineOrder');
        Route::post('online-orders/{onlineOrder}/release-slip', [OnlineOrderController::class, 'releaseSlip'])
            ->middleware('perm:onlineOrders.fulfill')->whereUuid('onlineOrder');
        Route::post('online-orders/{onlineOrder}/cancel', [OnlineOrderController::class, 'cancel'])
            ->middleware('perm:onlineOrders.fulfill,onlineOrders.create')->whereUuid('onlineOrder');
        Route::post('online-orders/{onlineOrder}/confirm-payment', [OnlineOrderController::class, 'confirmPayment'])
            ->middleware('perm:onlineOrders.fulfill')->whereUuid('onlineOrder');
    });

    // Sales
    Route::get('sales', [SaleController::class, 'index'])->middleware('perm:sales.view');
    Route::get('sales/{sale}', [SaleController::class, 'show'])->middleware('perm:sales.view,sales.pos');
    Route::delete('sales/{sale}', [SaleController::class, 'destroy'])->middleware('perm:sales.delete,sales.cancel');
    Route::post('sales/{sale}/review', [SaleController::class, 'review'])->middleware('perm:sales.edit');
    // Re-cut or correct a posted sale (owner or a group with sales.edit).
    Route::put('sales/{sale}', [SaleController::class, 'update'])->middleware('perm:sales.edit');
    Route::post('sales/{sale}/payments', [SaleController::class, 'addPayment'])->middleware('perm:sales.payments');
    // Correct a payment's method (Cash → QR …); the controller limits staff to their own sales.
    Route::patch('sales/{sale}/payments/{payment}', [SaleController::class, 'updatePayment'])->middleware('perm:sales.pos,sales.payments');
    Route::get('sale-returns', [SaleReturnController::class, 'index'])->middleware('perm:sales.view,sales.returns');
    Route::get('sale-returns/{saleReturn}', [SaleReturnController::class, 'show'])->middleware('perm:sales.view,sales.returns');
    Route::post('sale-returns', [SaleReturnController::class, 'store'])->middleware('perm:sales.returns');
    Route::delete('sale-returns/{saleReturn}', [SaleReturnController::class, 'destroy'])->middleware('perm:sales.delete');
});
