<?php

/*
| Sidebar (spec Section 5). Single source for the sidebar, the command palette
| and the placeholder routes for modules that belong to later phases.
| 'phase' => null means the module is built; otherwise the route
| renders a permission-gated "planned" page until that phase ships.
| Excluded features (spec Section 18) are intentionally absent.
| Brands and Services are left off at the client's request.
*/
return [
    ['section' => null, 'items' => [
        ['label' => 'Dashboard', 'route' => 'dashboard', 'uri' => '/dashboard', 'permission' => 'dashboard.view', 'icon' => '▦', 'phase' => null],
    ]],
    ['section' => 'SALES', 'items' => [
        ['label' => 'New Sale', 'route' => 'sales.create', 'uri' => '/sales/create', 'permission' => 'sales.create', 'icon' => '＋', 'phase' => null],
        ['label' => 'Saved Sales', 'route' => 'sales.waiting', 'uri' => '/sales/saved', 'permission' => 'sales.complete', 'icon' => '⏸', 'phase' => null],
        ['label' => 'Sales History', 'route' => 'sales.index', 'uri' => '/sales', 'permission' => 'sales.view', 'icon' => '≡', 'phase' => null],
        ['label' => 'Returns & Cancellations', 'route' => 'sales.returns', 'uri' => '/sales/returns', 'permission' => 'returns.view', 'icon' => '↩', 'phase' => null],
        ['label' => 'Credit Sales & Debts', 'route' => 'credits.index', 'uri' => '/credits', 'permission' => 'credits.view', 'icon' => '₦', 'phase' => null],
        ['label' => 'Invoices', 'route' => 'invoices.index', 'uri' => '/invoices', 'permission' => 'invoices.view', 'icon' => '▤', 'phase' => null],
        ['label' => 'Cash Register', 'route' => 'registers.index', 'uri' => '/registers', 'permission' => 'registers.view', 'icon' => '▣', 'phase' => null],
    ]],
    ['section' => 'INVENTORY', 'items' => [
        ['label' => 'Products', 'route' => 'products.index', 'uri' => '/products', 'permission' => 'products.view', 'icon' => '▥', 'phase' => null],
        ['label' => 'Categories', 'route' => 'categories.manage', 'uri' => '/categories/manage', 'permission' => 'categories.view', 'icon' => '◫', 'phase' => null],
        ['label' => 'Stock Count', 'route' => 'stock.reconcile', 'uri' => '/stock-reconciliation/create', 'permission' => 'stock_adjustments.create', 'icon' => '✓', 'phase' => null],
        ['label' => 'Stock Adjustments', 'route' => 'stock.adjustments', 'uri' => '/stock-adjustments', 'permission' => 'stock_adjustments.view', 'icon' => '⇄', 'phase' => null],
        ['label' => 'Damaged Stock', 'route' => 'damaged.index', 'uri' => '/damaged-stock', 'permission' => 'stock_adjustments.view', 'icon' => '✕', 'phase' => null],
        ['label' => 'Batches & Expiry', 'route' => 'batches.index', 'uri' => '/batches', 'permission' => 'products.view', 'icon' => '◷', 'phase' => null],
        ['label' => 'Empty Crates', 'route' => 'crates.index', 'uri' => '/crates', 'permission' => 'crates.view', 'icon' => '▦', 'phase' => null],
        ['label' => 'Deliveries', 'route' => 'deliveries.index', 'uri' => '/deliveries', 'permission' => 'deliveries.view', 'icon' => '⛟', 'phase' => null],
    ]],
    ['section' => 'PURCHASES', 'items' => [
        ['label' => 'Purchases', 'route' => 'purchases.index', 'uri' => '/purchases', 'permission' => 'purchases.view', 'icon' => '⬇', 'phase' => null],
        ['label' => 'Purchase Orders', 'route' => 'purchase-orders.index', 'uri' => '/purchase-orders', 'permission' => 'purchase_orders.view', 'icon' => '☰', 'phase' => null],
        ['label' => 'Price Overview', 'route' => 'prices.index', 'uri' => '/price-overview', 'permission' => 'purchases.view', 'icon' => '⇵', 'phase' => null],
        ['label' => 'Suppliers', 'route' => 'suppliers.index', 'uri' => '/suppliers', 'permission' => 'suppliers.view', 'icon' => '☺', 'phase' => null],
    ]],
    ['section' => 'MANAGEMENT / REPORTS', 'items' => [
        ['label' => 'Salesmen', 'route' => 'customers.index', 'uri' => '/customers', 'permission' => 'customers.view', 'icon' => '☻', 'phase' => null],
        ['label' => 'Expenses', 'route' => 'expenses.index', 'uri' => '/expenses', 'permission' => 'expenses.view', 'icon' => '⎘', 'phase' => null],
        ['label' => 'Reports', 'route' => 'reports.index', 'uri' => '/reports', 'permission' => 'reports.view', 'icon' => '▨', 'phase' => null],
    ]],
    ['section' => 'ADMINISTRATION', 'items' => [
        ['label' => 'Reports & Escalations', 'route' => 'escalations.index', 'uri' => '/escalations', 'permission' => 'escalations.create', 'icon' => '⚑', 'phase' => null],
        ['label' => 'Team', 'route' => 'users.index', 'uri' => '/users', 'permission' => 'team.view', 'icon' => '☺', 'phase' => null],
        ['label' => 'Roles', 'route' => 'roles.index', 'uri' => '/roles', 'permission' => 'roles.view', 'icon' => '⚿', 'phase' => null],
        ['label' => 'Activity Logs', 'route' => 'logs.index', 'uri' => '/logs', 'permission' => 'logs.view', 'icon' => '☷', 'phase' => null],
    ]],
    ['section' => 'ACCOUNT', 'items' => [
        ['label' => 'My Account', 'route' => 'account.edit', 'uri' => '/my-account', 'permission' => null, 'icon' => '☺', 'phase' => null],
        ['label' => 'Settings', 'route' => 'settings.index', 'uri' => '/settings', 'permission' => 'settings.view', 'icon' => '⚙', 'phase' => null],
    ]],
];
