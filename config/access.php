<?php

// Definitions for the future access system. These do not enable modules,
// create Spatie permissions, assign roles, or change current authorization.
return [
    'modules' => [
        'staff' => [
            'label' => 'Staff',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['staff.view', 'staff.profile.view', 'staff.create', 'staff.update', 'staff.delete', 'staff.status.update', 'staff.roles.assign', 'staff.attendance.record'],
        ],
        'members' => [
            'label' => 'Members',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['members.view', 'members.profile.view', 'members.create', 'members.update', 'members.delete', 'members.block', 'members.visits.record', 'members.notes.create'],
        ],
        'memberships' => [
            'label' => 'Memberships',
            'assignment_scope' => 'gym',
            'requires' => ['members'],
            'permissions' => ['memberships.view', 'memberships.profile.view', 'memberships.sell', 'memberships.payments.create', 'memberships.update', 'memberships.delete', 'memberships.freeze', 'memberships.cancel', 'memberships.refund', 'membership_plans.manage', 'membership_categories.manage', 'discounts.apply'],
        ],
        'visitor_services' => [
            'label' => 'Visitor services',
            'assignment_scope' => 'gym',
            'requires' => ['members'],
            'permissions' => ['visitor_services.view', 'visitor_services.manage', 'visitor_services.sell', 'visitor_services.cancel'],
        ],
        'trainers' => [
            'label' => 'Trainers',
            'assignment_scope' => 'gym',
            'requires' => ['staff'],
            'permissions' => ['trainers.view', 'trainers.schedules.update', 'trainers.freeze', 'trainers.freezes.cancel', 'trainers.portal.view', 'trainers.access'],
            'editor_permissions' => ['trainers.access'],
        ],
        'schedules' => [
            'label' => 'Schedules',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['schedules.view', 'schedules.create', 'schedules.update', 'schedules.delete', 'schedules.access'],
            'editor_permissions' => ['schedules.access'],
        ],
        'entry_control' => [
            'label' => 'Entry control',
            'assignment_scope' => 'gym',
            'requires' => ['members'],
            'permissions' => ['entry.view', 'entry.codes.manage',
                'entry.codes.view', 'entry.codes.create', 'entry.codes.update', 'entry.codes.delete', 'entry.scan.manual'],
            'editor_permissions' => ['entry.codes.view', 'entry.codes.create', 'entry.codes.update', 'entry.codes.delete', 'entry.scan.manual'],
        ],
        'inventory' => [
            'label' => 'Inventory',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['products.view', 'products.create', 'products.update', 'products.delete', 'warehouses.manage', 'inventory_categories.manage', 'products.access', 'stock.view', 'stock.adjust', 'products.sales.view', 'products.sell', 'products.refund'],
            'editor_permissions' => ['warehouses.manage', 'inventory_categories.manage', 'products.access', 'stock.adjust', 'products.sales.view', 'products.sell', 'products.refund'],
        ],
        'partners' => [
            'label' => 'Partners',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['partners.view', 'partners.create', 'partners.update', 'partners.delete'],
        ],
        'finance' => [
            'label' => 'Finance',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['finance.view', 'finance.export', 'finance.transactions.create', 'finance.transactions.reverse', 'finance.categories.manage', 'finance.cashbox.view_own'],
            'editor_permissions' => ['finance.view', 'finance.transactions.create', 'finance.transactions.reverse', 'finance.categories.manage', 'finance.cashbox.view_own'],
        ],
        'salaries' => [
            'label' => 'Salaries',
            'assignment_scope' => 'gym',
            'requires' => ['staff'],
            'permissions' => ['salaries.view', 'salaries.view_own', 'salaries.pay', 'salaries.refund', 'salaries.void', 'salaries.transfer'],
        ],
        'sales_reports' => [
            'label' => 'Membership sales reports',
            'assignment_scope' => 'gym',
            'requires' => ['memberships'],
            'permissions' => ['reports.sales.view', 'reports.sales.export'],
            'editor_permissions' => ['reports.sales.view'],
        ],
        'entry_reports' => [
            'label' => 'Entry reports',
            'assignment_scope' => 'gym',
            'requires' => ['entry_control'],
            'permissions' => ['reports.entry.view', 'reports.entry.export', 'reports.entry.access'],
            'editor_permissions' => ['reports.entry.access'],
        ],
        'salary_reports' => [
            'label' => 'Salary and commission reports',
            'assignment_scope' => 'gym',
            'requires' => ['salaries'],
            'permissions' => ['reports.salaries.view', 'reports.salaries.export'],
            'editor_permissions' => ['reports.salaries.view'],
        ],
        'partner_reports' => [
            'label' => 'Partner reports',
            'assignment_scope' => 'gym',
            'requires' => ['partners', 'memberships'],
            'permissions' => ['reports.partners.view', 'reports.partners.settings.update'],
        ],
        'audit' => [
            'label' => 'Activity logs',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['audit.view'],
        ],
        'synchronization' => [
            'label' => 'Synchronization',
            'assignment_scope' => 'gym',
            'requires' => [],
            'permissions' => ['sync.view', 'sync.reconcile'],
            'editor_permissions' => ['sync.reconcile'],
        ],
        'contact_notes' => [
            'label' => 'Contact notes', 'assignment_scope' => 'gym', 'requires' => [],
            'permissions' => ['contact_notes.access'],
        ],
        'trainer_occupancy' => [
            'label' => 'Trainer occupancy', 'assignment_scope' => 'gym', 'requires' => ['trainers'],
            'permissions' => ['trainer_occupancy.access'],
        ],
        'discounts' => [
            'label' => 'Discount catalog', 'assignment_scope' => 'gym', 'requires' => ['memberships'],
            'permissions' => ['discounts.manage'],
        ],
        'platform' => [
            'label' => 'Platform administration',
            'assignment_scope' => 'platform',
            'requires' => [],
            'permissions' => ['platform.gyms.manage', 'platform.subscriptions.manage', 'platform.imports.manage', 'platform.access.manage'],
        ],
    ],
];
