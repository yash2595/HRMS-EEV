<?php

return [
    'default_tax_rate_percent' => (string) env('PROJECT_FINANCE_TAX_RATE_PERCENT', '18.00'),

    'tax_inclusive' => (bool) env('PROJECT_FINANCE_TAX_INCLUSIVE', false),

    'allow_earned_exceed_contract' => (bool) env('PROJECT_FINANCE_ALLOW_EARNED_EXCEED_CONTRACT', false),

    'allocation_methods' => [
        'direct',
        'equal',
        'by_project_hours',
        'by_headcount',
        'by_revenue_share',
        'manual',
    ],

    'fixed_expense_categories' => [
        ['code' => 'FIXED_OFFICE_RENT', 'name' => 'Office Rent', 'allocation_method' => 'equal'],
        ['code' => 'FIXED_ELECTRICITY', 'name' => 'Electricity', 'allocation_method' => 'equal'],
        ['code' => 'FIXED_INTERNET', 'name' => 'Internet', 'allocation_method' => 'equal'],
        ['code' => 'FIXED_ADMINISTRATION', 'name' => 'Administration', 'allocation_method' => 'by_project_hours'],
        ['code' => 'FIXED_INFRASTRUCTURE', 'name' => 'Infrastructure', 'allocation_method' => 'by_project_hours'],
        ['code' => 'FIXED_MGMT_OVERHEAD', 'name' => 'Management Overheads', 'allocation_method' => 'by_revenue_share'],
    ],
];
