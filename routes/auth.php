<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Category\CategoryController;
use App\Http\Controllers\ContactNoteController;
use App\Http\Controllers\DailyCashboxController;
use App\Http\Controllers\Discount\DiscountController;
use App\Http\Controllers\Documents\DocumentController;
use App\Http\Controllers\EntryCode\EntryCodeController;
use App\Http\Controllers\EntryReportController;
use App\Http\Controllers\FinancialTransactionController;
use App\Http\Controllers\Gyms\GymController;
use App\Http\Controllers\Gyms\GymRoleController;
use App\Http\Controllers\Gyms\GymSettingController;
use App\Http\Controllers\Hdm\HdmConfigurationController;
use App\Http\Controllers\Hdm\HdmOperationController;
use App\Http\Controllers\Membership\MembershipCategoryController;
use App\Http\Controllers\Membership\MembershipPlanController;
use App\Http\Controllers\Membership\MembershipSaleController;
use App\Http\Controllers\Notifications\NotificationController;
use App\Http\Controllers\OwnerSales\OwnerSaleController;
use App\Http\Controllers\Partners\PartnerController;
use App\Http\Controllers\People\ManualEntryScanController;
use App\Http\Controllers\People\PersonController;
use App\Http\Controllers\ProductConsumption\ProductConsumptionController;
use App\Http\Controllers\Products\ProductsController;
use App\Http\Controllers\Purchase\PurchaseController;
use App\Http\Controllers\Reminders\ReminderController;
use App\Http\Controllers\Reports\CommissionsReportController;
use App\Http\Controllers\Reports\EntryExitReportController;
use App\Http\Controllers\Reports\MembershipSalesReportController;
use App\Http\Controllers\Reports\SalespersonCommissionsReportController;
use App\Http\Controllers\Reports\TrainerCommissionsReportController;
use App\Http\Controllers\Reports\TrainerMonthlySalariesReportController;
use App\Http\Controllers\SaleContracts\SaleContractController;
use App\Http\Controllers\SalaryPayoutController;
use App\Http\Controllers\Schedule\ScheduleController;
use App\Http\Controllers\TableDeleteController;
use App\Http\Controllers\TableToggleController;
use App\Http\Controllers\VisitorServices\VisitorServiceController;
use App\Http\Controllers\VisitorServices\VisitorServiceExpiryController;
use App\Http\Controllers\Trainer\TrainerController;
use App\Http\Controllers\Trainer\TrainerPortalController;
use App\Http\Controllers\Users\UserController;
use App\Http\Controllers\Warehouses\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::prefix('{locale}')
    ->where(['locale' => 'en|ru|hy']) // Здесь указываются допустимые значения для локали
    ->group(function () {

        Route::middleware('my_guest')->group(function () {
            Route::get('register', [RegisteredUserController::class, 'create'])
                ->name('register');

            Route::post('register', [RegisteredUserController::class, 'store']);

            Route::get('login', [AuthenticatedSessionController::class, 'create'])
                ->name('login');

            Route::post('login', [AuthenticatedSessionController::class, 'store']);

            Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
                ->name('password.request');

            Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
                ->name('password.email');

            Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
                ->name('password.reset');

            Route::post('reset-password', [NewPasswordController::class, 'store'])
                ->name('password.store');
        });
    });

Route::prefix('{locale}')
    ->where(['locale' => 'en|ru|hy']) // Здесь указываются допустимые значения для локали
    ->group(function () {

        Route::middleware(['auth', 'gym.permissions'])->group(function () {
            Route::get('my-daily-cashbox', [DailyCashboxController::class, 'index'])
                ->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':own_cashbox')
                ->name('daily-cashbox.index');

            Route::get('verify-email', EmailVerificationPromptController::class)
                ->name('verification.notice');

            Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
                ->middleware(['signed', 'throttle:6,1'])
                ->name('verification.verify');

            Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
                ->middleware('throttle:6,1')
                ->name('verification.send');

            Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
                ->name('password.confirm');

            Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

            Route::put('password', [PasswordController::class, 'update'])->name('password.update');

            Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
                ->name('logout');

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':audit')->prefix('logs')->name('logs.')->group(function () {
                Route::get('/', [ActivityLogController::class, 'index'])->name('index');
                Route::get('/{log}', [ActivityLogController::class, 'show'])->name('show');
            });

            Route::prefix('notifications')->name('notifications.')->group(function () {
                Route::get('/', [NotificationController::class, 'index'])->name('index');
                Route::get('/create', [NotificationController::class, 'create'])->name('create');
                Route::post('/', [NotificationController::class, 'store'])->name('store');
                Route::delete('/all', [NotificationController::class, 'destroyAll'])->name('destroy-all');
                Route::delete('/{notification}', [NotificationController::class, 'destroy'])->name('destroy');
            });

            Route::get('subscription-expired', [OwnerSaleController::class, 'accessExpired'])
                ->name('owner-sales.access-expired');

            Route::prefix('owner-sales')->name('owner-sales.')->middleware('role:owner')->group(function () {
                Route::get('/', [OwnerSaleController::class, 'index'])->name('index');
                Route::get('/create', [OwnerSaleController::class, 'create'])->name('create');
                Route::post('/', [OwnerSaleController::class, 'store'])->name('store');
                Route::get('/{ownerSale}/edit', [OwnerSaleController::class, 'edit'])->name('edit');
                Route::put('/{ownerSale}', [OwnerSaleController::class, 'update'])->name('update');
                Route::patch('/{ownerSale}/cancel', [OwnerSaleController::class, 'cancel'])->name('cancel');
                Route::patch('/{ownerSale}/archive', [OwnerSaleController::class, 'archive'])->name('archive');
                Route::delete('/{ownerSale}', [OwnerSaleController::class, 'destroy'])->name('destroy');
            });

            Route::prefix('reminders')->name('reminders.')->group(function () {
                Route::get('/', [ReminderController::class, 'index'])->name('index');
                Route::post('/', [ReminderController::class, 'store'])->name('store');
                Route::patch('/{reminder}/cancel', [ReminderController::class, 'cancel'])->name('cancel');
            });

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':contact_notes')->prefix('contact-notes')->name('contact-notes.')->group(function () {
                Route::get('/', [ContactNoteController::class, 'index'])->name('index');
                Route::get('/lookup', [ContactNoteController::class, 'lookup'])->name('lookup');
                Route::post('/', [ContactNoteController::class, 'store'])->name('store');
                Route::post('/profiles/{contactProfile}/phones', [ContactNoteController::class, 'addRelated'])->name('add-related');
                Route::post('/profiles/{contactProfile}/link-existing', [ContactNoteController::class, 'linkExisting'])->name('link-existing');
                Route::patch('/profiles/{contactProfile}', [ContactNoteController::class, 'updateProfile'])->name('update-profile');
                Route::post('/profiles/{contactProfile}/notes', [ContactNoteController::class, 'addProfileNote'])->name('add-profile-note');
                Route::post('/{contactNote}/notes', [ContactNoteController::class, 'addNote'])->name('add-note');
            });

            Route::prefix('reports')->name('reports.')->group(function () {
                Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':partner_reports')->group(function () {
                    Route::get('/partner-membership-sales', [\App\Http\Controllers\Reports\PartnerMembershipSalesReportController::class, 'index'])->name('partner-membership-sales');
                    Route::get('/partner-membership-sales/export', [\App\Http\Controllers\Reports\PartnerMembershipSalesReportController::class, 'export'])->name('partner-membership-sales.export');
                    Route::post('/partner-membership-sales/invoice', [\App\Http\Controllers\Reports\PartnerMembershipSalesReportController::class, 'invoice'])->name('partner-membership-sales.invoice');
                    Route::put('/partner-membership-sales/invoice-settings', [\App\Http\Controllers\Reports\PartnerMembershipSalesReportController::class, 'saveInvoiceSettings'])->name('partner-membership-sales.invoice-settings');
                });
                Route::get('/membership-sales', [MembershipSalesReportController::class, 'index'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':sales_reports')
                    ->name('membership-sales');
                Route::get('/membership-sales/export', [MembershipSalesReportController::class, 'export'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':sales_reports')
                    ->name('membership-sales.export');
                Route::get('/entry-exit', [EntryExitReportController::class, 'index'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':entry_reports')
                    ->name('entry-exit');
                Route::get('/entry-exit/export', [EntryExitReportController::class, 'export'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':entry_reports')
                    ->name('entry-exit.export');
                Route::get('/commissions', [CommissionsReportController::class, 'index'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('commissions');
                Route::get('/commissions/export', [CommissionsReportController::class, 'export'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('commissions.export');
                Route::get('/trainer-commissions', [TrainerCommissionsReportController::class, 'index'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('trainer-commissions');
                Route::get('/trainer-commissions/export', [TrainerCommissionsReportController::class, 'export'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('trainer-commissions.export');
                Route::get('/trainer-monthly-salaries', [TrainerMonthlySalariesReportController::class, 'index'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('trainer-monthly-salaries');
                Route::get('/trainer-monthly-salaries/export', [TrainerMonthlySalariesReportController::class, 'export'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('trainer-monthly-salaries.export');
                Route::get('/salesperson-commissions', [SalespersonCommissionsReportController::class, 'index'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('salesperson-commissions');
                Route::get('/salesperson-commissions/export', [SalespersonCommissionsReportController::class, 'export'])->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salary_reports')
                    ->name('salesperson-commissions.export');
            });

            Route::prefix('salary-payouts')->name('salary-payouts.')->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':salaries')->group(function () {
                Route::get('/', [SalaryPayoutController::class, 'index'])->name('index');
                Route::get('/export', [SalaryPayoutController::class, 'export'])->name('export');
                Route::post('/', [SalaryPayoutController::class, 'store'])->name('store');
                Route::patch('/{salaryPayout}/void', [SalaryPayoutController::class, 'void'])->name('void');
                Route::post('/{salaryPayout}/refund', [SalaryPayoutController::class, 'refund'])->name('refund');
                Route::post(
                    '/assignments/{salaryPayableAssignment}/transfer',
                    [SalaryPayoutController::class, 'transfer']
                )->name('transfer');
            });

            Route::prefix('finance')->name('finance.')->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':finance')->group(function () {
                Route::get('/', [FinancialTransactionController::class, 'index'])->name('index');
                Route::get('/customers', [FinancialTransactionController::class, 'customers'])->name('customers');
                Route::get('/export', [FinancialTransactionController::class, 'export'])->name('export');
                Route::get('/print', [FinancialTransactionController::class, 'print'])->name('print');
                Route::post('/transactions', [FinancialTransactionController::class, 'store'])->name('store');
                Route::post('/categories', [FinancialTransactionController::class, 'storeCategory'])->name('categories.store');
                Route::post(
                    '/transactions/{financialTransaction}/reverse',
                    [FinancialTransactionController::class, 'reverse'],
                )->name('reverse');
            });

            // ====== users ================
            Route::prefix('user')->name('user.')->middleware('gym.permissions')->group(function () {
                Route::get('/list', [UserController::class, 'list'])->name('list');
                Route::get('/create', [UserController::class, 'create'])->name('create');
                Route::get('/role-options', \App\Http\Controllers\Users\StaffRoleOptionsController::class)->name('role-options');
                Route::post('/store', [UserController::class, 'store'])->name('store');

                Route::middleware('check.gym:User,id')->group(function () {
                    Route::get('/edit/{id}', [UserController::class, 'edit'])->name('edit');
                    Route::patch('/update/{id}', [UserController::class, 'update'])->name('update');
                    Route::get('/show/{id}', [UserController::class, 'show'])->name('show');
                    Route::post('/show/{id}/attendance', [UserController::class, 'storeAttendance'])->name('attendance.store');
                });
            });

            // ====== people ================
            Route::prefix('person')->name('person.')->group(function () {
                Route::get('/list', [PersonController::class, 'list'])->name('list');
                Route::post('/manual-scan', ManualEntryScanController::class)->name('manual-scan');
                Route::get('/create', [PersonController::class, 'create'])->name('create');
                Route::get('/newcomer/{contactProfile}', [PersonController::class, 'createNewcomer'])->name('newcomer.create');
                Route::post('/newcomer/{contactProfile}', [PersonController::class, 'storeNewcomer'])->name('newcomer.store');
                Route::post('/store', [PersonController::class, 'store'])->name('store');

                // Route::middleware('check.gym:Person,id')->group(function () {
                Route::get('/profile/{id}', [PersonController::class, 'profile'])->name('profile');
                Route::post('/profile/{id}/notes', [PersonController::class, 'storeProfileNote'])->name('profile.notes.store');
                Route::get('/visits/{id}', [PersonController::class, 'visitManagement'])->name('visits');
                Route::post('/visits/{id}', [PersonController::class, 'storeVisit'])->name('visits.store');
                Route::get('/edit/{id}', [PersonController::class, 'edit'])->name('edit');
                Route::patch('/update/{id}', [PersonController::class, 'update'])->name('update');
                Route::patch('/{id}/block', [PersonController::class, 'block'])->name('block');
                // });
            });

            Route::get('/access/roles', [GymRoleController::class, 'index'])->middleware('gym.permissions')->name('access.roles.index');

            // ====== gym ================
            Route::prefix('gym')->name('gym.')->group(function () {
                Route::get('/{gym}/roles', [GymRoleController::class, 'edit'])->middleware('gym.permissions')->name('roles.edit');
                Route::patch('/{gym}/roles', [GymRoleController::class, 'update'])->middleware('gym.permissions')->name('roles.update');
                Route::get('/list', [GymController::class, 'list'])->name('list');
                Route::get('/create', [GymController::class, 'create'])->name('create');
                Route::post('/store', [GymController::class, 'store'])->name('store');
                Route::get('/{gym}/settings/create', [GymSettingController::class, 'create'])->name('settings.create');
                Route::post('/{gym}/settings', [GymSettingController::class, 'store'])->name('settings.store');
                Route::get('/{gym}/settings/edit', [GymSettingController::class, 'edit'])->name('settings.edit');
                Route::patch('/{gym}/settings', [GymSettingController::class, 'update'])->name('settings.update');

                Route::middleware('check.gym:User,id')->group(function () {
                    Route::get('/edit/{id}', [GymController::class, 'edit'])->name('edit');
                    Route::patch('/update/{id}', [GymController::class, 'update'])->name('update');
                    Route::delete('/{model}/{id}', [TableDeleteController::class, 'destroyLocale'])->where('model', 'gyms?');
                });
            });

            // ====== Entry Code ================
            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':entry_control')->prefix('entry-code')->name('entry-code.')->group(function () {
                Route::get('/list', [EntryCodeController::class, 'list'])->name('list');
                Route::get('/create', [EntryCodeController::class, 'create'])->name('create');
                Route::post('/store', [EntryCodeController::class, 'store'])->name('store');
                Route::get('/by-gym/{gymId}', [EntryCodeController::class, 'getByGym'])->name('by-gym');

                Route::middleware('check.gym:EntryCode,id')->group(function () {
                    Route::get('/edit/{id}', [EntryCodeController::class, 'edit'])->name('edit');
                    Route::patch('/update/{id}', [EntryCodeController::class, 'update'])->name('update');
                    Route::delete('/{model}/{id}', [TableDeleteController::class, 'destroyLocale'])->where('model', 'entry[-_]?codes?');

                    // Եթե ունեք active/inactive toggle (ըստ անհրաժեշտության)
                    Route::patch('{model}/{id}/toggle-active', [TableToggleController::class, 'toggleChangeLocale'])->where('model', 'entry[-_]?codes?');
                });
            });

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':entry_reports')->prefix('entry-reports')->name('entry-reports.')->group(function () {
                Route::get('/', [EntryReportController::class, 'index'])->name('index');
                Route::get('/export', [EntryReportController::class, 'export'])->name('export');
                Route::get('/{attendance}', [EntryReportController::class, 'show'])->name('show');
            });

            Route::prefix('partner')->name('partner.')->group(function () {
                Route::get('/list', [PartnerController::class, 'list'])->name('list');
                Route::get('/create', [PartnerController::class, 'create'])->name('create');
                Route::post('/store', [PartnerController::class, 'store'])->name('store');

                Route::middleware('check.gym:Partner,id')->group(function () {
                    Route::get('/edit/{id}', [PartnerController::class, 'edit'])->name('edit');
                    Route::patch('/update/{id}', [PartnerController::class, 'update'])->name('update');
                    Route::delete('/{model}/{id}', [TableDeleteController::class, 'destroyLocale'])->where('model', 'partners?');

                    Route::patch('{model}/{id}/toggle-active', [TableToggleController::class, 'toggleChangeLocale'])->where('model', 'partners?');
                });
            });

            // ====== Warehouse ================
            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':warehouses')->prefix('warehouse')->name('warehouse.')->group(function () {
                Route::get('/list', [WarehouseController::class, 'list'])->name('list');
                Route::get('/create', [WarehouseController::class, 'create'])->name('create');
                Route::post('/store', [WarehouseController::class, 'store'])->name('store');

                Route::middleware('check.gym:Warehouse,id')->group(function () {
                    Route::get('/edit/{id}', [WarehouseController::class, 'edit'])->name('edit');
                    Route::patch('/update/{id}', [WarehouseController::class, 'update'])->name('update');
                    Route::delete('/{model}/{id}', [TableDeleteController::class, 'destroyLocale'])->where('model', 'warehouses?');
                    Route::patch('{model}/{id}/toggle-active', [TableToggleController::class, 'toggleChangeLocale'])->where('model', 'warehouses?');
                });
            });

            // ====== Membership Category ================
            Route::middleware(\App\Http\Middleware\AuthorizeMembershipAccess::class)->prefix('membership-category')->name('membership-category.')->group(function () {
                Route::get('/', [MembershipCategoryController::class, 'list'])->name('list');
                Route::get('/create', [MembershipCategoryController::class, 'create'])->name('create');
                Route::post('/', [MembershipCategoryController::class, 'store'])->name('store');

                Route::middleware('check.gym:MembershipCategory,id')->group(function () {
                    Route::get('/{id}/edit', [MembershipCategoryController::class, 'edit'])->name('edit');
                    Route::patch('/{id}', [MembershipCategoryController::class, 'update'])->name('update');
                    Route::delete('/{id}', [MembershipCategoryController::class, 'destroy'])->name('destroy');
                });
            });

            // ====== Discounts ================
            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':discounts')->prefix('discount')->name('discount.')->group(function () {
                Route::get('/', [DiscountController::class, 'list'])->name('list');
                Route::get('/create', [DiscountController::class, 'create'])->name('create');
                Route::post('/', [DiscountController::class, 'store'])->name('store');

                // Route::middleware('check.gym:Discount,id')->group(function () {
                Route::get('/{id}/edit', [DiscountController::class, 'edit'])->name('edit');
                Route::patch('/{id}', [DiscountController::class, 'update'])->name('update');
                Route::delete('/{model}/{id}', [TableDeleteController::class, 'destroyLocale'])->where('model', 'discounts?');
                Route::patch('/{model}/{id}/toggle-active', [TableToggleController::class, 'toggleChangeLocale'])->where('model', 'discounts?');
                // });
            });

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':categories')->prefix('categories')->name('categories.')->group(function () {
                Route::get('/', [CategoryController::class, 'index'])->name('index');
                Route::get('/create', [CategoryController::class, 'create'])->name('create');
                Route::post('/', [CategoryController::class, 'store'])->name('store');

                Route::middleware('check.gym:InventoryCategory,id')->group(function () {
                    Route::get('/edit/{id}', [CategoryController::class, 'edit'])->name('edit');
                    Route::put('/{id}', [CategoryController::class, 'update'])->name('update');
                    Route::delete('/{id}', [CategoryController::class, 'destroy'])->name('destroy');
                });
            });

            // ====== users ================
            Route::middleware(\App\Http\Middleware\AuthorizeMembershipAccess::class)->prefix('membership-plan')->name('membership_plan.')->group(function () {
                Route::get('/list', [MembershipPlanController::class, 'list'])->name('list');
                Route::get('/create', [MembershipPlanController::class, 'create'])->name('create');
                Route::post('/store', [MembershipPlanController::class, 'store'])->name('store');

                Route::middleware('check.gym:MembershipPlan,id')->group(function () {
                    Route::get('/edit/{id}', [MembershipPlanController::class, 'edit'])->name('edit');
                    Route::put('/update/{id}', [MembershipPlanController::class, 'update'])->name('update');
                });
            });

            Route::prefix('visitor-services')->name('visitor-services.')
                ->middleware(\App\Http\Middleware\EnsureVisitorServiceEditor::class.':view')
                ->group(function () {
                    Route::get('/expired-sessions', [VisitorServiceExpiryController::class, 'pending'])->name('expired-sessions.pending');
                    Route::post('/expired-sessions/{use}/acknowledge', [VisitorServiceExpiryController::class, 'acknowledge'])->name('expired-sessions.acknowledge');
                    Route::get('/categories', [VisitorServiceController::class, 'categoriesIndex'])->name('categories.index');
                    Route::get('/', [VisitorServiceController::class, 'index'])->name('index');
                    Route::get('/sales', [VisitorServiceController::class, 'salesIndex'])->name('sales.index');

                    Route::middleware(\App\Http\Middleware\EnsureVisitorServiceEditor::class.':catalog')->group(function () {
                        Route::get('/categories/create', [VisitorServiceController::class, 'categoriesCreate'])->name('categories.create');
                        Route::post('/categories', [VisitorServiceController::class, 'storeCategory'])->name('categories.store');
                        Route::get('/categories/{category}/edit', [VisitorServiceController::class, 'categoriesEdit'])->name('categories.edit');
                        Route::put('/categories/{category}', [VisitorServiceController::class, 'updateCategory'])->name('categories.update');

                        Route::get('/create', [VisitorServiceController::class, 'createService'])->name('services.create');
                        Route::post('/services', [VisitorServiceController::class, 'storeService'])->name('services.store');
                        Route::get('/services/{service}/edit', [VisitorServiceController::class, 'editService'])->name('services.edit');
                        Route::put('/services/{service}', [VisitorServiceController::class, 'updateService'])->name('services.update');
                    });

                    Route::middleware(\App\Http\Middleware\EnsureVisitorServiceEditor::class)->group(function () {
                        Route::get('/people/{person}/sell', [VisitorServiceController::class, 'createSale'])->name('sales.create');
                        Route::post('/people/{person}/sales', [VisitorServiceController::class, 'storeForPerson'])->name('sales.person.store');
                        Route::get('/people', [VisitorServiceController::class, 'searchPeople'])->name('people');
                        Route::post('/sales', [VisitorServiceController::class, 'storeSale'])->name('sales.store');
                        Route::post('/sales/{sale}/entry', [VisitorServiceController::class, 'recordEntry'])->name('sales.entry');
                        Route::patch('/sales/{sale}/cancel', [VisitorServiceController::class, 'cancelSale'])->name('sales.cancel');
                    });
                });

            Route::middleware(\App\Http\Middleware\AuthorizeMembershipAccess::class)->prefix('membership-sale')->name('membership_sale.')->group(function () {
                Route::get('/list', [MembershipSaleController::class, 'list'])->name('list');
                Route::get('/create/{person}', [MembershipSaleController::class, 'create'])->name('create');
                Route::post('/single-visit/store/{person}', [MembershipSaleController::class, 'storeSingleVisit'])->name('single-visit.store');
                Route::post('/store/{person}', [MembershipSaleController::class, 'store'])->name('store');
                Route::post('/activate-waiting/{id}', [MembershipSaleController::class, 'activateWaitingMembership'])
                    ->middleware('check.gym:PersonMembership,id')
                    ->name('activate_waiting');
                Route::middleware('check.gym:MembershipSale,id')->group(function () {
                    Route::get('/edit/{id}', [MembershipSaleController::class, 'edit'])->name('edit');
                    Route::get('/payments/{id}', [MembershipSaleController::class, 'payments'])->name('payments');
                    Route::post('/payments/{id}', [MembershipSaleController::class, 'storePayment'])->name('payments.store');
                    Route::post('/payments/{id}/hdm/{payment}/retry', [MembershipSaleController::class, 'retryPaymentHdmReceipt'])->name('payments.hdm.retry');
                    Route::post('/payments/{id}/hdm/{payment}/check', [MembershipSaleController::class, 'checkPaymentHdmReceipt'])->name('payments.hdm.check');
                    Route::post('/payments/{id}/card/{payment}/resolve', [MembershipSaleController::class, 'resolveCardPayment'])->name('payments.card.resolve');
                    Route::post('/reminders/{id}', [MembershipSaleController::class, 'storeReminder'])->name('reminders.store');
                    Route::get('/guests/{id}', [MembershipSaleController::class, 'guests'])->name('guests');
                    Route::get('/guests/{id}/lookup', [MembershipSaleController::class, 'lookupGuest'])->name('guests.lookup');
                    Route::post('/guests/{id}', [MembershipSaleController::class, 'storeGuest'])->name('guests.store');
                    Route::get('/freezes/{id}', [MembershipSaleController::class, 'freezes'])->name('freezes');
                    Route::post('/freezes/{id}', [MembershipSaleController::class, 'storeFreeze'])->name('freezes.store');
                    Route::post('/freezes/{id}/{freeze}/cancel', [MembershipSaleController::class, 'cancelFreeze'])->name('freezes.cancel');
                    Route::get('/change-trainer/{id}', [MembershipSaleController::class, 'changeTrainer'])->name('change_trainer');
                    Route::patch('/change-trainer/{id}', [MembershipSaleController::class, 'updateTrainer'])->name('change_trainer.update');
                    Route::post('/refunds/{id}', [MembershipSaleController::class, 'storeRefund'])->name('refunds.store');
                    Route::post('/terminate/{id}', [MembershipSaleController::class, 'terminateWithPrepaymentRefund'])->name('terminate');
                    Route::post('/terminate/{id}/resume', [MembershipSaleController::class, 'resumePrepaymentTermination'])->name('terminate.resume');
                    Route::post('/cancel/{id}', [MembershipSaleController::class, 'cancel'])->name('cancel');
                    Route::patch('/update/{id}', [MembershipSaleController::class, 'update'])->name('update');
                    Route::delete('/{id}', [MembershipSaleController::class, 'destroy'])->name('destroy');
                });
            });

            Route::middleware(\App\Http\Middleware\AuthorizeMembershipAccess::class)->prefix('sale-contract')->name('sale_contract.')->group(function () {
                Route::get('/sale/{sale}', [SaleContractController::class, 'show'])->name('show');
                Route::get('/sale/{sale}/pdf/{contract}', [SaleContractController::class, 'download'])->name('download');
                Route::post('/sale/{sale}/reissue', [SaleContractController::class, 'reissue'])->name('reissue');
                Route::post('/sale/{sale}/retry/{contract}', [SaleContractController::class, 'retry'])->name('retry');
            });

            Route::prefix('hdm')->name('hdm.')->group(function () {
                Route::post('/update-operation-status', [HdmOperationController::class, 'updateStatus'])
                    ->name('update_operation_status');
            });

            Route::prefix('hdm-configurations')
                ->name('hdm-configurations.')
                ->middleware('role:owner')
                ->group(function () {
                    Route::get('/', [HdmConfigurationController::class, 'index'])->name('index');
                    Route::get('/create', [HdmConfigurationController::class, 'create'])->name('create');
                    Route::post('/', [HdmConfigurationController::class, 'store'])->name('store');
                    Route::get('/{hdmConfig}/edit', [HdmConfigurationController::class, 'edit'])->name('edit');
                    Route::put('/{hdmConfig}', [HdmConfigurationController::class, 'update'])->name('update');
                    Route::patch('/{hdmConfig}/status', [HdmConfigurationController::class, 'toggleStatus'])->name('status');
                    Route::delete('/{hdmConfig}', [HdmConfigurationController::class, 'destroy'])->name('destroy');
                    Route::post('/{hdmConfig}/cashiers', [HdmConfigurationController::class, 'storeCashier'])->name('cashiers.store');
                    Route::put('/{hdmConfig}/cashiers/{cashier}', [HdmConfigurationController::class, 'updateCashier'])->name('cashiers.update');
                    Route::delete('/{hdmConfig}/cashiers/{cashier}', [HdmConfigurationController::class, 'destroyCashier'])->name('cashiers.destroy');
                });

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':products')->prefix('products')->name('products.')->group(function () {
                Route::get('/', [ProductsController::class, 'index'])->name('index');
                Route::get('/create', [ProductsController::class, 'create'])->name('create');
                Route::post('/', [ProductsController::class, 'store'])->name('store');

                Route::middleware('check.gym:InventoryProduct,id')->group(function () {
                    Route::get('/{id}/receive', [ProductsController::class, 'receiveBatch'])->name('batches.create');
                    Route::post('/{id}/receive', [ProductsController::class, 'storeBatch'])->name('batches.store');
                    Route::get('/edit/{id}', [ProductsController::class, 'edit'])->name('edit');
                    Route::put('/{id}', [ProductsController::class, 'update'])->name('update');
                    Route::delete('/{id}', [ProductsController::class, 'destroy'])->name('destroy');
                });
            });

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':schedules')->prefix('schedule')->name('schedule.')->group(function () {
                Route::get('/', [ScheduleController::class, 'index'])->name('index');
                Route::get('/trainer-occupancy', [ScheduleController::class, 'trainerOccupancy'])->name('trainer_occupancy');
                Route::get('/create', [ScheduleController::class, 'create'])->name('create');
                Route::post('/', [ScheduleController::class, 'store'])->name('store');

                // Route::middleware('check.gym:ScheduleName,id')->group(function () {
                Route::get('/edit/{id}', [ScheduleController::class, 'edit'])->name('edit');
                Route::put('/{id}', [ScheduleController::class, 'update'])->name('update');
                Route::delete('/{id}', [ScheduleController::class, 'destroy'])->name('destroy');
                // });
            });

            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':consumption')->prefix('product-consumptions')->name('product-consumptions.')->group(function () {
                Route::get('/', [ProductConsumptionController::class, 'index'])->name('index');
                Route::get('/lookup', [ProductConsumptionController::class, 'lookup'])->name('lookup');
                Route::get('/create', [ProductConsumptionController::class, 'create'])
                    ->name('create');
                Route::post('/', [ProductConsumptionController::class, 'store'])
                    ->name('store');
                Route::middleware('check.gym:InventoryProduct,id')->group(function () {
                    Route::get('/edit/{id}', [ProductConsumptionController::class, 'edit'])->name('edit');
                    Route::put('/{id}', [ProductConsumptionController::class, 'update'])->name('update');
                    Route::delete('/{id}', [ProductConsumptionController::class, 'destroy'])->name('destroy');
                });
            });


            Route::middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':trainers')->prefix('trainer')->name('trainer.')->group(function () {
                Route::get('/my-schedules', [TrainerPortalController::class, 'mySchedules'])->name('my-schedules');
                Route::get('/my-customers', [TrainerPortalController::class, 'myCustomers'])->name('my-customers');
                Route::get('/today-visits', [TrainerPortalController::class, 'todayVisits'])->name('today-visits');
                Route::get('/my-customers/{personId}', [TrainerPortalController::class, 'myCustomer'])->name('my-customers.show');
                Route::get('/my-salaries', [TrainerPortalController::class, 'mySalaries'])->name('my-salaries');
                Route::get('/', [TrainerController::class, 'index'])->name('index');
                Route::get('/{id}/profile', [TrainerController::class, 'profile'])->name('profile');
                Route::post('/{id}/freeze', [TrainerController::class, 'freeze'])->name('freeze');
                Route::post('/{id}/freezes/{freezeId}/cancel', [TrainerController::class, 'cancelFreeze'])->name('freeze.cancel');
                Route::get('/{id}/salary', [TrainerController::class, 'salary'])->name('salary');
                Route::patch('/{id}/salary/status', [TrainerController::class, 'updateSalaryStatus'])->name('salary.status');
                Route::patch('/{id}/salary/transfer', [TrainerController::class, 'transferSalary'])->name('salary.transfer');
                Route::get('/{id}/edit', [TrainerController::class, 'edit'])->name('edit');
                Route::post('/{id}', [TrainerController::class, 'store'])->name('store');
                Route::put('/{id}', [TrainerController::class, 'update'])->name('update');
            });

            Route::prefix('purchase')->name('purchase.')->middleware(\App\Http\Middleware\AuthorizeSectionAccess::class.':purchases')->group(function () {
                Route::get('/', [PurchaseController::class, 'index'])->name('index');
                Route::get('/history', [PurchaseController::class, 'history'])->name('history');
                Route::post('/sell', [PurchaseController::class, 'sell'])->name('sell');
                Route::post('/{purchase}/refund', [PurchaseController::class, 'refund'])->name('refund');
                Route::post('/refunds/{refund}/retry-hdm', [PurchaseController::class, 'retryRefund'])->name('refund.retry_hdm');
            });
        });
    });

Route::middleware(['auth', 'gym.permissions'])->group(function () {
    Route::prefix('tables')->group(function () {
        Route::patch('{model}/{id}/toggle-active', [TableToggleController::class, 'toggleChange']);
        Route::delete('{model}/{id}', [TableDeleteController::class, 'destroy']);
    });

    Route::prefix('documents')->group(function () {
        Route::get('{ownerType}/{ownerId}', [DocumentController::class, 'ownerDocuments']);
        Route::post('{ownerType}/{ownerId}', [DocumentController::class, 'store']);
        Route::delete('{document}', [DocumentController::class, 'destroy']);
    });
});
