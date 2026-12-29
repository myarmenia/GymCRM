import test from 'node:test';
import assert from 'node:assert/strict';
import { changedRolePermissions, copyRolePermissions, displayGymRoles, permissionSelection, withPermissionSelection } from '../../resources/js/utils/gymRoles.js';

test('editing a checkbox never changes the saved baseline or another role', () => {
    const roles = [{ key: 'admin', permissions: ['staff.view'] }, { key: 'trainer', permissions: [] }];
    const original = copyRolePermissions(roles);
    const form = copyRolePermissions(roles);
    form.trainer.push('staff.profile.view');
    assert.deepEqual(changedRolePermissions(form, original), { trainer: ['staff.profile.view'] });
    assert.deepEqual(roles[1].permissions, []);
    assert.deepEqual(original.trainer, []);
});

test('clearing every permission is sent explicitly while omitted roles are preserved', () => {
    assert.deepEqual(changedRolePermissions({ admin: [], trainer: [] }, { admin: ['staff.view'], trainer: [] }), { admin: [] });
});

test('permission order alone does not create a save', () => {
    assert.deepEqual(changedRolePermissions({ admin: ['staff.view', 'staff.update'] }, { admin: ['staff.update', 'staff.view'] }), {});
});

test('displaying sorted roles hides cleaner without dropping its saved permissions', () => {
    const roles = ['cleaner', 'trainer', 'manager', 'admin', 'accountant', 'founder', 'sales_manager', 'super_admin']
        .map(key => ({ key, permissions: key === 'cleaner' ? ['staff.profile.view'] : [] }));
    const original = copyRolePermissions(roles);
    const form = copyRolePermissions(roles);
    assert.deepEqual(displayGymRoles(roles).map(role => role.key),
        ['super_admin', 'founder', 'admin', 'sales_manager', 'manager', 'accountant', 'trainer']);
    form.admin = withPermissionSelection(form.admin, ['members.view', 'members.create'], true);
    assert.deepEqual(changedRolePermissions(form, original), { admin: ['members.view', 'members.create'] });
    assert.deepEqual(form.cleaner, ['staff.profile.view']);
    assert.equal(roles[0].key, 'cleaner');
});

test('section selection reflects none, some, all and an empty section', () => {
    const permissions = ['members.view', 'members.create'];
    assert.deepEqual(permissionSelection(['staff.view'], permissions), { all: false, partial: false });
    assert.deepEqual(permissionSelection(['members.view'], permissions), { all: false, partial: true });
    assert.deepEqual(permissionSelection(['members.create', 'members.view'], permissions), { all: true, partial: false });
    assert.deepEqual(permissionSelection(['staff.view'], []), { all: false, partial: false });
});

test('bulk changes affect only displayed section keys, retaining hidden and other-section grants', () => {
    const current = ['staff.view', 'trainers.view', 'trainers.access', 'members.view'];
    const visible = ['members.view', 'members.create'];
    const selected = withPermissionSelection(current, visible, true);
    assert.deepEqual(selected, [...current, 'members.create']);
    assert.deepEqual(withPermissionSelection(selected, visible, false), ['staff.view', 'trainers.view', 'trainers.access']);
    assert.deepEqual(current, ['staff.view', 'trainers.view', 'trainers.access', 'members.view']);
    assert.deepEqual(withPermissionSelection(['trainers.view'], ['trainers.access'], true), ['trainers.view', 'trainers.access']);
});
