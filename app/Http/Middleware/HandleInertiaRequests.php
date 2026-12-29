<?php

namespace App\Http\Middleware;

use App\Services\Access\AccessService;
use App\Services\Notifications\NotificationService;
use App\Services\Users\StaffAccessService;
use App\Support\SupportedLocales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // return [
        //     ...parent::share($request),
        //     'auth' => [
        //         'user' => $request->user(),
        //     ],
        // ];
        $user = Auth::user();

        $gym = $user?->gym;
        $memberCapabilities = config('permission.teams') ? app(\App\Services\People\MemberAccessService::class)->capabilities($user) : null;

        $langs = $gym
            ? $gym->languages()
                ->wherePivot('active', true)
                ->pluck('code')
                ->values()
                ->all()
            : SupportedLocales::CODES;

        if ($langs === []) {
            $langs = SupportedLocales::CODES;
        }

        $lang = app()->getLocale();

        $roleName = $user?->roles?->first()?->name;

        $name = request()->route()?->getName();
        $group = $name ? explode('.', $name)[0] : 'app';

        // $file = lang_path($lang . '/' . $group . ".json");
        // $formFile = lang_path($lang . "/form.json");
        // $navbarFile = lang_path($lang . "/navbar.json");
        // $app = lang_path($lang . "/app.json");

        // ✅ ФРОНТЕНД: JSON из resources/lang/
        $basePath = resource_path("lang/{$lang}");
        $file = "{$basePath}/{$group}.json";
        $formFile = "{$basePath}/form.json";
        $navbarFile = "{$basePath}/navbar.json";
        $app = "{$basePath}/app.json";

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'surname' => $user->surname,
                    'email' => $user->email,
                    'gym_id' => $user->gym_id,
                    'client_id' => $user->gym_id,
                    'role' => $roleName,
                    'role_name' => $roleName,
                    'roles' => $user->roles,
                    'verified' => $user->email_verified_at,
                ] : null,
            ],

            'client_id' => $user?->gym_id,
            'canViewMemberProfile' => $memberCapabilities['profile'] ?? null,
            'sectionCapabilities' => config('permission.teams') ? app(\App\Services\Access\SectionAccessService::class)->capabilities($user) : null,
            'salaryCapabilities' => config('permission.teams') ? app(\App\Services\Access\SalaryAccessService::class)->capabilities($user) : null,
            'financeCapabilities' => config('permission.teams') ? app(\App\Services\Access\FinanceAccessService::class)->capabilities($user) : null,
            'inventoryCapabilities' => config('permission.teams') ? app(\App\Services\Access\InventoryAccessService::class)->capabilities($user) : null,
            'purchaseCapabilities' => config('permission.teams') ? app(\App\Services\Access\PurchaseAccessService::class)->capabilities($user) : null,
            'entryCodeCapabilities' => config('permission.teams') ? app(\App\Services\Access\EntryControlAccessService::class)->capabilities($user) : null,
            'trainerOnly' => config('permission.teams') ? app(\App\Services\Access\SectionAccessService::class)->trainerOnly($user) : null,
            'canViewTrainerSalary' => config('permission.teams') ? app(\App\Services\Access\SectionAccessService::class)->canViewTrainerSalary(is_numeric($request->route('id')) ? (int) $request->route('id') : null) : null,
            'membershipCapabilities' => config('permission.teams') ? app(\App\Services\MembershipSales\MembershipAccessService::class)->capabilities($user) : null,
            'memberCapabilities' => $memberCapabilities,
            'visitorServiceCapabilities' => config('permission.teams') ? app(\App\Services\Access\VisitorServiceAccessService::class)->capabilities($user) : null,
            'canViewMembers' => $memberCapabilities['view'] ?? null,
            'canViewPartners' => config('permission.teams') ? app(AccessService::class)->allows($user, 'partners.view', $gym) : null,
            'canViewStaffList' => config('permission.teams') ? app(StaffAccessService::class)->canViewList($user) : null,
            'roleEditorLink' => $user?->active && $user->gym_id !== null
                && ! $user->hasRole('owner', 'web') && $user->hasRole('super_admin', 'web')
                    ? ['label' => __('gym_roles.title')] : null,

            'notificationUnreadCount' => $user
                ? app(NotificationService::class)->unreadCount($user)
                : 0,

            'translations' => [
                'form' => File::exists($formFile) ? File::json($formFile) : [],
                'page' => File::exists($file) ? File::json($file) : [],
                'navbar' => File::exists($navbarFile) ? File::json($navbarFile) : [],
                // 'modal' => File::exists($modal) ? File::json($modal) : [],
                'app' => File::exists($app) ? File::json($app) : [],

            ],
            'locale' => $lang,
            'lang' => $lang,
            'langs' => $langs,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'err' => function () use ($request) {
                return $request->session()->get('errors')
                    ? $request->session()->get('errors')->getBag('default')->toArray()
                    : (object) [];
            },
        ];
    }
}
