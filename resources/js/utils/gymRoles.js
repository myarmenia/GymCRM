export function copyRolePermissions(roles) {
    return Object.fromEntries(roles.map(role => [role.key, [...role.permissions]]));
}

export function changedRolePermissions(current, original) {
    const normalized = values => [...values].sort();
    return Object.fromEntries(Object.entries(original)
        .filter(([role, permissions]) => JSON.stringify(normalized(current[role] ?? [])) !== JSON.stringify(normalized(permissions)))
        .map(([role]) => [role, [...(current[role] ?? [])]]));
}
