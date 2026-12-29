<?php


use App\Http\Controllers\ProfileController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SaleContracts\InternalSaleContractController;
use Inertia\Inertia;
use App\Support\SupportedLocales;

// Route::get('/', function () {
//     return Inertia::render('Welcome', [
//         'canLogin' => Route::has('login'),
//         'canRegister' => Route::has('register'),
//         'laravelVersion' => Application::VERSION,
//         'phpVersion' => PHP_VERSION,
//     ]);
// });

Route::get('/internal/sale-contracts/{uuid}/pdf', [InternalSaleContractController::class, 'download'])
    ->whereUuid('uuid')->middleware('throttle:60,1');

Route::get('/', function () {
    return redirect('/'.SupportedLocales::resolve(request()).'/login');
});


Route::prefix('{locale}')
    ->where(['locale' => 'hy|en|ru'])
    ->middleware(['setLocale'])
    ->group(function () {

        Route::get('/dashboard', function () {
            return Inertia::render('Dashboard');
        })->middleware(['auth', 'gym.permissions'])->name('dashboard');

        Route::middleware(['auth', 'gym.permissions'])->group(function () {
            Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
            Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
        });
    });



require __DIR__ . '/auth.php';
/////////
