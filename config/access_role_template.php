<?php

// An explicit, reviewed starting point. Never merge it into saved gym settings.
// Only staff is complete so far; other modules retain their current authorization.
return [
    'key' => 'gym_staff',
    'version' => 1,
    'guard_name' => 'web',
    'modules' => ['staff'],
    'permission_scope' => [
        'staff.view', 'staff.profile.view', 'staff.create', 'staff.update',
        'staff.delete', 'staff.status.update', 'staff.roles.assign', 'staff.attendance.record',
    ],
    'roles' => [
        'super_admin' => ['g_name' => 'owner', 'permissions' => [
            'staff.view', 'staff.profile.view', 'staff.create', 'staff.update',
            'staff.delete', 'staff.status.update', 'staff.roles.assign', 'staff.attendance.record',
        ]],
        'admin' => ['g_name' => 'super_admin', 'permissions' => [
            'staff.view', 'staff.profile.view', 'staff.create', 'staff.update',
            'staff.delete', 'staff.status.update', 'staff.roles.assign', 'staff.attendance.record',
        ]],
        'sales_manager' => ['g_name' => 'super_admin', 'permissions' => [
            'staff.profile.view', 'staff.create', 'staff.update', 'staff.delete',
            'staff.status.update', 'staff.roles.assign', 'staff.attendance.record',
        ]],
        'manager' => ['g_name' => 'super_admin', 'permissions' => ['staff.profile.view', 'staff.attendance.record']],
        'founder' => ['g_name' => 'super_admin', 'permissions' => ['staff.profile.view', 'staff.attendance.record']],
        'accountant' => ['g_name' => 'super_admin', 'permissions' => []],
        'trainer' => ['g_name' => 'super_admin', 'permissions' => []],
        'cleaner' => ['g_name' => 'super_admin', 'permissions' => []],
    ],
];
