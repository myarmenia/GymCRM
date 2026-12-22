<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { useAuth } from '@/composables/useAuth'
import { useTrans } from '/resources/js/trans'
import { translate } from '/resources/js/trans'
import LanguageSwitcher from '@/Components/LanguageSwitcher.vue'
import axios from 'axios'

const page = usePage()
const { user, hasAnyRole } = useAuth()

const currentLocale = computed(() => page.props.locale ?? page.props.lang ?? 'hy')
const t = (key, replacements = {}) => translate(page.props.translations, `app.${key}`, replacements)
const unreadCount = ref(Number(page.props.notificationUnreadCount || 0))
const expiredServiceModal = ref(null)
const expiredServiceQueue = ref([])
const acknowledgingExpiredService = ref(false)
let expiredServicePollInterval = null
const canReceiveServiceExpiry = computed(() => page.props.visitorServiceCapabilities?.view ?? hasAnyRole(['manager', 'sales_manager']))

watch(
    () => page.props.notificationUnreadCount,
    value => {
        unreadCount.value = Number(value || 0)
    },
)

const userInitials = computed(() => {
    if (!user.value) {
        return 'U'
    }

    const firstInitial = (user.value.name || '').charAt(0).toUpperCase()
    const lastInitial = (user.value.surname || '').charAt(0).toUpperCase()

    return `${firstInitial}${lastInitial}` || firstInitial || 'U'
})

const handleNotification = event => {
    unreadCount.value = Number(event?.unread_count ?? unreadCount.value + 1)
}

const handleExpiredService = event => {
    if (!canReceiveServiceExpiry.value) return
    if (Number(event?.seller_id) !== Number(user.value?.id) || !event?.service_use_id) {
        return
    }
    if (expiredServiceModal.value?.service_use_id === event.service_use_id
        || expiredServiceQueue.value.some(item => item.service_use_id === event.service_use_id)) {
        return
    }
    if (expiredServiceModal.value) {
        expiredServiceQueue.value.push(event)
    } else {
        expiredServiceModal.value = event
    }
}

const pollExpiredServices = async () => {
    if (!canReceiveServiceExpiry.value) return
    try {
        const { data } = await axios.get(route('visitor-services.expired-sessions.pending', {
            locale: currentLocale.value,
        }))
        unreadCount.value = Number(data.unread_count ?? unreadCount.value)
        data.sessions?.forEach(handleExpiredService)
    } catch (error) {
        console.warn('Could not load expired service sessions', error)
    }
}

const closeExpiredServiceModal = async () => {
    if (!expiredServiceModal.value || acknowledgingExpiredService.value) return
    acknowledgingExpiredService.value = true
    try {
        await axios.post(route('visitor-services.expired-sessions.acknowledge', {
            locale: currentLocale.value,
            use: expiredServiceModal.value.service_use_id,
        }))
        expiredServiceModal.value = expiredServiceQueue.value.shift() ?? null
        void pollExpiredServices()
    } catch (error) {
        console.warn('Could not acknowledge expired service session', error)
    } finally {
        acknowledgingExpiredService.value = false
    }
}

onMounted(() => {
    const userId = user.value?.id

    if (canReceiveServiceExpiry.value) {
        void pollExpiredServices()
        expiredServicePollInterval = window.setInterval(pollExpiredServices, 30000)
    }

    if (userId && window.Echo) {
        window.Echo.private(`App.Models.User.${userId}`)
            .listen('.user.notification.created', handleNotification)
            .listen('.visitor.service.session.expired', handleExpiredService)
    }
})

onBeforeUnmount(() => {
    if (expiredServicePollInterval) window.clearInterval(expiredServicePollInterval)
    const userId = user.value?.id

    if (userId && window.Echo) {
        window.Echo.leave(`App.Models.User.${userId}`)
    }
})
</script>

<template>
    <nav
        id="layout-navbar"
        class="layout-navbar container-xxl navbar-detached navbar navbar-expand-xl align-items-center bg-navbar-theme"
    >
        <div class="layout-menu-toggle navbar-nav align-items-xl-center me-3 me-xl-0 d-xl-none">
            <a
                class="nav-item nav-link px-0 me-xl-6"
                href="javascript:void(0)"
            >
                <i class="icon-base ti tabler-menu-2 icon-md"></i>
            </a>
        </div>

        <div
            id="navbar-collapse"
            class="navbar-nav-right d-flex align-items-center justify-content-end"
        >
            <div class="navbar-nav align-items-center">
                <div class="nav-item navbar-search-wrapper px-md-0 px-2 mb-0">
                    <a
                        class="nav-item nav-link search-toggler d-flex align-items-center px-0"
                        href="javascript:void(0);"
                    >
                        <span
                            id="autocomplete"
                            class="d-inline-block text-body-secondary fw-normal"
                        ></span>
                    </a>
                </div>
            </div>

            <ul class="navbar-nav flex-row align-items-center ms-md-auto">
                <li class="nav-item me-3">
                    <LanguageSwitcher />
                </li>

                <li class="nav-item me-2 me-xl-0">
                    <Link
                        class="nav-link hide-arrow notification-link"
                        :href="route('notifications.index', { locale: currentLocale })"
                    >
                        <i class="icon-base ti tabler-bell icon-22px text-heading"></i>
                        <span
                            v-if="unreadCount > 0"
                            class="badge rounded-pill bg-danger badge-notifications"
                        >
                            {{ unreadCount > 99 ? '99+' : unreadCount }}
                        </span>
                    </Link>
                </li>

                <li class="nav-item navbar-dropdown dropdown-user dropdown">
                    <a
                        class="nav-link dropdown-toggle hide-arrow p-0"
                        href="javascript:void(0);"
                        data-bs-toggle="dropdown"
                    >
                        <div class="avatar avatar-online">
                            <span class="avatar-initial rounded-circle bg-label-dark">{{ userInitials }}</span>
                        </div>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li>
                            <Link
                                class="dropdown-item mt-0"
                                :href="route('profile.edit', { locale: currentLocale })"
                            >
                                <div class="d-flex align-items-center">
                                    <div class="flex-shrink-0 me-2">
                                        <div class="avatar avatar-online">
                                            <span class="avatar-initial rounded-circle bg-label-dark">{{ userInitials }}</span>
                                        </div>
                                    </div>
                                    <div class="flex-grow-1">
                                        <h6 class="mb-0">{{ user.name }} {{ user.surname ?? '' }}</h6>
                                        <div class="d-flex gap-1 flex-wrap">
                                            <span
                                                v-for="role in user.roles"
                                                :key="role.id"
                                                class="badge bg-label-primary"
                                            >
                                                {{ useTrans(`app.roles.${role.name}`) }}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </Link>
                        </li>
                        <li>
                            <div class="dropdown-divider my-1 mx-n2"></div>
                        </li>
                        <li>
                            <div class="d-grid px-2 pt-2 pb-1">
                                <Link
                                    :href="route('logout', { locale: currentLocale })"
                                    method="post"
                                    class="btn btn-sm btn-danger d-flex"
                                >
                                    <small class="align-middle">{{ useTrans("app.action.logout") }}</small>
                                    <i class="icon-base ti tabler-logout ms-2 icon-14px"></i>
                                </Link>
                            </div>
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </nav>
    <div v-if="expiredServiceModal" class="modal fade show d-block service-expiry-modal"
        role="alertdialog" aria-modal="true" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">{{ t('visitor_services.expiry_modal_title') }}</h5>
                    <button type="button" class="btn-close" :aria-label="t('confirm.close')" :disabled="acknowledgingExpiredService"
                        @click="closeExpiredServiceModal"></button>
                </div>
                <div class="modal-body">
                    <p>{{ t('visitor_services.expiry_modal_message', {
                        person: expiredServiceModal.person_name,
                        service: expiredServiceModal.service_name,
                    }) }}</p>
                    <div class="text-muted small">
                        {{ t('visitor_services.session_end') }}: {{ expiredServiceModal.expires_at?.slice(0, 16) }}
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" :disabled="acknowledgingExpiredService" @click="closeExpiredServiceModal">
                        {{ t('confirm.close') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
    <div v-if="expiredServiceModal" class="modal-backdrop fade show service-expiry-backdrop"></div>
</template>

<style scoped>
.service-expiry-modal {
    z-index: 1101;
}

.service-expiry-backdrop {
    z-index: 1100;
}

.notification-link {
    position: relative;
}

.badge-notifications {
    font-size: .65rem;
    line-height: 1;
    min-width: 1.1rem;
    padding: .25rem .35rem;
    position: absolute;
    right: -.25rem;
    top: .2rem;
}
</style>
