import { usePage } from '@inertiajs/vue3'

export function useMembershipAccess() {
    const page = usePage()
    return (action, legacy = true) => page.props.membershipCapabilities?.[action] ?? legacy
}
