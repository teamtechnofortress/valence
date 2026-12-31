<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EscalationController;
use App\Http\Controllers\Api\V1\HeldLoadController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\ModuleController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\TillController;
use App\Http\Controllers\SavedSaleController;
use Illuminate\Support\Facades\Route;

// The Android app, under /api/v1. Same services, permissions and ledger as the website.
Route::name('api.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login');
    Route::post('/login/code', [AuthController::class, 'code'])->middleware('throttle:10,1')->name('login.code');

    Route::middleware('api.token')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/dashboard', DashboardController::class)->middleware('permission:dashboard.view')->name('dashboard');

        // Till
        Route::get('/till', [TillController::class, 'show'])->middleware('permission:sales.create,sales.complete')->name('till');
        Route::post('/till/quote', [TillController::class, 'quote'])->middleware('permission:sales.create,sales.complete')->name('till.quote');
        Route::post('/till/customers', [TillController::class, 'storeCustomer'])->middleware('permission:customers.create')->name('till.customer');
        Route::post('/till/authorization-code', [TillController::class, 'sendCode'])->middleware(['permission:sales.complete', 'throttle:5,1'])->name('till.code');
        Route::post('/sales', [TillController::class, 'store'])->middleware('permission:sales.complete')->name('sales.store');

        // Saved sales, presales and dockets
        Route::get('/saved-sales', [SavedSaleController::class, 'index'])->middleware('permission:sales.create,sales.complete')->name('saved.index');
        Route::post('/saved-sales', [SavedSaleController::class, 'store'])->middleware('permission:sales.create')->name('saved.store');
        Route::get('/saved-sales/{saved}', [TillController::class, 'savedSale'])->middleware('permission:sales.create,sales.complete')->whereNumber('saved')->name('saved.show');
        Route::get('/saved-sales/{saved}/docket', [TillController::class, 'docketSlip'])->middleware('permission:sales.create,sales.complete')->whereNumber('saved')->name('saved.docket');
        Route::get('/saved-sales/{saved}/docket/pdf', [TillController::class, 'docketPdf'])->middleware('permission:sales.create,sales.complete')->whereNumber('saved')->name('saved.docket.pdf');
        Route::delete('/saved-sales/{saved}', [SavedSaleController::class, 'destroy'])->middleware('permission:sales.create,sales.complete')->whereNumber('saved')->name('saved.destroy');

        // Sales History
        Route::get('/sales', [SaleController::class, 'list'])->middleware('permission:sales.view')->name('sales.index');
        Route::get('/sales/{sale}/receipt', [SaleController::class, 'receiptSlip'])->middleware('permission:sales.view,sales.complete')->whereNumber('sale')->name('sales.receipt');
        Route::get('/sales/{sale}/receipt/pdf', [TillController::class, 'receiptPdf'])->middleware('permission:sales.view,sales.complete')->whereNumber('sale')->name('sales.receipt.pdf');
        Route::post('/sales/{sale}/refund', [SaleController::class, 'refundSale'])->middleware('permission:sales.refund')->whereNumber('sale')->name('sales.refund');

        // Invoices
        Route::get('/invoices', [InvoiceController::class, 'list'])->middleware('permission:invoices.view')->name('invoices.index');
        Route::get('/invoices/options', [InvoiceController::class, 'options'])->middleware('permission:invoices.create')->name('invoices.options');
        Route::post('/invoices', [InvoiceController::class, 'add'])->middleware('permission:invoices.create')->name('invoices.store');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'detail'])->middleware('permission:invoices.view')->whereNumber('invoice')->name('invoices.show');
        Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->middleware('permission:invoices.view')->whereNumber('invoice')->name('invoices.pdf');
        Route::post('/invoices/{invoice}/paid', [InvoiceController::class, 'pay'])->middleware('permission:invoices.create')->whereNumber('invoice')->name('invoices.paid');

        // Products and customers
        Route::get('/products', [ProductController::class, 'list'])->middleware('permission:products.view')->name('products.index');
        Route::post('/products', [ProductController::class, 'add'])->middleware('permission:products.create')->name('products.store');
        Route::post('/products/{product}/image', [ProductController::class, 'picture'])->middleware('permission:products.create,products.edit')->whereNumber('product')->name('products.image');
        Route::get('/products/{product}', [ProductController::class, 'detail'])->middleware('permission:products.view')->whereNumber('product')->name('products.show');
        Route::put('/products/{product}', [ProductController::class, 'change'])->middleware('permission:products.edit')->whereNumber('product')->name('products.update');
        Route::get('/purchases/options', [PurchaseController::class, 'options'])->middleware('permission:purchases.create')->name('purchases.options');
        Route::post('/purchases', [PurchaseController::class, 'add'])->middleware('permission:purchases.create')->name('purchases.store');
        Route::post('/purchases/{purchase}/files', [PurchaseController::class, 'file'])->middleware('permission:purchases.create,purchases.edit')->whereNumber('purchase')->name('purchases.files.store');
        Route::post('/purchases/authorization-code', [PurchaseController::class, 'code'])->middleware(['permission:purchases.create', 'throttle:5,1'])->name('purchases.code');
        // Lists from the website menu, read-only
        Route::get('/saved', [ModuleController::class, 'saved'])->middleware('permission:sales.create,sales.complete')->name('modules.saved');
        Route::get('/returns', [ModuleController::class, 'returns'])->middleware('permission:returns.view')->name('modules.returns');
        Route::get('/returns/held', [HeldLoadController::class, 'list'])->middleware('permission:returns.view')->name('held.index');
        Route::post('/returns/held/{heldLoad}', [HeldLoadController::class, 'release'])->middleware('permission:returns.create')->whereNumber('heldLoad')->name('held.release');
        Route::get('/returns/sales', [HeldLoadController::class, 'sales'])->middleware('permission:returns.create')->name('held.sales');
        Route::get('/returns/sales/{sale}', [HeldLoadController::class, 'items'])->middleware('permission:returns.create')->whereNumber('sale')->name('held.items');
        Route::post('/returns/hold', [HeldLoadController::class, 'hold'])->middleware('permission:returns.create')->name('held.hold');
        Route::get('/credits', [ModuleController::class, 'credits'])->middleware('permission:credits.view')->name('modules.credits');
        Route::get('/registers', [ModuleController::class, 'registers'])->middleware('permission:registers.view')->name('modules.registers');
        Route::get('/categories', [ModuleController::class, 'categories'])->middleware('permission:categories.view')->name('modules.categories');
        Route::get('/stock-adjustments', [ModuleController::class, 'adjustments'])->middleware('permission:stock_adjustments.view')->name('modules.adjustments');
        Route::get('/damaged-stock', [ModuleController::class, 'damaged'])->middleware('permission:stock_adjustments.view')->name('modules.damaged');
        Route::get('/batches', [ModuleController::class, 'batches'])->middleware('permission:products.view')->name('modules.batches');
        Route::get('/crates', [ModuleController::class, 'crates'])->middleware('permission:crates.view')->name('modules.crates');
        Route::get('/deliveries', [ModuleController::class, 'deliveries'])->middleware('permission:deliveries.view')->name('modules.deliveries');
        Route::get('/purchases', [ModuleController::class, 'purchases'])->middleware('permission:purchases.view')->name('modules.purchases');
        Route::get('/suppliers', [ModuleController::class, 'suppliers'])->middleware('permission:suppliers.view')->name('modules.suppliers');
        Route::get('/expenses', [ModuleController::class, 'expenses'])->middleware('permission:expenses.view')->name('modules.expenses');
        Route::post('/expenses/{expense}/approve', [ModuleController::class, 'approveExpense'])->middleware('permission:expenses.view')->whereNumber('expense')->name('expenses.approve');
        Route::post('/expenses/{expense}/reject', [ModuleController::class, 'rejectExpense'])->middleware('permission:expenses.view')->whereNumber('expense')->name('expenses.reject');
        // Reports & Escalations
        Route::get('/escalations', [EscalationController::class, 'list'])->middleware('permission:escalations.create')->name('escalations.index');
        Route::get('/escalations/options', [EscalationController::class, 'options'])->middleware('permission:escalations.create')->name('escalations.options');
        Route::post('/escalations', [EscalationController::class, 'add'])->middleware('permission:escalations.create')->name('escalations.store');
        Route::get('/escalations/{escalation}', [EscalationController::class, 'detail'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.show');
        Route::post('/escalations/{escalation}/files', [EscalationController::class, 'files'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.files');
        Route::post('/escalations/{escalation}/comment', [EscalationController::class, 'comment'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.comment');
        Route::post('/escalations/{escalation}/status', [EscalationController::class, 'status'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.status');
        Route::post('/escalations/{escalation}/assign', [EscalationController::class, 'assign'])->middleware('permission:escalations.create')->whereNumber('escalation')->name('escalations.assign');
        Route::get('/reports', [ModuleController::class, 'reports'])->middleware('permission:reports.view')->name('modules.reports');
        Route::get('/reports/{report}', [ModuleController::class, 'report'])->middleware('permission:reports.view')->whereAlpha('report')->name('modules.report');
        Route::get('/customers', [CustomerController::class, 'list'])->middleware('permission:customers.view')->name('customers.index');
        Route::post('/customers', [CustomerController::class, 'add'])->middleware('permission:customers.create')->name('customers.store');
        Route::get('/customers/{customer}', [CustomerController::class, 'detail'])->middleware('permission:customers.view')->whereNumber('customer')->name('customers.show');
    });
});
