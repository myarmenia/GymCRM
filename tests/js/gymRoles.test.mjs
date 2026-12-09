import test from 'node:test';
import assert from 'node:assert/strict';
import { changedRolePermissions, copyRolePermissions } from '../../resources/js/utils/gymRoles.js';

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
