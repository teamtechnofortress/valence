<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PlaceholderController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SettingsController;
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
        Route::post('/sales', [PosController::class, 'store'])->middleware('permission:sales.complete')->name('sales.store');
        Route::post('/pos/customers', [PosController::class, 'storeCustomer'])->middleware('permission:customers.create')->name('sales.customer');
        Route::post('/pos/authorization-code', [PosController::class, 'sendCode'])->middleware(['permission:sales.complete', 'throttle:5,1'])->name('sales.code');
        Route::get('/sales/{sale}/receipt', [PosController::class, 'receipt'])->middleware('permission:sales.view,sales.complete')->whereNumber('sale')->name('sales.receipt');

        // Sales History (Section 8)
        Route::get('/sales', [SalesController::class, 'index'])->middleware('permission:sales.view')->name('sales.index');
        Route::get('/sales/export', [SalesController::class, 'export'])->middleware('permission:sales.view')->name('sales.export');
        Route::get('/sales/import/template', [SalesController::class, 'template'])->middleware('permission:sales.edit')->name('sales.import.template');
        Route::post('/sales/import', [SalesController::class, 'import'])->middleware('permission:sales.edit')->name('sales.import');
        Route::get('/sales/{sale}', [SalesController::class, 'show'])->middleware('permission:sales.view')->whereNumber('sale')->name('sales.show');
        Route::post('/sales/{sale}/refund', [SalesController::class, 'refund'])->middleware('permission:sales.refund')->whereNumber('sale')->name('sales.refund');

        // Returns & Cancellations (Section 8)
        Route::get('/sales/returns', [ReturnController::class, 'index'])->middleware('permission:returns.view')->name('sales.returns');
        Route::get('/sales/returns/create', [ReturnController::class, 'create'])->middleware('permission:returns.create')->name('sales.returns.create');
        Route::post('/sales/returns', [ReturnController::class, 'store'])->middleware('permission:returns.create')->name('sales.returns.store');
        Route::get('/sales/returns/{saleReturn}', [ReturnController::class, 'show'])->middleware('permission:returns.view')->whereNumber('saleReturn')->name('sales.returns.show');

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
