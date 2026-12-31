<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\BatchController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CrateController;
use App\Http\Controllers\CrateTypeController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerFieldController;
use App\Http\Controllers\CustomerGroupController;
use App\Http\Controllers\DamagedStockController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DeliveryNoteController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\EscalationController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InvoiceAccountController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PlaceholderController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PriceOverviewController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PurchaseFileController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SalesmanAccountController;
use App\Http\Controllers\SavedSaleController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplyController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// ---- Guests: sign in, password recovery -----------------------------------------
// Single-store build: no public sign-up. Admin/business accounts are provisioned
// directly (see `php artisan business:create`); staff are added in-app by the admin.
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');
    Route::get('/login/code', [LoginController::class, 'codeForm'])->name('login.code');
    Route::post('/login/code', [LoginController::class, 'codeVerify'])->name('login.code.verify');
    Route::post('/login/code/resend', [LoginController::class, 'resendCode'])->name('login.code.resend');

    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'form'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->name('password.update');
});

// ---- Signed in -------------------------------------------------------------------
Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    Route::group([], function () {
        // Landing: first page the signed-in role may open (Dashboard when permitted).
        Route::get('/', function () {
            $user = auth()->user();
            foreach (config('navigation') as $section) {
                foreach ($section['items'] as $item) {
                    if ($item['phase'] === null && (! $item['permission'] || $user->hasPermission($item['permission']))) {
                        return redirect()->route($item['route']);
                    }
                }
            }
            abort(403);
        })->name('home');

        Route::get('/dashboard', DashboardController::class)->middleware('permission:dashboard.view')->name('dashboard');

        Route::get('/my-account', [AccountController::class, 'edit'])->name('account.edit');
        Route::put('/my-account/profile', [AccountController::class, 'updateProfile'])->name('account.profile');
        Route::put('/my-account/password', [AccountController::class, 'updatePassword'])->name('account.password');

        // Team
        Route::get('/users', [UserController::class, 'index'])->middleware('permission:team.view')->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->middleware('permission:team.create')->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->middleware('permission:team.create')->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->middleware('permission:team.edit')->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:team.edit')->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware('permission:team.delete')->name('users.destroy');
        Route::get('/users/{user}/transactions', [UserController::class, 'transactions'])->middleware('permission:team.view')->name('users.transactions');

        // Activity Logs
        Route::get('/logs', [ActivityLogController::class, 'index'])->middleware('permission:logs.view')->name('logs.index');
        Route::get('/logs/export', [ActivityLogController::class, 'export'])->middleware(['permission:logs.view', 'permission:logs.export'])->name('logs.export');

        // Roles
        Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles.view')->name('roles.index');
        Route::get('/roles/create', [RoleController::class, 'create'])->middleware('permission:roles.create')->name('roles.create');
        Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:roles.create')->name('roles.store');
        Route::get('/roles/{role}', [RoleController::class, 'show'])->middleware('permission:roles.view')->name('roles.show');
        Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->middleware('permission:roles.edit')->name('roles.edit');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:roles.edit')->name('roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:roles.delete')->name('roles.destroy');

        // Settings
        Route::get('/settings', [SettingsController::class, 'index'])->middleware('permission:settings.view')->name('settings.index');
        Route::get('/settings/{group}', [SettingsController::class, 'show'])->middleware('permission:settings.view')->name('settings.show');
        Route::put('/settings/{group}', [SettingsController::class, 'update'])->middleware('permission:settings.edit')->name('settings.update');
        Route::post('/settings-tax/records', [SettingsController::class, 'storeTax'])->middleware('permission:settings.edit')->name('settings.tax.store');
        Route::put('/settings-tax/records/{tax}', [SettingsController::class, 'updateTax'])->middleware('permission:settings.edit')->name('settings.tax.update');

        // Inventory — Products master data (Section 9)
        Route::get('/products', [ProductController::class, 'index'])->middleware('permission:products.view')->name('products.index');
        Route::get('/products/create', [ProductController::class, 'create'])->middleware('permission:products.create')->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->middleware('permission:products.create')->name('products.store');
        Route::get('/products/import/template', [ProductController::class, 'template'])->middleware('permission:products.create')->name('products.import.template');
        Route::post('/products/import', [ProductController::class, 'import'])->middleware('permission:products.create')->name('products.import');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->middleware('permission:products.edit')->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('permission:products.edit')->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->middleware('permission:products.delete')->name('products.destroy');

        Route::get('/categories/manage', [CategoryController::class, 'index'])->middleware('permission:categories.view')->name('categories.manage');
        Route::post('/categories', [CategoryController::class, 'store'])->middleware('permission:categories.create')->name('categories.store');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->middleware('permission:categories.edit')->name('categories.update');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->middleware('permission:categories.delete')->name('categories.destroy');

        Route::get('/brands/manage', [BrandController::class, 'index'])->middleware('permission:brands.view')->name('brands.manage');
        Route::post('/brands', [BrandController::class, 'store'])->middleware('permission:brands.create')->name('brands.store');
        Route::put('/brands/{brand}', [BrandController::class, 'update'])->middleware('permission:brands.edit')->name('brands.update');
        Route::delete('/brands/{brand}', [BrandController::class, 'destroy'])->middleware('permission:brands.delete')->name('brands.destroy');

        Route::get('/services', [ServiceController::class, 'index'])->middleware('permission:services.view')->name('services.index');
        Route::get('/services/create', [ServiceController::class, 'create'])->middleware('permission:services.create')->name('services.create');
        Route::post('/services', [ServiceController::class, 'store'])->middleware('permission:services.create')->name('services.store');
        Route::get('/services/{service}/edit', [ServiceController::class, 'edit'])->middleware('permission:services.edit')->name('services.edit');
        Route::put('/services/{service}', [ServiceController::class, 'update'])->middleware('permission:services.edit')->name('services.update');
        Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->middleware('permission:services.delete')->name('services.destroy');

        // POS checkout (Section 7)
        Route::get('/sales/create', [PosController::class, 'create'])->middleware('permission:sales.create')->name('sales.create');
        Route::get('/sales/saved', [SavedSaleController::class, 'waiting'])->middleware('permission:sales.complete')->name('sales.waiting');
        Route::get('/sales/saved/{saved}', [PosController::class, 'create'])->middleware('permission:sales.complete')->whereNumber('saved')->name('sales.waiting.open');
        Route::post('/sales', [PosController::class, 'store'])->middleware('permission:sales.complete')->name('sales.store');
        Route::get('/pos/saved', [SavedSaleController::class, 'index'])->middleware('permission:sales.create')->name('sales.saved');
        Route::post('/pos/saved', [SavedSaleController::class, 'store'])->middleware('permission:sales.create')->name('sales.saved.store');
        Route::get('/pos/saved/{saved}/docket', [SavedSaleController::class, 'docket'])->middleware('permission:sales.create,sales.complete')->whereNumber('saved')->name('sales.saved.docket');
        Route::delete('/pos/saved/{saved}', [SavedSaleController::class, 'destroy'])->middleware('permission:sales.create,sales.complete')->whereNumber('saved')->name('sales.saved.destroy');
        Route::post('/pos/customers', [PosController::class, 'storeCustomer'])->middleware('permission:customers.create')->name('sales.customer');
        Route::post('/pos/authorization-code', [PosController::class, 'sendCode'])->middleware(['permission:sales.complete', 'throttle:5,1'])->name('sales.code');
        Route::get('/sales/{sale}/receipt', [PosController::class, 'receipt'])->middleware('permission:sales.view,sales.complete')->whereNumber('sale')->name('sales.receipt');

        // Sales History (Section 8)
        Route::get('/sales', [SalesController::class, 'index'])->middleware('permission:sales.view')->name('sales.index');
        Route::get('/sales/export', [SalesController::class, 'export'])->middleware('permission:sales.view')->name('sales.export');
        Route::get('/sales/import/template', [SalesController::class, 'template'])->middleware('permission:sales.edit')->name('sales.import.template');
        Route::post('/sales/import', [SalesController::class, 'import'])->middleware('permission:sales.edit')->name('sales.import');
        Route::get('/sales/{sale}', [SalesController::class, 'show'])->middleware('permission:sales.view')->whereNumber('sale')->name('sales.show');
        Route::delete('/sales/{sale}', [SalesController::class, 'destroy'])->whereNumber('sale')->name('sales.destroy');
        Route::post('/sales/{sale}/refund', [SalesController::class, 'refund'])->middleware('permission:sales.refund')->whereNumber('sale')->name('sales.refund');

        // Returns & Cancellations (Section 8)
        Route::get('/sales/returns', [ReturnController::class, 'index'])->middleware('permission:returns.view')->name('sales.returns');
        Route::get('/sales/returns/create', [ReturnController::class, 'create'])->middleware('permission:returns.create')->name('sales.returns.create');
        Route::post('/sales/returns', [ReturnController::class, 'store'])->middleware('permission:returns.create')->name('sales.returns.store');
        Route::get('/sales/returns/held', [ReturnController::class, 'held'])->middleware('permission:returns.view')->name('sales.returns.held');
        Route::post('/sales/returns/held/{heldLoad}', [ReturnController::class, 'release'])->middleware('permission:returns.create')->whereNumber('heldLoad')->name('sales.returns.held.release');
        Route::get('/sales/returns/{saleReturn}', [ReturnController::class, 'show'])->middleware('permission:returns.view')->whereNumber('saleReturn')->name('sales.returns.show');

        // Cash Register (Section 8)
        Route::get('/registers', [RegisterController::class, 'index'])->middleware('permission:registers.view')->name('registers.index');
        Route::get('/registers/history', [RegisterController::class, 'history'])->middleware('permission:registers.view')->name('registers.history');
        Route::get('/registers/{register}', [RegisterController::class, 'show'])->middleware('permission:registers.view')->whereNumber('register')->name('registers.show');
        Route::post('/registers/open', [RegisterController::class, 'open'])->middleware('permission:registers.manage')->name('registers.open');
        Route::post('/registers/{register}/float', [RegisterController::class, 'float'])->middleware('permission:registers.manage')->whereNumber('register')->name('registers.float');
        Route::post('/registers/{register}/cash', [RegisterController::class, 'move'])->middleware('permission:registers.manage')->whereNumber('register')->name('registers.cash');
        Route::get('/registers/{register}/close', [RegisterController::class, 'closeForm'])->middleware('permission:registers.manage')->whereNumber('register')->name('registers.close');
        Route::post('/registers/{register}/close', [RegisterController::class, 'close'])->middleware('permission:registers.manage')->whereNumber('register')->name('registers.close.store');

        // Customers (Section 11)
        Route::get('/customers', [CustomerController::class, 'index'])->middleware('permission:customers.view')->name('customers.index');
        Route::get('/customers/groups', [CustomerGroupController::class, 'index'])->middleware('permission:customers.view')->name('customers.groups');
        Route::post('/customers/groups', [CustomerGroupController::class, 'store'])->middleware('permission:customers.create')->name('customers.groups.store');
        Route::put('/customers/groups/{group}', [CustomerGroupController::class, 'update'])->middleware('permission:customers.edit')->whereNumber('group')->name('customers.groups.update');
        Route::delete('/customers/groups/{group}', [CustomerGroupController::class, 'destroy'])->middleware('permission:customers.delete')->whereNumber('group')->name('customers.groups.destroy');
        Route::get('/customers/create', [CustomerController::class, 'create'])->middleware('permission:customers.create')->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->middleware('permission:customers.create')->name('customers.store');
        Route::get('/customers/import/template', [CustomerController::class, 'template'])->middleware('permission:customers.create')->name('customers.import.template');
        Route::post('/customers/import', [CustomerController::class, 'import'])->middleware('permission:customers.create')->name('customers.import');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->middleware('permission:customers.view')->whereNumber('customer')->name('customers.show');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->middleware('permission:customers.edit')->whereNumber('customer')->name('customers.edit');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->middleware('permission:customers.edit')->whereNumber('customer')->name('customers.update');
        Route::post('/customers/{customer}/block', [CustomerController::class, 'block'])->middleware('permission:customers.edit')->whereNumber('customer')->name('customers.block');

        Route::post('/settings-customer-fields', [CustomerFieldController::class, 'store'])->middleware('permission:settings.edit')->name('settings.fields.store');
        Route::put('/settings-customer-fields/{field}', [CustomerFieldController::class, 'update'])->middleware('permission:settings.edit')->whereNumber('field')->name('settings.fields.update');
        Route::delete('/settings-customer-fields/{field}', [CustomerFieldController::class, 'destroy'])->middleware('permission:settings.edit')->whereNumber('field')->name('settings.fields.destroy');

        // Credit Sales & Debts (Section 8)
        Route::get('/credits', [CreditController::class, 'index'])->middleware('permission:credits.view')->name('credits.index');
        Route::get('/credits/debtors.xlsx', [CreditController::class, 'debtors'])->middleware('permission:credits.view')->name('credits.debtors');
        Route::get('/credits/debts/create', [CreditController::class, 'create'])->middleware('permission:credits.manage_payments,customers.pay_credit')->name('credits.debts.create');
        Route::post('/credits/debts', [CreditController::class, 'store'])->middleware('permission:credits.manage_payments,customers.pay_credit')->name('credits.debts.store');
        Route::post('/credits/authorization-code', [CreditController::class, 'sendCode'])->middleware(['permission:credits.manage_payments,customers.pay_credit', 'throttle:5,1'])->name('credits.code');
        Route::get('/credits/{credit}', [CreditController::class, 'show'])->middleware('permission:credits.view')->whereNumber('credit')->name('credits.show');
        Route::put('/credits/{credit}', [CreditController::class, 'update'])->middleware('permission:credits.view')->whereNumber('credit')->name('credits.update');
        Route::delete('/credits/{credit}', [CreditController::class, 'destroy'])->middleware('permission:credits.view')->whereNumber('credit')->name('credits.destroy');
        Route::post('/credits/{credit}/payments', [CreditController::class, 'pay'])->middleware('permission:credits.manage_payments,customers.pay_credit')->whereNumber('credit')->name('credits.pay');
        // Owner only (checked in the service): a wrongly entered payment.
        Route::delete('/credit-payments/{payment}', [CreditController::class, 'removePayment'])->middleware('permission:credits.view')->whereNumber('payment')->name('credits.payments.remove');

        // Invoices and Delivery Notes (Section 8)
        Route::get('/invoices/payment-accounts', [InvoiceAccountController::class, 'edit'])->middleware('permission:settings.edit')->name('invoices.accounts');
        Route::put('/invoices/payment-accounts', [InvoiceAccountController::class, 'update'])->middleware('permission:settings.edit')->name('invoices.accounts.update');
        Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('permission:invoices.view')->name('invoices.index');
        Route::get('/invoices/create', [InvoiceController::class, 'create'])->middleware('permission:invoices.create')->name('invoices.create');
        Route::post('/invoices', [InvoiceController::class, 'store'])->middleware('permission:invoices.create')->name('invoices.store');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->middleware('permission:invoices.view')->whereNumber('invoice')->name('invoices.show');
        Route::get('/invoices/{invoice}/print', [InvoiceController::class, 'print'])->middleware('permission:invoices.view')->whereNumber('invoice')->name('invoices.print');
        Route::get('/invoices/{invoice}/edit', [InvoiceController::class, 'edit'])->middleware('permission:invoices.edit')->whereNumber('invoice')->name('invoices.edit');
        Route::put('/invoices/{invoice}', [InvoiceController::class, 'update'])->middleware('permission:invoices.edit')->whereNumber('invoice')->name('invoices.update');
        Route::post('/invoices/{invoice}/paid', [InvoiceController::class, 'paid'])->middleware('permission:invoices.create')->whereNumber('invoice')->name('invoices.paid');
        Route::post('/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->middleware('permission:invoices.edit')->whereNumber('invoice')->name('invoices.cancel');
        Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware('permission:invoices.delete')->whereNumber('invoice')->name('invoices.destroy');

        Route::post('/invoices/{invoice}/delivery-note', [DeliveryNoteController::class, 'store'])->middleware('permission:invoices.create')->whereNumber('invoice')->name('delivery-notes.store');
        Route::get('/delivery-notes/{note}', [DeliveryNoteController::class, 'show'])->middleware('permission:invoices.view')->whereNumber('note')->name('delivery-notes.show');
        Route::get('/delivery-notes/{note}/print', [DeliveryNoteController::class, 'print'])->middleware('permission:invoices.view')->whereNumber('note')->name('delivery-notes.print');
        Route::put('/delivery-notes/{note}', [DeliveryNoteController::class, 'update'])->middleware('permission:invoices.edit')->whereNumber('note')->name('delivery-notes.update');
        Route::delete('/delivery-notes/{note}', [DeliveryNoteController::class, 'destroy'])->middleware('permission:invoices.delete')->whereNumber('note')->name('delivery-notes.destroy');

        // Drivers and Deliveries (Section 14)
        Route::get('/deliveries', [DeliveryController::class, 'index'])->middleware('permission:deliveries.view')->name('deliveries.index');
        Route::get('/deliveries/create', [DeliveryController::class, 'create'])->middleware('permission:deliveries.manage')->name('deliveries.create');
        Route::post('/deliveries', [DeliveryController::class, 'store'])->middleware('permission:deliveries.manage')->name('deliveries.store');
        Route::get('/deliveries/{delivery}', [DeliveryController::class, 'show'])->middleware('permission:deliveries.view')->whereNumber('delivery')->name('deliveries.show');
        Route::put('/deliveries/{delivery}', [DeliveryController::class, 'update'])->middleware('permission:deliveries.manage')->whereNumber('delivery')->name('deliveries.update');
        Route::put('/deliveries/{delivery}/driver', [DeliveryController::class, 'driver'])->middleware('permission:deliveries.manage')->whereNumber('delivery')->name('deliveries.driver');
        Route::post('/deliveries/{delivery}/status', [DeliveryController::class, 'status'])->middleware('permission:deliveries.manage')->whereNumber('delivery')->name('deliveries.status');

        Route::post('/settings-drivers', [DriverController::class, 'store'])->middleware('permission:deliveries.manage_drivers')->name('settings.drivers.store');
        Route::put('/settings-drivers/{driver}', [DriverController::class, 'update'])->middleware('permission:deliveries.manage_drivers')->whereNumber('driver')->name('settings.drivers.update');
        Route::delete('/settings-drivers/{driver}', [DriverController::class, 'destroy'])->middleware('permission:deliveries.manage_drivers')->whereNumber('driver')->name('settings.drivers.destroy');

        // The cashier settles each salesman's money.
        Route::middleware('permission:registers.manage')->group(function () {
            Route::get('/salesman-accounts', [SalesmanAccountController::class, 'index'])->name('accounts.index');
            Route::get('/salesman-accounts/{driver}', [SalesmanAccountController::class, 'show'])->whereNumber('driver')->name('accounts.show');
            Route::post('/salesman-accounts/{driver}/money', [SalesmanAccountController::class, 'receive'])->whereNumber('driver')->name('accounts.money');
            Route::post('/salesman-accounts/{driver}/code', [SalesmanAccountController::class, 'sendCode'])->middleware('throttle:5,1')->whereNumber('driver')->name('accounts.code');
        });

        // Empty Crates (Section 14)
        Route::get('/crates', [CrateController::class, 'index'])->middleware('permission:crates.view')->name('crates.index');
        Route::get('/crates/return', [CrateController::class, 'create'])->middleware('permission:crates.manage')->name('crates.return');
        Route::delete('/crates/entries/{entry}', [CrateController::class, 'destroy'])->whereNumber('entry')->name('crates.entries.destroy');
        Route::post('/crates/return', [CrateController::class, 'store'])->middleware('permission:crates.manage')->name('crates.return.store');
        Route::post('/settings-crates', [CrateTypeController::class, 'store'])->middleware('permission:settings.edit')->name('settings.crates.store');
        Route::put('/settings-crates/{type}', [CrateTypeController::class, 'update'])->middleware('permission:settings.edit')->whereNumber('type')->name('settings.crates.update');
        Route::delete('/settings-crates/{type}', [CrateTypeController::class, 'destroy'])->middleware('permission:settings.edit')->whereNumber('type')->name('settings.crates.destroy');

        // Suppliers (Section 10)
        Route::get('/suppliers', [SupplierController::class, 'index'])->middleware('permission:suppliers.view')->name('suppliers.index');
        Route::get('/suppliers/create', [SupplierController::class, 'create'])->middleware('permission:suppliers.create')->name('suppliers.create');
        Route::post('/suppliers', [SupplierController::class, 'store'])->middleware('permission:suppliers.create')->name('suppliers.store');
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->middleware('permission:suppliers.view')->whereNumber('supplier')->name('suppliers.show');
        Route::get('/suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->middleware('permission:suppliers.edit')->whereNumber('supplier')->name('suppliers.edit');
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('permission:suppliers.edit')->whereNumber('supplier')->name('suppliers.update');
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->middleware('permission:suppliers.delete')->whereNumber('supplier')->name('suppliers.destroy');

        // Purchases (Section 10)
        Route::get('/price-overview', [PriceOverviewController::class, 'index'])->middleware('permission:purchases.view')->name('prices.index');
        Route::get('/price-overview/orders', [PriceOverviewController::class, 'orders'])->middleware('permission:purchases.view')->name('prices.orders');
        Route::get('/price-overview/download.xlsx', [PriceOverviewController::class, 'export'])->middleware('permission:purchases.view')->name('prices.export');
        Route::delete('/price-overview', [PriceOverviewController::class, 'clear'])->middleware('permission:purchases.view')->name('prices.clear');
        Route::get('/price-overview/{product}', [PriceOverviewController::class, 'show'])->middleware('permission:purchases.view')->whereNumber('product')->name('prices.show');
        Route::get('/purchases', [PurchaseController::class, 'index'])->middleware('permission:purchases.view')->name('purchases.index');
        Route::get('/purchases/create', [PurchaseController::class, 'create'])->middleware('permission:purchases.create')->name('purchases.create');
        Route::post('/purchases', [PurchaseController::class, 'store'])->middleware('permission:purchases.create')->name('purchases.store');
        Route::post('/purchases/authorization-code', [PurchaseController::class, 'sendCode'])->middleware(['permission:purchases.create,purchases.edit', 'throttle:5,1'])->name('purchases.code');
        Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])->middleware('permission:purchases.view')->whereNumber('purchase')->name('purchases.show');
        Route::post('/purchases/{purchase}/files', [PurchaseFileController::class, 'store'])->middleware('permission:purchases.create,purchases.edit')->whereNumber('purchase')->name('purchases.files.store');
        Route::get('/purchases/{purchase}/files/{file}', [PurchaseFileController::class, 'show'])->middleware('permission:purchases.view')->whereNumber('purchase')->name('purchases.files.show');
        Route::delete('/purchases/{purchase}/files/{file}', [PurchaseFileController::class, 'destroy'])->middleware('permission:purchases.view')->whereNumber('purchase')->name('purchases.files.destroy');
        Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy'])->middleware('permission:purchases.view')->whereNumber('purchase')->name('purchases.destroy');
        Route::get('/purchases/{purchase}/print', [PurchaseController::class, 'print'])->middleware('permission:purchases.view')->whereNumber('purchase')->name('purchases.print');
        Route::get('/purchases/{purchase}/edit', [PurchaseController::class, 'edit'])->middleware('permission:purchases.edit')->whereNumber('purchase')->name('purchases.edit');
        Route::put('/purchases/{purchase}', [PurchaseController::class, 'update'])->middleware('permission:purchases.edit')->whereNumber('purchase')->name('purchases.update');
        Route::post('/purchases/{purchase}/payments', [PurchaseController::class, 'pay'])->middleware('permission:purchases.edit')->whereNumber('purchase')->name('purchases.pay');
        Route::get('/purchases/{purchase}/return', [PurchaseController::class, 'returnForm'])->middleware('permission:purchases.edit')->whereNumber('purchase')->name('purchases.return');
        Route::post('/purchases/{purchase}/return', [PurchaseController::class, 'storeReturn'])->middleware('permission:purchases.edit')->whereNumber('purchase')->name('purchases.return.store');

        // Purchase orders
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('permission:purchase_orders.view')->name('purchase-orders.index');
        Route::get('/purchase-orders/create', [PurchaseOrderController::class, 'create'])->middleware('permission:purchase_orders.create')->name('purchase-orders.create');
        Route::post('/purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('permission:purchase_orders.create')->name('purchase-orders.store');
        Route::post('/purchase-orders/authorization-code', [PurchaseOrderController::class, 'sendCode'])->middleware(['permission:purchase_orders.receive', 'throttle:5,1'])->name('purchase-orders.code');
        Route::get('/purchase-orders/{order}', [PurchaseOrderController::class, 'show'])->middleware('permission:purchase_orders.view')->whereNumber('order')->name('purchase-orders.show');
        Route::get('/purchase-orders/{order}/edit', [PurchaseOrderController::class, 'edit'])->middleware('permission:purchase_orders.edit')->whereNumber('order')->name('purchase-orders.edit');
        Route::put('/purchase-orders/{order}', [PurchaseOrderController::class, 'update'])->middleware('permission:purchase_orders.edit')->whereNumber('order')->name('purchase-orders.update');
        Route::get('/purchase-orders/{order}/print', [PurchaseOrderController::class, 'print'])->middleware('permission:purchase_orders.view')->whereNumber('order')->name('purchase-orders.print');
        Route::post('/purchase-orders/{order}/status', [PurchaseOrderController::class, 'status'])->middleware('permission:purchase_orders.edit')->whereNumber('order')->name('purchase-orders.status');
        Route::get('/purchase-orders/{order}/receive', [PurchaseOrderController::class, 'receiveForm'])->middleware('permission:purchase_orders.receive')->whereNumber('order')->name('purchase-orders.receive');
        Route::post('/purchase-orders/{order}/receive', [PurchaseOrderController::class, 'receive'])->middleware('permission:purchase_orders.receive')->whereNumber('order')->name('purchase-orders.receive.store');

        // Reports (Section 13)
        Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view')->name('reports.index');
        Route::get('/reports/{report}', [ReportController::class, 'show'])->middleware('permission:reports.view')->whereAlpha('report')->name('reports.show');
        Route::get('/reports/{report}/print', [ReportController::class, 'print'])->middleware('permission:reports.view')->whereAlpha('report')->name('reports.print');
        Route::get('/reports/{report}/pdf', [ReportController::class, 'pdf'])->middleware('permission:reports.export')->whereAlpha('report')->name('reports.pdf');
        Route::get('/reports/{report}/excel', [ReportController::class, 'excel'])->middleware('permission:reports.export')->whereAlpha('report')->name('reports.excel');

        // Incoming Supply (Section 10): the warehouse sends, the store accepts
        Route::get('/supplies/incoming', [SupplyController::class, 'index'])->middleware('permission:purchase_orders.view')->name('supplies.incoming');
        Route::get('/supplies/incoming/{supply}', [SupplyController::class, 'show'])->middleware('permission:purchase_orders.view')->whereNumber('supply')->name('supplies.show');
        Route::post('/supplies/incoming/{supply}/accept', [SupplyController::class, 'accept'])->middleware('permission:purchase_orders.receive')->whereNumber('supply')->name('supplies.accept');
        Route::post('/supplies/incoming/{supply}/reject', [SupplyController::class, 'reject'])->middleware('permission:purchase_orders.receive')->whereNumber('supply')->name('supplies.reject');
        Route::get('/purchase-orders/{order}/supply', [SupplyController::class, 'create'])->middleware('permission:purchase_orders.edit')->whereNumber('order')->name('supplies.create');
        Route::post('/purchase-orders/{order}/supply', [SupplyController::class, 'store'])->middleware('permission:purchase_orders.edit')->whereNumber('order')->name('supplies.store');

        // Expenses (Section 12)
        Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('permission:expenses.view')->name('expenses.index');
        Route::get('/expenses/create', [ExpenseController::class, 'create'])->middleware('permission:expenses.create')->name('expenses.create');
        Route::post('/expenses', [ExpenseController::class, 'store'])->middleware('permission:expenses.create')->name('expenses.store');
        Route::get('/expenses/import/template', [ExpenseController::class, 'template'])->middleware('permission:expenses.create')->name('expenses.import.template');
        Route::post('/expenses/import', [ExpenseController::class, 'import'])->middleware('permission:expenses.create')->name('expenses.import');
        Route::get('/expenses/{expense}/edit', [ExpenseController::class, 'edit'])->middleware('permission:expenses.edit')->whereNumber('expense')->name('expenses.edit');
        Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses.edit')->whereNumber('expense')->name('expenses.update');
        Route::get('/escalations', [EscalationController::class, 'index'])->middleware('permission:escalations.create')->name('escalations.index');
        Route::get('/escalations/create', [EscalationController::class, 'create'])->middleware('permission:escalations.create')->name('escalations.create');
        Route::post('/escalations', [EscalationController::class, 'store'])->middleware('permission:escalations.create')->name('escalations.store');
        Route::get('/escalations/{escalation}', [EscalationController::class, 'show'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.show');
        Route::post('/escalations/{escalation}/comment', [EscalationController::class, 'comment'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.comment');
        Route::post('/escalations/{escalation}/status', [EscalationController::class, 'status'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.status');
        Route::post('/escalations/{escalation}/assign', [EscalationController::class, 'assign'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.assign');
        Route::get('/escalations/{escalation}/files/{file}', [EscalationController::class, 'file'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.file');
        Route::post('/expenses/{expense}/approve', [ExpenseController::class, 'approve'])->middleware('permission:expenses.view')->whereNumber('expense')->name('expenses.approve');
        Route::post('/expenses/{expense}/reject', [ExpenseController::class, 'reject'])->middleware('permission:expenses.view')->whereNumber('expense')->name('expenses.reject');
        Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('permission:expenses.delete')->whereNumber('expense')->name('expenses.destroy');

        // Stock control: counts with approval, damaged stock, batches
        Route::get('/stock-reconciliation/create', [StockCountController::class, 'create'])->middleware('permission:stock_adjustments.create')->name('stock.reconcile');
        Route::post('/stock-reconciliation', [StockCountController::class, 'store'])->middleware('permission:stock_adjustments.create')->name('stock.reconcile.store');
        Route::delete('/stock-reconciliation/draft', [StockCountController::class, 'discard'])->middleware('permission:stock_adjustments.create')->name('stock.reconcile.discard');
        Route::get('/stock-adjustments', [StockCountController::class, 'index'])->middleware('permission:stock_adjustments.view')->name('stock.adjustments');
        Route::get('/stock-adjustments/{count}', [StockCountController::class, 'show'])->middleware('permission:stock_adjustments.view')->whereNumber('count')->name('stock.adjustments.show');
        Route::post('/stock-adjustments/{count}/approve', [StockCountController::class, 'approve'])->middleware('permission:stock_adjustments.approve')->whereNumber('count')->name('stock.adjustments.approve');
        Route::post('/stock-adjustments/{count}/reject', [StockCountController::class, 'reject'])->middleware('permission:stock_adjustments.approve')->whereNumber('count')->name('stock.adjustments.reject');
        Route::get('/damaged-stock', [DamagedStockController::class, 'index'])->middleware('permission:stock_adjustments.view')->name('damaged.index');
        Route::get('/damaged-stock/create', [DamagedStockController::class, 'create'])->middleware('permission:products.edit')->name('damaged.create');
        Route::post('/damaged-stock', [DamagedStockController::class, 'store'])->middleware('permission:products.edit')->name('damaged.store');
        Route::post('/damaged-stock/send-back', [DamagedStockController::class, 'sendBack'])->middleware(['permission:stock_adjustments.view', 'permission:products.edit'])->name('damaged.send');
        Route::post('/damaged-stock/{record}/keep', [DamagedStockController::class, 'keepBack'])->middleware(['permission:stock_adjustments.view', 'permission:products.edit'])->whereNumber('record')->name('damaged.keep');
        Route::post('/damaged-stock/{record}/approve', [DamagedStockController::class, 'approve'])->middleware('permission:stock_adjustments.approve')->whereNumber('record')->name('damaged.approve');
        Route::post('/damaged-stock/{record}/reject', [DamagedStockController::class, 'reject'])->middleware('permission:stock_adjustments.approve')->whereNumber('record')->name('damaged.reject');
        Route::get('/batches', [BatchController::class, 'index'])->middleware('permission:products.view')->name('batches.index');

        // Modules from later phases: gated placeholders so the sidebar is complete (Section 5).
        foreach (config('navigation') as $section) {
            foreach ($section['items'] as $item) {
                if ($item['phase'] === null) {
                    continue;
                }
                $route = Route::get($item['uri'], fn () => app(PlaceholderController::class)(request(), $item['label'], $item['phase']))
                    ->name($item['route']);
                if ($item['permission']) {
                    $route->middleware('permission:'.$item['permission']);
                }
            }
        }
    });
});
