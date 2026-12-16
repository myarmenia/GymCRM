export function copyRolePermissions(roles) {
    return Object.fromEntries(roles.map(role => [role.key, [...role.permissions]]));
}

export function changedRolePermissions(current, original) {
    const normalized = values => [...values].sort();
    return Object.fromEntries(Object.entries(original)
        .filter(([role, permissions]) => JSON.stringify(normalized(current[role] ?? [])) !== JSON.stringify(normalized(permissions)))
        .map(([role]) => [role, [...(current[role] ?? [])]]));
}

// Display order only; role assignments and permission inheritance do not change.
export function displayGymRoles(roles) {
    const order = ['super_admin', 'founder', 'admin', 'sales_manager', 'manager', 'accountant', 'trainer'];
    const rank = key => order.includes(key) ? order.indexOf(key) : order.length;
    return roles.filter(role => role.key !== 'cleaner')
        .sort((left, right) => rank(left.key) - rank(right.key));
}

export function permissionSelection(current, permissions) {
    const selected = new Set(current);
    const count = permissions.filter(permission => selected.has(permission)).length;
    return { all: permissions.length > 0 && count === permissions.length, partial: count > 0 && count < permissions.length };
}

export function withPermissionSelection(current, permissions, checked) {
    if (checked) return [...new Set([...current, ...permissions])];
    const removed = new Set(permissions);
    return current.filter(permission => !removed.has(permission));
}
