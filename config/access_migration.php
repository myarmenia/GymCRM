<?php

// Read-only transition evidence. These are NOT active grants or permission seeds.
return [
    'roles' => ['owner', 'super_admin', 'admin', 'sales_manager', 'manager', 'founder', 'accountant', 'trainer', 'cleaner'],
    'groups' => [
        'staff_list_read' => [
            'permissions' => ['staff.view'],
            'roles' => ['owner', 'super_admin', 'admin'],
            'evidence' => [
                ['class' => App\Services\Users\StaffAccessService::class, 'method' => 'authorizeList'],
                ['class' => App\Services\Users\StaffAccessService::class, 'method' => 'canViewList'],
                ['class' => App\Http\Controllers\Users\UserController::class, 'method' => 'list'],
            ],
            'constraints' => ['assigned_gym_for_non_owner', 'owner_can_list_across_gyms', 'list_does_not_grant_profile_reads_or_mutations'],
        ],
        'staff_profile_read' => [
            'permissions' => ['staff.profile.view'],
            'roles' => ['owner', 'super_admin', 'admin', 'sales_manager', 'manager', 'founder'],
            'evidence' => [
                ['class' => App\Http\Controllers\Users\UserController::class, 'method' => 'show'],
                ['class' => App\Http\Controllers\Users\UserController::class, 'method' => 'authorizeStaffAttendance'],
                ['class' => App\Http\Middleware\CheckGymAccess::class, 'method' => 'handle'],
            ],
            'constraints' => ['assigned_gym_for_non_owner', 'target_gym', 'read_does_not_grant_attendance_recording_or_profile_updates'],
        ],
        'staff_management' => [
            'permissions' => ['staff.create', 'staff.update', 'staff.delete', 'staff.status.update', 'staff.roles.assign'],
            'roles' => ['owner', 'super_admin', 'admin', 'sales_manager'],
            'evidence' => [
                ['class' => App\Services\Users\StaffAccessService::class, 'method' => 'authorizeManagement'],
                ['class' => App\Services\Users\StaffAccessService::class, 'method' => 'authorizeRoles'],
                ['class' => App\Services\TableService::class, 'method' => 'ensureCanUseGenericMutation'],
            ],
            'constraints' => ['assigned_gym', 'target_owner_account_protected', 'role_changes_limited_to_available_roles'],
        ],
        'staff_attendance' => [
            'permissions' => ['staff.attendance.record'],
            'roles' => ['owner', 'super_admin', 'admin', 'sales_manager', 'manager', 'founder'],
            'evidence' => [
                ['class' => App\Http\Controllers\Users\UserController::class, 'method' => 'authorizeStaffAttendance'],
                ['class' => App\Services\Users\StaffAttendanceService::class, 'method' => 'store'],
            ],
            'constraints' => ['target_gym', 'manual_datetime_validation', 'attendance_entry_exit_order'],
        ],
        'trainer_freezes' => [
            'permissions' => ['trainers.freeze', 'trainers.freezes.cancel'],
            'roles' => ['owner', 'super_admin', 'admin'],
            'evidence' => [
                ['class' => App\Http\Controllers\Trainer\TrainerController::class, 'method' => 'freeze'],
                ['class' => App\Http\Controllers\Trainer\TrainerController::class, 'method' => 'cancelFreeze'],
            ],
            'constraints' => ['target_gym', 'trainer_classification', 'existing_freeze_validation'],
        ],
        'product_management' => [
            'permissions' => ['products.create', 'products.update', 'products.delete'],
            'roles' => ['owner', 'super_admin', 'admin', 'sales_manager', 'manager'],
            'evidence' => [
                ['class' => App\Http\Controllers\Products\ProductsController::class, 'method' => 'authorizeInventoryManagement'],
                ['class' => App\Services\TableService::class, 'method' => 'ensureCanUseGenericMutation'],
            ],
            'constraints' => ['target_gym', 'existing_product_validation'],
        ],
        'manual_finance' => [
            'permissions' => ['finance.transactions.create', 'finance.transactions.reverse', 'finance.categories.manage'],
            'roles' => ['owner', 'super_admin', 'admin', 'accountant', 'manager'],
            'evidence' => [
                ['class' => App\Services\Finance\FinancialLedgerService::class, 'method' => 'authorizeManager'],
                ['class' => App\Services\Finance\FinancialLedgerService::class, 'method' => 'ensureGymAccess'],
            ],
            'constraints' => ['target_gym', 'existing_manual_ledger_and_category_validation'],
        ],
        'salary_mutations' => [
            'permissions' => ['salaries.pay', 'salaries.refund', 'salaries.void', 'salaries.transfer'],
            'roles' => ['owner', 'super_admin', 'admin', 'accountant'],
            'evidence' => [
                ['class' => App\Services\SalaryPayouts\SalaryPayoutService::class, 'method' => 'authorizeManager'],
                ['class' => App\Services\SalaryPayouts\SalaryPayoutService::class, 'method' => 'ensureGymAccess'],
            ],
            'constraints' => ['target_gym', 'existing_payout_balance_refund_and_transfer_rules'],
        ],
        'audit_read' => [
            'permissions' => ['audit.view'],
            'roles' => ['owner', 'super_admin', 'admin', 'founder'],
            'evidence' => [
                ['class' => App\Http\Controllers\ActivityLogController::class, 'method' => 'authorizedUser'],
                ['class' => App\Http\Controllers\ActivityLogController::class, 'method' => 'visibleLogs'],
            ],
            'constraints' => ['assigned_gym_for_non_owner', 'hide_owner_activity_from_non_owner', 'unassigned_non_owner_gets_empty_logs'],
        ],
        'reconciliation' => [
            'permissions' => ['sync.reconcile'],
            'roles' => ['owner', 'super_admin', 'admin'],
            'evidence' => [
                ['class' => App\Http\Controllers\Sync\SyncReconciliationController::class, 'method' => 'authorizeReconciliation'],
                ['class' => App\Http\Controllers\Sync\SyncReconciliationController::class, 'method' => 'resolveGymUuid'],
            ],
            'constraints' => ['sync_enabled', 'owner_selects_gym_others_use_assigned_gym', 'existing_batch_and_conflict_rules'],
        ],
    ],
    'needs_review' => [
        'trainers.portal.view' => 'Trainer identity and own-data scope are business constraints; owner bypass needs explicit handling.',
        'salaries.view' => 'Payout lists and trainer salary pages do not share one legacy read guard.',
        'finance.view' => 'Legacy ledger reads lack an explicit role allowlist; do not infer grants from the sidebar.',
        'finance.export' => 'Legacy exports need their own reviewed read scope and permission mapping.',
        'reports.entry.view' => 'Entry report and entry/exit report routes have different legacy guards.',
        'reports.entry.export' => 'Review export paths separately from entry report visibility.',
        'entry.scan.manual' => 'Legacy manual scan requires manager identity, including in the service.',
        'partners.view' => 'Legacy partner list has no additional role guard; intended role grants need review.',
        'partners.create' => 'Legacy partner creation has no additional role guard; intended role grants need review.',
        'partners.update' => 'Legacy partner update and generic mutations have different guard coverage.',
    ],
];
