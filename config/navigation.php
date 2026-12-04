<?php

/*
| Sidebar (spec Section 5). Single source for the sidebar, the command palette
| and the placeholder routes for modules that belong to later phases.
| 'phase' => null means the module is built; otherwise the route
| renders a permission-gated "planned" page until that phase ships.
| Excluded features (spec Section 18) are intentionally absent.
*/
return [
    ['section' => null, 'items' => [
        ['label' => 'Dashboard', 'route' => 'dashboard', 'uri' => '/dashboard', 'permission' => 'dashboard.view', 'icon' => '▦', 'phase' => null],
    ]],
    ['section' => 'SALES', 'items' => [
        ['label' => 'New Sale (POS)', 'route' => 'sales.create', 'uri' => '/sales/create', 'permission' => 'sales.create', 'icon' => '＋', 'phase' => null],
        ['label' => 'Sales History', 'route' => 'sales.index', 'uri' => '/sales', 'permission' => 'sales.view', 'icon' => '≡', 'phase' => null],
        ['label' => 'Returns & Cancellations', 'route' => 'sales.returns', 'uri' => '/sales/returns', 'permission' => 'returns.view', 'icon' => '↩', 'phase' => null],
        ['label' => 'Credit Sales & Debts', 'route' => 'credits.index', 'uri' => '/credits', 'permission' => 'credits.view', 'icon' => '₦', 'phase' => 2],
        ['label' => 'Invoices', 'route' => 'invoices.index', 'uri' => '/invoices', 'permission' => 'invoices.view', 'icon' => '▤', 'phase' => 2],
        ['label' => 'Cash Register', 'route' => 'registers.index', 'uri' => '/registers', 'permission' => 'registers.view', 'icon' => '▣', 'phase' => 1],
    ]],
    ['section' => 'INVENTORY', 'items' => [
        ['label' => 'Products', 'route' => 'products.index', 'uri' => '/products', 'permission' => 'products.view', 'icon' => '▥', 'phase' => null],
        ['label' => 'Categories', 'route' => 'categories.manage', 'uri' => '/categories/manage', 'permission' => 'categories.view', 'icon' => '◫', 'phase' => null],
        ['label' => 'Brands', 'route' => 'brands.manage', 'uri' => '/brands/manage', 'permission' => 'brands.view', 'icon' => '◪', 'phase' => null],
        ['label' => 'Services', 'route' => 'services.index', 'uri' => '/services', 'permission' => 'services.view', 'icon' => '✦', 'phase' => null],
        ['label' => 'Stock Count', 'route' => 'stock.reconcile', 'uri' => '/stock-reconciliation/create', 'permission' => 'stock_adjustments.create', 'icon' => '✓', 'phase' => 3],
        ['label' => 'Stock Adjustments', 'route' => 'stock.adjustments', 'uri' => '/stock-adjustments', 'permission' => 'stock_adjustments.view', 'icon' => '⇄', 'phase' => 3],
        ['label' => 'Empty Crates', 'route' => 'crates.index', 'uri' => '/crates', 'permission' => 'crates.view', 'icon' => '▦', 'phase' => 3],
        ['label' => 'Deliveries', 'route' => 'deliveries.index', 'uri' => '/deliveries', 'permission' => 'deliveries.view', 'icon' => '⛟', 'phase' => 2],
    ]],
    ['section' => 'PURCHASES', 'items' => [
        ['label' => 'Purchases', 'route' => 'purchases.index', 'uri' => '/purchases', 'permission' => 'purchases.view', 'icon' => '⬇', 'phase' => 3],
        ['label' => 'Purchase Orders', 'route' => 'purchase-orders.index', 'uri' => '/purchase-orders', 'permission' => 'purchase_orders.view', 'icon' => '☰', 'phase' => 3],
        ['label' => 'Suppliers', 'route' => 'suppliers.index', 'uri' => '/suppliers', 'permission' => 'suppliers.view', 'icon' => '☺', 'phase' => 3],
        ['label' => 'Incoming Supply', 'route' => 'supplies.incoming', 'uri' => '/supplies/incoming', 'permission' => 'purchase_orders.view', 'icon' => '⇢', 'phase' => 3],
    ]],
    ['section' => 'MANAGEMENT / REPORTS', 'items' => [
        ['label' => 'Customers', 'route' => 'customers.index', 'uri' => '/customers', 'permission' => 'customers.view', 'icon' => '☻', 'phase' => 2],
        ['label' => 'Expenses', 'route' => 'expenses.index', 'uri' => '/expenses', 'permission' => 'expenses.view', 'icon' => '⎘', 'phase' => 3],
        ['label' => 'Reports', 'route' => 'reports.index', 'uri' => '/reports', 'permission' => 'reports.view', 'icon' => '▨', 'phase' => 4],
    ]],
    ['section' => 'ADMINISTRATION', 'items' => [
        ['label' => 'Team', 'route' => 'users.index', 'uri' => '/users', 'permission' => 'team.view', 'icon' => '☺', 'phase' => null],
        ['label' => 'Roles', 'route' => 'roles.index', 'uri' => '/roles', 'permission' => 'roles.view', 'icon' => '⚿', 'phase' => null],
        ['label' => 'Activity Logs', 'route' => 'logs.index', 'uri' => '/logs', 'permission' => 'logs.view', 'icon' => '☷', 'phase' => 4],
    ]],
    ['section' => 'ACCOUNT', 'items' => [
        ['label' => 'My Account', 'route' => 'account.edit', 'uri' => '/my-account', 'permission' => null, 'icon' => '☺', 'phase' => null],
        ['label' => 'Settings', 'route' => 'settings.index', 'uri' => '/settings', 'permission' => 'settings.view', 'icon' => '⚙', 'phase' => null],
    ]],
];
