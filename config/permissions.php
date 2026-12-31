<?php

/*
| Permission matrix (spec Section 4) — module × action, grouped exactly as the
| Create Role screen shows them. Keys are "<group>.<action>".
| Enforcement happens on the server (middleware + Gate); hiding menus is only cosmetic.
|
| NOTE: no AI Assistant / Online Store / Restaurant / Hotel / Pharmacy group exists
| in this build (Section 18).
*/
return [
    'groups' => [
        'dashboard' => ['label' => 'Dashboard', 'permissions' => [
            'view' => 'View Dashboard',
            'view_all_team' => 'View All Team Transactions',
        ]],
        'sales' => ['label' => 'Sales', 'permissions' => [
            'create' => 'Create Sale',
            'complete' => 'Complete Sale',
            'view' => 'View Sales',
            'view_overview' => 'View Sales Overview',
            'edit' => 'Edit Sales',
            'delete' => 'Delete Sales',
            'refund' => 'Process Refunds',
            'alter_price' => 'Alter Selling Price',
            'backdate' => 'Back-date Sales',
        ]],
        'returns' => ['label' => 'Returns', 'permissions' => [
            'view' => 'View Returns',
            'create' => 'Create Return / Cancellation',
        ]],
        'credits' => ['label' => 'Credit Sales', 'permissions' => [
            'view' => 'View Credit Sales',
            'manage_payments' => 'Manage Credit Payments',
            'edit_payments' => 'Edit / Void Payments',
        ]],
        'invoices' => ['label' => 'Invoices', 'permissions' => [
            'view' => 'View Invoices', 'create' => 'Create Invoices',
            'edit' => 'Edit Invoices', 'delete' => 'Delete Invoices',
        ]],
        'registers' => ['label' => 'Registers', 'permissions' => [
            'view' => 'View Registers',
            'manage' => 'Open / Close Register',
        ]],
        'products' => ['label' => 'Products', 'permissions' => [
            'view' => 'View Products', 'create' => 'Create Products',
            'edit' => 'Edit Products', 'delete' => 'Delete Products',
        ]],
        'categories' => ['label' => 'Categories', 'permissions' => [
            'view' => 'View Categories', 'create' => 'Create Categories',
            'edit' => 'Edit Categories', 'delete' => 'Delete Categories',
        ]],
        'brands' => ['label' => 'Brands', 'permissions' => [
            'view' => 'View Brands', 'create' => 'Create Brands',
            'edit' => 'Edit Brands', 'delete' => 'Delete Brands',
        ]],
        'services' => ['label' => 'Services', 'permissions' => [
            'view' => 'View Services', 'create' => 'Create Services',
            'edit' => 'Edit Services', 'delete' => 'Delete Services',
        ]],
        'stock_adjustments' => ['label' => 'Stock Adjustments', 'permissions' => [
            'view' => 'View Stock Adjustments',
            'create' => 'Create Stock Count / Adjustment',
            'approve' => 'Approve Stock Adjustment',
        ]],
        'customers' => ['label' => 'Customers', 'permissions' => [
            'view' => 'View Customers', 'create' => 'Create Customers',
            'edit' => 'Edit Customers', 'delete' => 'Delete Customers',
            'pay_credit' => 'Pay Customer Credit',
        ]],
        'suppliers' => ['label' => 'Suppliers', 'permissions' => [
            'view' => 'View Suppliers', 'create' => 'Create Suppliers',
            'edit' => 'Edit Suppliers', 'delete' => 'Delete Suppliers',
        ]],
        'purchases' => ['label' => 'Purchases', 'permissions' => [
            'view' => 'View Purchases', 'create' => 'Create Purchases',
            'edit' => 'Edit Purchases', 'delete' => 'Delete Purchases',
        ]],
        'purchase_orders' => ['label' => 'Purchase Orders', 'permissions' => [
            'view' => 'View Purchase Orders', 'create' => 'Create Purchase Orders',
            'edit' => 'Edit Purchase Orders', 'delete' => 'Delete Purchase Orders',
            'receive' => 'Receive Purchase Orders',
        ]],
        'expenses' => ['label' => 'Expenses', 'permissions' => [
            'view' => 'View Expenses', 'create' => 'Create Expenses',
            'edit' => 'Edit Expenses', 'delete' => 'Delete Expenses',
        ]],
        'crates' => ['label' => 'Empty Crates', 'permissions' => [
            'view' => 'View Empty Crates',
            'manage' => 'Record Crate Returns',
        ]],
        'deliveries' => ['label' => 'Deliveries / Drivers', 'permissions' => [
            'view' => 'View Deliveries',
            'manage' => 'Assign Drivers / Update Delivery Status',
            'reassign_delivered' => 'Re-assign Delivered Orders',
            'manage_drivers' => 'Manage Drivers List',
        ]],
        'reports' => ['label' => 'Reports', 'permissions' => [
            'view' => 'View Reports',
            'export' => 'Export Reports',
        ]],
        'team' => ['label' => 'Team', 'permissions' => [
            'view' => 'View Team', 'create' => 'Add Team Members',
            'edit' => 'Edit Team Members', 'delete' => 'Delete Team Members',
        ]],
        'roles' => ['label' => 'Roles', 'permissions' => [
            'view' => 'View Roles', 'create' => 'Create Roles',
            'edit' => 'Edit Roles', 'delete' => 'Delete Roles',
        ]],
        'escalations' => ['label' => 'Reports & Escalations', 'permissions' => [
            'create' => 'Send Reports & Escalations',
            'manage' => 'Review, Comment on and Assign Reports',
        ]],
        'logs' => ['label' => 'Activity Logs', 'permissions' => [
            'view' => 'View Activity Logs',
            'export' => 'Export Activity Logs',
        ]],
        'settings' => ['label' => 'Settings', 'permissions' => [
            'view' => 'View Business Settings',
            'edit' => 'Edit Business Settings',
        ]],
    ],

    /*
    | Seeded roles (spec Section 4). Owner is a locked system role: always has
    | every permission, present and future. The others are system roles (cannot
    | be deleted) whose permissions an Owner may edit.
    | Accountant = 11 (the observed 12 without creating sales, client's rule) and Staff = 8, as observed in the
    | live account. Store Keeper = 23: the observed 17 plus saving sales, returns, deliveries and crate returns (client's rules). Manager is "near-full" — everything except the
    | ownership actions listed in `except`.
    */
    'roles' => [
        'Owner' => [
            'description' => 'Full access including settings and roles. Cannot be restricted.',
            'locked' => true,
            'all' => true,
        ],
        'Manager' => [
            'description' => 'Near-full operations. No ownership actions (role and settings edits).',
            'except' => [
                'settings.edit',
                'roles.create', 'roles.edit', 'roles.delete',
                'team.delete',
                'sales.delete',
                'returns.create', // the manager sees returns; the store keeper records them
            ],
        ],
        'Accountant' => [
            'description' => 'Takes payment: completes saved sales, views own sales. Cannot create a new sale.',
            'permissions' => [
                'escalations.create',
                'dashboard.view', 'sales.complete', 'sales.view',
                'products.view', 'categories.view', 'brands.view', 'services.view',
                'customers.view', 'customers.create',
                'registers.view', 'registers.manage',
            ],
        ],
        'Store Keeper' => [
            'description' => 'Products, stock count, returns, purchase-order receiving. Saves sales for the Accountant.',
            'permissions' => [
                'escalations.create',
                'dashboard.view', 'sales.create',
                'products.view', 'products.create', 'products.edit',
                'categories.view', 'categories.create', 'categories.edit',
                'brands.view', 'brands.create', 'brands.edit',
                'suppliers.view', 'purchases.view',
                'purchase_orders.view', 'purchase_orders.receive',
                'stock_adjustments.view', 'stock_adjustments.create',
                'crates.view', 'crates.manage',
                'returns.view', 'returns.create',
                'deliveries.view', 'deliveries.manage',
            ],
        ],
        'Staff' => [
            'description' => 'Minimal, view-oriented access.',
            'permissions' => [
                'escalations.create',
                'dashboard.view', 'products.view', 'categories.view', 'brands.view',
                'services.view', 'customers.view', 'sales.view', 'invoices.view',
            ],
        ],
    ],

    // Default maximum discount % per role (spec Section 7 / 16). Enforced at the till in Phase 1.
    'discount_limit_defaults' => [
        'Owner' => 100,
        'Manager' => 10,
    ],
];
