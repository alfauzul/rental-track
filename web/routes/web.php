<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\AccountsController;
use App\Http\Controllers\BackChargeController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\MovementController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\RentalController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:20,1')->name('login.attempt');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:10,1')->name('password.store');
});

// The link sent to a new email address: works signed in or not (update-85).
Route::get('/confirm-email', [\App\Http\Controllers\ProfileController::class, 'confirm'])->name('email.confirm');
Route::post('/confirm-email', [\App\Http\Controllers\ProfileController::class, 'confirmSave'])->middleware('throttle:20,1')->name('email.confirm.save');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/password', [LoginController::class, 'editPassword'])->name('password.edit');
    Route::post('/password', [LoginController::class, 'updatePassword'])->middleware('throttle:10,1')->name('password.update');

    Route::get('/', [HomeController::class, 'home'])->name('home');
    // The search bar on Home (update-106).
    Route::get('/search', \App\Http\Controllers\SearchController::class)->name('search');
    // Who is online: every open page asks once a minute (update-102).
    Route::post('/online', \App\Http\Controllers\OnlineController::class)->name('online');
    Route::get('/my-team', [\App\Http\Controllers\OnlineController::class, 'team'])->name('team');
    Route::get('/services', [HomeController::class, 'services'])->name('services');
    // The picture or PDF of an announcement card on Home (update-97).
    Route::get('/cards/{id}', [\App\Http\Controllers\HomeCardController::class, 'show'])->name('cards.show');
    // The file it carries, such as a memo (update-123).
    Route::get('/cards/{id}/file/{key}', [\App\Http\Controllers\HomeCardController::class, 'file'])->name('cards.file');
    // Each person's own "My favourites" tiles on Home (update-63).
    Route::get('/favourites', [HomeController::class, 'favourites'])->name('favourites');
    Route::post('/favourites', [HomeController::class, 'saveFavourites'])->name('favourites.save');
    // Each person's own side menu: order, and which items show (update-91).
    Route::get('/menu', [HomeController::class, 'menu'])->name('menu');
    Route::post('/menu', [HomeController::class, 'saveMenu'])->name('menu.save');
    // Each person's own columns in a table, e.g. the Fleet list (update-150).
    Route::post('/columns/{table}', [\App\Http\Controllers\TableColumnsController::class, 'save'])->name('columns.save');
    Route::get('/profile', [\App\Http\Controllers\ProfileController::class, 'show'])->name('profile');
    Route::post('/profile', [\App\Http\Controllers\ProfileController::class, 'update'])->middleware('throttle:10,1')->name('profile.update');
    Route::get('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'photo'])->name('profile.photo');
    Route::post('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'savePhoto'])->middleware('throttle:20,1')->name('profile.photo.save');

    // Notifications: bell list, own choices, devices with phone alerts (update-47).
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications');
    Route::get('/notifications/{id}/open', [\App\Http\Controllers\NotificationController::class, 'open'])->whereNumber('id')->name('notifications.open');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/clear-all', [\App\Http\Controllers\NotificationController::class, 'clearAll'])->name('notifications.clear-all');
    Route::get('/notifications/settings', [\App\Http\Controllers\NotificationController::class, 'settings'])->name('notifications.settings');
    Route::post('/notifications/settings', [\App\Http\Controllers\NotificationController::class, 'save'])->name('notifications.save');
    Route::post('/notifications/devices', [\App\Http\Controllers\NotificationController::class, 'subscribe'])->middleware('throttle:20,1')->name('notifications.subscribe');
    Route::post('/notifications/devices/remove', [\App\Http\Controllers\NotificationController::class, 'unsubscribe'])->name('notifications.unsubscribe');
    Route::post('/notifications/test', [\App\Http\Controllers\NotificationController::class, 'test'])->middleware('throttle:6,1')->name('notifications.test');

    // Drive files (documents, photos) open for any signed-in person who can see the page linking them.
    Route::get('/files/drive/{id}', [\App\Http\Controllers\DriveController::class, 'show'])->name('files.drive');

    // Report PDFs: also linked from the machine page, so service or fleet access is enough (drafts need service).
    Route::get('/service/reports/{report}/pdf', [\App\Http\Controllers\ServiceReportController::class, 'pdf'])->middleware('module:service|master')->whereNumber('report')->name('service.reports.pdf');

    // Fleet (module "master")
    Route::middleware('module:master')->group(function () {
        Route::get('/fleet', [\App\Http\Controllers\FleetController::class, 'index'])->name('fleet');
        Route::get('/fleet/mmhe-epass', [\App\Http\Controllers\FleetController::class, 'epass'])->name('fleet.epass');
        Route::get('/fleet/new', [\App\Http\Controllers\FleetController::class, 'create'])->middleware('module:master,edit')->name('fleet.create');
        Route::post('/fleet', [\App\Http\Controllers\FleetController::class, 'store'])->middleware('module:master,edit')->name('fleet.store');
        Route::get('/fleet/depots', [\App\Http\Controllers\DepotController::class, 'machines'])->middleware('module:master,edit')->name('fleet.depots');
        Route::post('/fleet/depots', [\App\Http\Controllers\DepotController::class, 'saveMachines'])->middleware('module:master,edit')->name('fleet.depots.save');
        Route::get('/fleet/{machine}', [\App\Http\Controllers\FleetController::class, 'show'])->whereNumber('machine')->withTrashed()->name('fleet.show');
        Route::get('/fleet/{machine}/edit', [\App\Http\Controllers\FleetController::class, 'edit'])->middleware('module:master,edit')->name('fleet.edit');
        Route::put('/fleet/{machine}', [\App\Http\Controllers\FleetController::class, 'update'])->middleware('module:master,edit')->name('fleet.update');
        Route::delete('/fleet/{machine}', [\App\Http\Controllers\FleetController::class, 'destroy'])->middleware('module:master,edit')->whereNumber('machine')->name('fleet.destroy');
        Route::post('/fleet/{machine}/restore', [\App\Http\Controllers\FleetController::class, 'restore'])->middleware('module:master,edit')->whereNumber('machine')->withTrashed()->name('fleet.restore');
    });

    // Clients (master data or rental jobs), drivers and vehicles (master data or MOB/DEMOB) (update-59).
    Route::middleware('module:master|rental')->group(function () {
        Route::get('/clients', [ClientController::class, 'index'])->name('clients');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->whereNumber('client')->name('clients.show');
        Route::middleware('module:master|rental,edit')->group(function () {
            Route::get('/clients/new', [ClientController::class, 'create'])->name('clients.create');
            Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
            Route::get('/clients/{client}/edit', [ClientController::class, 'edit'])->whereNumber('client')->name('clients.edit');
            Route::put('/clients/{client}', [ClientController::class, 'update'])->whereNumber('client')->name('clients.update');
            Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->whereNumber('client')->name('clients.destroy');
        });
    });
    Route::middleware('module:master|move')->group(function () {
        Route::get('/drivers', [\App\Http\Controllers\DriverController::class, 'index'])->name('drivers');
        Route::get('/drivers/{driver}', [\App\Http\Controllers\DriverController::class, 'show'])->whereNumber('driver')->name('drivers.show');
        Route::get('/vehicles', [\App\Http\Controllers\VehicleController::class, 'index'])->name('vehicles');
        Route::get('/vehicles/{vehicle}', [\App\Http\Controllers\VehicleController::class, 'show'])->whereNumber('vehicle')->name('vehicles.show');
        Route::middleware('module:master|move,edit')->group(function () {
            Route::get('/drivers/new', [\App\Http\Controllers\DriverController::class, 'create'])->name('drivers.create');
            Route::post('/drivers', [\App\Http\Controllers\DriverController::class, 'store'])->name('drivers.store');
            Route::get('/drivers/{driver}/edit', [\App\Http\Controllers\DriverController::class, 'edit'])->whereNumber('driver')->name('drivers.edit');
            Route::put('/drivers/{driver}', [\App\Http\Controllers\DriverController::class, 'update'])->whereNumber('driver')->name('drivers.update');
            Route::delete('/drivers/{driver}', [\App\Http\Controllers\DriverController::class, 'destroy'])->whereNumber('driver')->name('drivers.destroy');
            Route::get('/vehicles/new', [\App\Http\Controllers\VehicleController::class, 'create'])->name('vehicles.create');
            Route::post('/vehicles', [\App\Http\Controllers\VehicleController::class, 'store'])->name('vehicles.store');
            Route::get('/vehicles/{vehicle}/edit', [\App\Http\Controllers\VehicleController::class, 'edit'])->whereNumber('vehicle')->name('vehicles.edit');
            Route::put('/vehicles/{vehicle}', [\App\Http\Controllers\VehicleController::class, 'update'])->whereNumber('vehicle')->name('vehicles.update');
            Route::delete('/vehicles/{vehicle}', [\App\Http\Controllers\VehicleController::class, 'destroy'])->whereNumber('vehicle')->name('vehicles.destroy');
        });
    });

    // Rental jobs (module "rental")
    Route::middleware('module:rental')->group(function () {
        Route::get('/rental', [RentalController::class, 'index'])->name('rental');
        Route::get('/schedule', [\App\Http\Controllers\ScheduleController::class, 'index'])->name('schedule');
        Route::get('/rental/new', [RentalController::class, 'create'])->middleware('module:rental,edit')->name('rental.create');
        Route::post('/rental', [RentalController::class, 'store'])->middleware('module:rental,edit')->name('rental.store');
        Route::get('/rental/{job}', [RentalController::class, 'show'])->whereNumber('job')->name('rental.show');
        Route::get('/rental/{job}/edit', [RentalController::class, 'edit'])->middleware('module:rental,edit')->name('rental.edit');
        Route::put('/rental/{job}', [RentalController::class, 'update'])->middleware('module:rental,edit')->name('rental.update');
        Route::delete('/rental/{job}', [RentalController::class, 'destroy'])->middleware('module:rental,edit')->name('rental.destroy');
        Route::get('/rental/{job}/delete', [RentalController::class, 'deleteForm'])->middleware('module:rental,edit')->name('rental.delete');
        Route::post('/rental/{job}/restore', [RentalController::class, 'restore'])->middleware('module:rental,edit')->name('rental.restore');
        Route::post('/rental/{job}/remarks', [RentalController::class, 'remark'])->name('rental.remark');
        Route::put('/rental/{job}/remarks/{remark}', [RentalController::class, 'updateRemark'])->name('rental.remark.update');
        Route::put('/rental/{job}/site', [RentalController::class, 'updateSite'])->name('rental.site');
        Route::post('/rental/{job}/dates', [RentalController::class, 'changeDates'])->name('rental.dates');
        Route::get('/rental/{job}/swap', [RentalController::class, 'swapForm'])->middleware('module:rental,edit')->name('rental.swap');
        Route::post('/rental/{job}/swap', [RentalController::class, 'swap'])->middleware('module:rental,edit')->name('rental.swap.store');
        Route::get('/rental/{job}/machine', [RentalController::class, 'correctForm'])->middleware('module:rental,edit')->name('rental.correct');
        Route::post('/rental/{job}/machine', [RentalController::class, 'correct'])->middleware('module:rental,edit')->name('rental.correct.store');
    });

    // MMHE jobs and their paperwork steps (sales and accounts both work on them) (update-74).
    Route::middleware('module:rental|accounts')->group(function () {
        Route::get('/mmhe', [\App\Http\Controllers\MmheController::class, 'index'])->name('mmhe');
        Route::get('/mmhe/{job}', [\App\Http\Controllers\MmheController::class, 'show'])->whereNumber('job')->name('mmhe.show');
        Route::put('/mmhe/{job}', [\App\Http\Controllers\MmheController::class, 'update'])->whereNumber('job')->middleware('module:rental|accounts,edit')->name('mmhe.update');
    });

    // MOB and DEMOB (module "move"). Service staff open them too, and mark done or undo, see Access::canMarkMoves() (update-114).
    Route::middleware('module:move|service')->group(function () {
        Route::get('/mob', [MovementController::class, 'index'])->defaults('kind', 'mob')->name('mob');
        Route::get('/demob', [MovementController::class, 'index'])->defaults('kind', 'demob')->name('demob');
        Route::get('/moves/{movement}/done', [MovementController::class, 'edit'])->middleware('can:mark-moves')->name('moves.edit');
        Route::put('/moves/{movement}', [MovementController::class, 'update'])->middleware('can:mark-moves')->name('moves.update');
        Route::get('/moves/{movement}/transporter', [MovementController::class, 'transport'])->middleware('module:move,edit')->name('moves.transport');
        Route::put('/moves/{movement}/transporter', [MovementController::class, 'transportUpdate'])->middleware('module:move,edit')->name('moves.transport.update');
        Route::post('/moves/{movement}/undo', [MovementController::class, 'undo'])->middleware('can:mark-moves')->name('moves.undo');
    });

    // Back charges (module "back_charge")
    Route::middleware('module:back_charge')->group(function () {
        Route::get('/back-charges', [BackChargeController::class, 'index'])->name('back-charges');
        Route::get('/back-charges/{charge}', [BackChargeController::class, 'show'])->whereNumber('charge')->name('back-charges.show');
        Route::middleware('module:back_charge,edit')->group(function () {
            Route::get('/back-charges/new', [BackChargeController::class, 'create'])->name('back-charges.create');
            Route::post('/back-charges', [BackChargeController::class, 'store'])->name('back-charges.store');
            Route::get('/back-charges/{charge}/edit', [BackChargeController::class, 'edit'])->whereNumber('charge')->name('back-charges.edit');
            Route::put('/back-charges/{charge}', [BackChargeController::class, 'update'])->whereNumber('charge')->name('back-charges.update');
            Route::delete('/back-charges/{charge}', [BackChargeController::class, 'destroy'])->whereNumber('charge')->name('back-charges.destroy');
        });
    });

    // Accounts: invoices and payments (module "accounts")
    Route::middleware('module:accounts')->group(function () {
        Route::get('/accounts', [AccountsController::class, 'index'])->name('accounts');
        Route::get('/accounts/report', [AccountsController::class, 'report'])->name('accounts.report');
        Route::get('/credit-notes', [AccountsController::class, 'creditNotes'])->name('credit-notes');
        Route::get('/credit-notes/{line}', [AccountsController::class, 'creditNoteShow'])->whereNumber('line')->name('credit-notes.show');
        Route::get('/payments', [AccountsController::class, 'payments'])->name('payments');
        Route::get('/accounts/{line}', [AccountsController::class, 'show'])->whereNumber('line')->name('accounts.show');
        Route::middleware('module:accounts,edit')->group(function () {
            Route::post('/accounts/{line}/invoice', [AccountsController::class, 'invoice'])->name('accounts.invoice');
            Route::get('/accounts/new', [AccountsController::class, 'create'])->name('accounts.create');
            Route::post('/accounts', [AccountsController::class, 'store'])->name('accounts.store');
            Route::get('/credit-notes/{line}/edit', [AccountsController::class, 'creditNoteEdit'])->whereNumber('line')->name('credit-notes.edit');
            Route::get('/accounts/{line}/edit', [AccountsController::class, 'edit'])->whereNumber('line')->name('accounts.edit');
            Route::get('/accounts/{line}/payments/new', [AccountsController::class, 'paymentForm'])->whereNumber('line')->name('accounts.payment.new');
            Route::post('/accounts/{line}/payments', [AccountsController::class, 'storePayment'])->name('accounts.payment.store');
            Route::delete('/accounts/{line}/payments/{payment}', [AccountsController::class, 'destroyPayment'])->name('accounts.payment.destroy');
            Route::post('/accounts/{line}/cn', [AccountsController::class, 'creditNote'])->name('accounts.cn');
            Route::delete('/accounts/{line}', [AccountsController::class, 'destroy'])->name('accounts.destroy');
            Route::post('/accounts/{line}/acknowledge', [AccountsController::class, 'acknowledge'])->name('accounts.ack');
            Route::post('/accounts/{line}/clear/{what}', [AccountsController::class, 'clear'])->whereIn('what', ['cn'])->name('accounts.clear');
        });
    });

    // Anyone signed in can log a service call, whatever their access (update-135). Working on it still needs Service Edit.
    Route::get('/service/calls/new', [\App\Http\Controllers\ServiceController::class, 'createCall'])->name('service.calls.create');
    Route::post('/service/calls', [\App\Http\Controllers\ServiceController::class, 'storeCall'])->name('service.calls.store');

    // Phase 4 screens; Glide stays in use for these until they are built.
    Route::middleware('module:service')->group(function () {
        Route::get('/service', [\App\Http\Controllers\ServiceController::class, 'index'])->name('service');
        Route::get('/service/calls', [\App\Http\Controllers\ServiceController::class, 'calls'])->name('service.calls');
        Route::get('/service/calls/{call}', [\App\Http\Controllers\ServiceController::class, 'showCall'])->whereNumber('call')->name('service.calls.show');
        Route::get('/service/calls/{call}/edit', [\App\Http\Controllers\ServiceController::class, 'editCall'])->middleware('module:service,edit')->name('service.calls.edit');
        Route::put('/service/calls/{call}', [\App\Http\Controllers\ServiceController::class, 'updateCall'])->middleware('module:service,edit')->name('service.calls.update');
        Route::post('/service/calls/{call}/visits', [\App\Http\Controllers\ServiceController::class, 'storeVisit'])->middleware('module:service,edit')->name('service.calls.visits.store');
        Route::put('/service/calls/{call}/visits/{visit}', [\App\Http\Controllers\ServiceController::class, 'updateVisit'])->middleware('module:service,edit')->name('service.calls.visits.update');
        Route::delete('/service/calls/{call}/visits/{visit}', [\App\Http\Controllers\ServiceController::class, 'destroyVisit'])->middleware('module:service,edit')->name('service.calls.visits.destroy');
        Route::post('/service/calls/{call}/close', [\App\Http\Controllers\ServiceController::class, 'close'])->middleware('module:service,edit')->name('service.calls.close');
        Route::post('/service/calls/{call}/reopen', [\App\Http\Controllers\ServiceController::class, 'reopen'])->middleware('module:service,edit')->name('service.calls.reopen');
        Route::post('/service/calls/{call}/photos', [\App\Http\Controllers\ServiceController::class, 'addCallPhoto'])->name('service.calls.photos.store');
        Route::delete('/service/calls/{call}/photos/{photo}', [\App\Http\Controllers\ServiceController::class, 'deleteCallPhoto'])->name('service.calls.photos.destroy');
        Route::get('/service/tasks', [\App\Http\Controllers\ServiceController::class, 'tasks'])->name('service.tasks');
        Route::get('/service/tasks/new', [\App\Http\Controllers\ServiceController::class, 'createTask'])->middleware('module:service,edit')->name('service.tasks.create');
        Route::post('/service/tasks', [\App\Http\Controllers\ServiceController::class, 'storeTask'])->middleware('module:service,edit')->name('service.tasks.store');
        Route::post('/service/tasks/{task}/done', [\App\Http\Controllers\ServiceController::class, 'doneTask'])->middleware('module:service,edit')->name('service.tasks.done');
        Route::get('/service/tasks/{task}', [\App\Http\Controllers\ServiceController::class, 'showTask'])->whereNumber('task')->name('service.tasks.show');
        Route::put('/service/tasks/{task}', [\App\Http\Controllers\ServiceController::class, 'updateTask'])->middleware('module:service,edit')->name('service.tasks.update');
        Route::delete('/service/tasks/{task}', [\App\Http\Controllers\ServiceController::class, 'destroyTask'])->middleware('module:service,edit')->name('service.tasks.destroy');
        Route::post('/service/tasks/{task}/visits', [\App\Http\Controllers\ServiceController::class, 'storeTaskVisit'])->middleware('module:service,edit')->name('service.tasks.visits.store');
        Route::put('/service/tasks/{task}/visits/{visit}', [\App\Http\Controllers\ServiceController::class, 'updateTaskVisit'])->middleware('module:service,edit')->name('service.tasks.visits.update');
        Route::delete('/service/tasks/{task}/visits/{visit}', [\App\Http\Controllers\ServiceController::class, 'destroyTaskVisit'])->middleware('module:service,edit')->name('service.tasks.visits.destroy');
        Route::post('/service/tasks/{task}/updates', [\App\Http\Controllers\ServiceController::class, 'addTaskUpdate'])->middleware('module:service,edit')->name('service.tasks.updates.store');
        Route::put('/service/tasks/{task}/updates/{update}', [\App\Http\Controllers\ServiceController::class, 'editTaskUpdate'])->middleware('module:service,edit')->name('service.tasks.updates.update');
        Route::delete('/service/tasks/{task}/updates/{update}', [\App\Http\Controllers\ServiceController::class, 'deleteTaskUpdate'])->middleware('module:service,edit')->name('service.tasks.updates.destroy');
        Route::get('/service/due', [\App\Http\Controllers\ServiceController::class, 'due'])->name('service.due');
        Route::get('/service/reports', [\App\Http\Controllers\ServiceController::class, 'reports'])->name('service.reports');
        Route::get('/service/pma', [\App\Http\Controllers\ServiceController::class, 'pma'])->name('service.pma');
        Route::get('/service/new', [\App\Http\Controllers\ServiceController::class, 'chooser'])->middleware('module:service,edit')->name('service.new');
        Route::get('/service/reports/new', [\App\Http\Controllers\ServiceReportController::class, 'create'])->middleware('module:service,edit')->name('service.reports.create');
        Route::get('/service/reports/ri-checklist', [\App\Http\Controllers\ServiceReportController::class, 'riChecklist'])->middleware('module:service,edit')->name('service.reports.ri');
        Route::post('/service/reports', [\App\Http\Controllers\ServiceReportController::class, 'store'])->middleware('module:service,edit')->name('service.reports.store');
        Route::get('/service/reports/{report}', [\App\Http\Controllers\ServiceReportController::class, 'show'])->whereNumber('report')->name('service.reports.show');
        Route::get('/service/reports/{report}/edit', [\App\Http\Controllers\ServiceReportController::class, 'edit'])->middleware('module:service,edit')->name('service.reports.edit');
        Route::put('/service/reports/{report}', [\App\Http\Controllers\ServiceReportController::class, 'update'])->middleware('module:service,edit')->name('service.reports.update');
        Route::delete('/service/reports/{report}', [\App\Http\Controllers\ServiceReportController::class, 'destroy'])->middleware('module:service,edit')->name('service.reports.destroy');
        Route::post('/service/reports/{report}/reopen', [\App\Http\Controllers\ServiceReportController::class, 'reopen'])->middleware(['module:service,edit', 'can:reopen-reports'])->name('service.reports.reopen');
        Route::post('/service/reports/{report}/photos', [\App\Http\Controllers\ServiceReportController::class, 'uploadPhoto'])->middleware('module:service,edit')->name('service.reports.photos.store');
        Route::delete('/service/reports/{report}/photos/{photo}', [\App\Http\Controllers\ServiceReportController::class, 'deletePhoto'])->middleware('module:service,edit')->name('service.reports.photos.destroy');
    });
    // Analysis and Rental Rate (module "reports": sales, accounts, admin; rates edited with edit level = admin) (update-51).
    // All of it is income and rates, so it also needs Accounts access (update-105).
    Route::middleware(['module:reports', 'module:accounts'])->group(function () {
        Route::get('/analysis', [\App\Http\Controllers\AnalysisController::class, 'index'])->name('analysis');
        Route::get('/rates', [\App\Http\Controllers\AnalysisController::class, 'rates'])->name('rates');
        Route::middleware('module:reports,edit')->group(function () {
            Route::get('/rates/edit', [\App\Http\Controllers\AnalysisController::class, 'editRate'])->name('rates.edit');
            Route::post('/rates', [\App\Http\Controllers\AnalysisController::class, 'saveRate'])->name('rates.save');
            Route::post('/rates/delete', [\App\Http\Controllers\AnalysisController::class, 'deleteRate'])->name('rates.delete');
        });
    });
    // HR (update-64): leave, time off, timesheet, attendance. Who may use it is in App\Hr\Hr (hr_profiles), checked in the controllers.
    Route::controller(\App\Http\Controllers\HrController::class)->prefix('hr')->group(function () {
        Route::get('/', 'page')->defaults('page', 'today')->name('hr');
        Route::get('/leave', 'page')->defaults('page', 'lv')->name('hr.leave');
        Route::get('/leave-schedule', 'page')->defaults('page', 'sch')->name('hr.schedule');
        Route::get('/time-off', 'page')->defaults('page', 'to')->name('hr.timeoff');
        Route::get('/timesheet', 'page')->defaults('page', 'ts')->name('hr.timesheet');
        Route::get('/attendance', 'page')->defaults('page', 'att')->name('hr.attendance');
        Route::get('/approvals', 'page')->defaults('page', 'ap')->name('hr.approvals');
        Route::get('/admin', 'page')->defaults('page', 'adm')->name('hr.admin');
        Route::get('/photo/{staff}', 'photo')->whereNumber('staff')->name('hr.photo');
        Route::get('/selfie/{id}/{side}', 'selfie')->whereNumber('id')->whereIn('side', ['in', 'out'])->name('hr.selfie');
        Route::get('/leave/{id}/attachment', 'attachment')->whereNumber('id')->name('hr.attachment');
    });
    Route::match(['get', 'post'], '/hr/api/{action}', [\App\Http\Controllers\HrApiController::class, 'handle'])->name('hr.api');

    // The office attendance clock (update-152): its Excel report, uploaded by admins and Service Supervisors. Not under /hr, so admins outside HR can open it.
    Route::controller(\App\Http\Controllers\ClockFileController::class)->middleware('can:upload-clock')->group(function () {
        Route::get('/attendance-clock', 'index')->name('clock-file');
        Route::post('/attendance-clock', 'store')->middleware('throttle:20,1')->name('clock-file.store');
    });

    Route::get('/soon', fn () => app(HomeController::class)->soon())->name('soon');

    // Settings (update-82): each person sees the sections they may open, see Settings::pages().
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::get('/settings/work-time', [SettingsController::class, 'hr'])->defaults('page', 'work')->name('settings.work');
    Route::get('/settings/activity-types', [SettingsController::class, 'hr'])->defaults('page', 'opts')->name('settings.activities');

    Route::middleware('can:admin')->group(function () {
        Route::get('/settings/staff', [SettingsController::class, 'staff'])->name('settings.staff');
        Route::get('/settings/access', [SettingsController::class, 'access'])->name('settings.access');
        Route::post('/settings/access', [SettingsController::class, 'saveAccess'])->name('settings.access.update');
        Route::get('/settings/side-menu', [SettingsController::class, 'menu'])->name('settings.menu');
        Route::post('/settings/side-menu', [SettingsController::class, 'saveMenu'])->name('settings.menu.update');
        Route::get('/settings/home-cards', [\App\Http\Controllers\HomeCardController::class, 'index'])->name('settings.cards');
        Route::post('/settings/home-cards', [\App\Http\Controllers\HomeCardController::class, 'store'])->name('settings.cards.store');
        Route::post('/settings/home-cards/{id}/move', [\App\Http\Controllers\HomeCardController::class, 'move'])->name('settings.cards.move');
        Route::post('/settings/home-cards/{id}/file', [\App\Http\Controllers\HomeCardController::class, 'attach'])->name('settings.cards.attach');
        Route::delete('/settings/home-cards/{id}/file', [\App\Http\Controllers\HomeCardController::class, 'detach'])->name('settings.cards.detach');
        Route::delete('/settings/home-cards/{id}', [\App\Http\Controllers\HomeCardController::class, 'destroy'])->name('settings.cards.destroy');
        Route::get('/settings/service', [SettingsController::class, 'service'])->name('settings.service');
        Route::post('/settings/service', [SettingsController::class, 'saveService'])->name('settings.service.update');
        Route::get('/settings/depots', [\App\Http\Controllers\DepotController::class, 'index'])->name('settings.depots');
        Route::post('/settings/depots', [\App\Http\Controllers\DepotController::class, 'store'])->name('settings.depots.store');
        Route::delete('/settings/depots/{depot}', [\App\Http\Controllers\DepotController::class, 'destroy'])->whereNumber('depot')->name('settings.depots.destroy');
        Route::redirect('/settings/accounts', '/settings/emails'); // its place before update-84
        Route::get('/settings/emails', [SettingsController::class, 'emails'])->name('settings.emails');
        Route::post('/settings/emails', [SettingsController::class, 'saveEmails'])->name('settings.emails.update');
        Route::post('/settings/emails/test/{kind}', [SettingsController::class, 'testEmail'])->whereIn('kind', array_keys(\App\Support\EmailNotices::KINDS))
            ->middleware('throttle:6,1')->name('settings.emails.test');
        Route::get('/settings/backup', [\App\Http\Controllers\BackupController::class, 'index'])->name('settings.backup');
        Route::post('/settings/backup', [\App\Http\Controllers\BackupController::class, 'run'])->middleware('throttle:6,1')->name('settings.backup.run');
        Route::get('/settings/drive', [\App\Http\Controllers\DriveController::class, 'edit'])->name('settings.drive');
        Route::post('/settings/drive/connect', [\App\Http\Controllers\DriveController::class, 'connect'])->name('settings.drive.connect');
        Route::get('/settings/drive/callback', [\App\Http\Controllers\DriveController::class, 'callback'])->name('settings.drive.callback');
        Route::post('/settings/drive/server-files', [\App\Http\Controllers\DriveController::class, 'sendServerFiles'])->middleware('throttle:12,1')->name('settings.drive.server');
        Route::post('/settings/drive/glide', [\App\Http\Controllers\DriveController::class, 'moveGlide'])->name('settings.drive.glide');
        Route::post('/settings/drive/glide/retry', [\App\Http\Controllers\DriveController::class, 'retryGlide'])->name('settings.drive.glide.retry');
        Route::post('/settings/drive/disconnect', [\App\Http\Controllers\DriveController::class, 'disconnect'])->name('settings.drive.disconnect');
        Route::get('/team/{any?}', [AccessController::class, 'team'])->where('any', '.*')->name('team');
    });
});
