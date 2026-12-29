import { router } from '@inertiajs/vue3';

export function listSizes(search = window.location.search) {
    const params = new URLSearchParams(search);
    return Object.fromEntries(
        [...params].filter(([key]) => key === 'per_page' || key.endsWith('_per_page')),
    );
}

export function visitList(url, filters, options) {
    router.get(url, { ...listSizes(), ...filters }, options);
}
