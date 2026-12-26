<?php

use App\Http\Controllers\Admin\ManualTimeController as AdminManualTimeController;
use App\Http\Controllers\Admin\OfficeSettingController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ManualTimeController;
use App\Http\Controllers\ScreenshotController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StaffReportController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');
});

Route::post('/logout', [LoginController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware('permission:dashboard.view')
        ->name('dashboard');

    Route::get('/my-reports', [StaffReportController::class, 'index'])
        ->middleware('permission:reports.mine.view')
        ->name('reports.mine');

    Route::get('/sessions/{workSession}', [SessionController::class, 'show'])->name('sessions.show');
    Route::get('/screenshots/{screenshot}', [ScreenshotController::class, 'show'])->name('screenshots.show');

    Route::get('/manual-time', [ManualTimeController::class, 'index'])->name('manual-time.index');
    Route::get('/manual-time/create', [ManualTimeController::class, 'create'])->name('manual-time.create');
    Route::post('/manual-time', [ManualTimeController::class, 'store'])->name('manual-time.store');
    Route::get('/manual-time/{manualTime}/edit', [ManualTimeController::class, 'edit'])->name('manual-time.edit');
    Route::put('/manual-time/{manualTime}', [ManualTimeController::class, 'update'])->name('manual-time.update');
    Route::delete('/manual-time/{manualTime}', [ManualTimeController::class, 'destroy'])->name('manual-time.destroy');
});

Route::middleware('auth')
    ->prefix('admin')
    ->name('admin.')
    ->group(function (): void {
        Route::get('/reports', [ReportController::class, 'index'])
            ->middleware('permission:reports.daily.view')
            ->name('reports.index');
        Route::get('/reports/monthly', [ReportController::class, 'monthly'])
            ->middleware('permission:reports.monthly.view')
            ->name('reports.monthly');
        Route::get('/reports/export', [ReportController::class, 'export'])
            ->middleware('permission:reports.export')
            ->name('reports.export');
        Route::get('/reports/monthly/export', [ReportController::class, 'exportMonthly'])
            ->middleware('permission:reports.export')
            ->name('reports.monthly.export');
        Route::post('/reports/door-openings/{doorOpening}/accept', [ReportController::class, 'acceptDoorOpening'])
            ->middleware('permission:reports.door_open.review')
            ->name('reports.door-openings.accept');
        Route::post('/reports/door-openings/{doorOpening}/reject', [ReportController::class, 'rejectDoorOpening'])
            ->middleware('permission:reports.door_open.review')
            ->name('reports.door-openings.reject');

        Route::get('/settings', [OfficeSettingController::class, 'edit'])
            ->middleware('permission:settings.manage')
            ->name('settings.edit');
        Route::put('/settings', [OfficeSettingController::class, 'update'])
            ->middleware('permission:settings.manage')
            ->name('settings.update');

        Route::get('/staff', [StaffController::class, 'index'])
            ->middleware('permission:staff.view')
            ->name('staff.index');
        Route::get('/staff/create', [StaffController::class, 'create'])
            ->middleware('permission:staff.manage')
            ->name('staff.create');
        Route::post('/staff', [StaffController::class, 'store'])
            ->middleware('permission:staff.manage')
            ->name('staff.store');
        Route::get('/staff/{staff}/edit', [StaffController::class, 'edit'])
            ->middleware('permission:staff.manage')
            ->name('staff.edit');
        Route::put('/staff/{staff}', [StaffController::class, 'update'])
            ->middleware('permission:staff.manage')
            ->name('staff.update');

        Route::get('/manual-time', [AdminManualTimeController::class, 'index'])
            ->middleware('permission:manual_time.view_all')
            ->name('manual-time.index');
        Route::get('/manual-time/create', [AdminManualTimeController::class, 'create'])
            ->middleware('permission:manual_time.add_others')
            ->name('manual-time.create');
        Route::post('/manual-time', [AdminManualTimeController::class, 'store'])
            ->middleware('permission:manual_time.add_others')
            ->name('manual-time.store');
        Route::get('/manual-time/{manualTime}/edit', [AdminManualTimeController::class, 'edit'])
            ->middleware('permission:manual_time.edit_any')
            ->name('manual-time.edit');
        Route::put('/manual-time/{manualTime}', [AdminManualTimeController::class, 'update'])
            ->middleware('permission:manual_time.edit_any')
            ->name('manual-time.update');
        Route::delete('/manual-time/{manualTime}', [AdminManualTimeController::class, 'destroy'])
            ->middleware('permission:manual_time.edit_any')
            ->name('manual-time.destroy');
        Route::post('/manual-time/{manualTime}/approve', [AdminManualTimeController::class, 'approve'])
            ->middleware('permission:manual_time.approve')
            ->name('manual-time.approve');
        Route::post('/manual-time/{manualTime}/unapprove', [AdminManualTimeController::class, 'unapprove'])
            ->middleware('permission:manual_time.approve')
            ->name('manual-time.unapprove');
        Route::post('/manual-time/{manualTime}/reject', [AdminManualTimeController::class, 'reject'])
            ->middleware('permission:manual_time.approve')
            ->name('manual-time.reject');
        Route::post('/manual-time/access/{staff}', [AdminManualTimeController::class, 'updateAccess'])
            ->middleware('permission:manual_time.permit')
            ->name('manual-time.access');

        Route::get('/roles', [RoleController::class, 'index'])
            ->middleware('permission:roles.manage')
            ->name('roles.index');
        Route::get('/roles/create', [RoleController::class, 'create'])
            ->middleware('permission:roles.manage')
            ->name('roles.create');
        Route::post('/roles', [RoleController::class, 'store'])
            ->middleware('permission:roles.manage')
            ->name('roles.store');
        Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])
            ->middleware('permission:roles.manage')
            ->name('roles.edit');
        Route::put('/roles/{role}', [RoleController::class, 'update'])
            ->middleware('permission:roles.manage')
            ->name('roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
            ->middleware('permission:roles.manage')
            ->name('roles.destroy');
    });
