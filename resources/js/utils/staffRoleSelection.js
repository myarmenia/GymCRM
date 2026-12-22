// Each gym selection invalidates the previous request and its selected roles immediately.
export function createGymRoleLoader(fetchOptions, { reset, loaded, failed, loading }) {
    let sequence = 0;
    return {
        cancel() { sequence++; },
        async load(gymId) {
            const request = ++sequence;
            reset();
            loading(Boolean(gymId));
            if (!gymId) return;
            try {
                const options = await fetchOptions(gymId);
                if (request !== sequence) return;
                if (!Array.isArray(options.roles) || !/^[a-f0-9]{64}$/.test(options.rolePublication ?? '')) {
                    throw new Error('Incomplete role options');
                }
                loaded(options);
            } catch {
                if (request === sequence) failed();
            } finally {
                if (request === sequence) loading(false);
            }
        },
    };
}
