<?php

use App\Http\Controllers\AuthController as Auth;
use App\Http\Controllers\BackOfficeController as Back;
use App\Http\Controllers\FolioController as Folio;
use App\Http\Controllers\OperationsController as Ops;
use App\Http\Controllers\PlatformController as Platform;
use App\Http\Controllers\PortalController as Portal;
use App\Http\Controllers\PosController as Pos;
use App\Http\Controllers\ProfileController as Profile;
use App\Http\Controllers\ReservationController as Res;
use App\Http\Controllers\ResourceController as Resource;
use App\Http\Controllers\SettingsController as Settings;
use App\Http\Controllers\SiteController as Site;
use Illuminate\Support\Facades\Route;

Route::get('/', [Auth::class, 'home'])->name('home');
Route::view('offline', 'site.offline');

// ---- Accounts ----
Route::middleware('guest')->group(function () {
    Route::get('login', [Auth::class, 'login'])->name('login');
    Route::post('login', [Auth::class, 'attempt'])->middleware('throttle:login');
    Route::get('two-step', [Auth::class, 'challenge'])->name('2fa');
    Route::post('two-step', [Auth::class, 'answer'])->middleware('throttle:login');
    Route::get('register', [Auth::class, 'register'])->name('register');
    Route::post('register', [Auth::class, 'store'])->middleware('throttle:10,60');
    Route::get('forgot-password', [Auth::class, 'forgot'])->name('password.request');
    Route::post('forgot-password', [Auth::class, 'sendReset'])->middleware('throttle:5,15')->name('password.email');
    Route::get('reset-password/{token}', [Auth::class, 'reset'])->name('password.reset');
    Route::post('reset-password', [Auth::class, 'saveReset'])->middleware('throttle:10,15')->name('password.update');
});
Route::get('invitation/{token}', [Auth::class, 'invitation'])->name('invitation');
Route::post('invitation/{token}', [Auth::class, 'accept'])->middleware('throttle:10,15');
Route::middleware('auth')->group(function () {
    Route::post('logout', [Auth::class, 'logout'])->name('logout');
    Route::view('no-access', 'auth.no-access')->name('no-access');
    Route::view('verify-email', 'auth.verify')->name('verification.notice');
    Route::get('verify-email/{id}/{hash}', [Auth::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('verify-email', [Auth::class, 'resend'])->middleware('throttle:6,1')->name('verification.send');
    Route::get('confirm-password', [Auth::class, 'confirm'])->name('password.confirm');
    Route::post('confirm-password', [Auth::class, 'saveConfirm'])->middleware('throttle:6,1');
});

// ---- Staff application ----
Route::prefix('app')->name('app.')->middleware(['auth', 'tenant'])->group(function () {
    Route::get('/', [Ops::class, 'dashboard'])->name('home');
    Route::post('dashboard', [Ops::class, 'saveDashboard'])->middleware('perm:dashboard.view')->name('dashboard.save');
    Route::get('pulse', [Ops::class, 'pulse'])->name('pulse');
    Route::post('switch', [Profile::class, 'switch'])->name('switch');
    Route::get('files/{path}', [Settings::class, 'file'])->where('path', '.*')->name('file');

    Route::controller(Profile::class)->prefix('profile')->group(function () {
        Route::get('/', 'show')->name('profile');
        Route::post('/', 'update')->name('profile.update');
        Route::post('password', 'password')->name('profile.password');
        Route::post('two-step', 'twoFactor')->name('profile.2fa');
        Route::post('sessions', 'sessions')->name('profile.sessions');
        Route::post('tokens', 'token')->middleware('password.confirm')->name('profile.token');
        Route::delete('tokens/{id}', 'revokeToken')->name('profile.token.revoke');
        Route::post('leave', 'leave')->name('profile.leave');
    });

    Route::controller(Res::class)->group(function () {
        Route::middleware('perm:reservations.view')->group(function () {
            Route::get('rack', 'rack')->name('rack');
            Route::get('reservations', 'index')->name('reservations');
            Route::get('reservations/{reservation}', 'show')->whereNumber('reservation')->name('reservations.show');
        });
        Route::middleware('perm:reservations.manage')->group(function () {
            Route::get('reservations/new', 'create')->name('reservations.create');
            Route::get('reservations/quote', 'quote')->name('reservations.quote');
            Route::post('reservations', 'store')->name('reservations.store');
            Route::post('reservations/{reservation}/{action}', 'act')->name('reservations.act');
            Route::post('lines/{line}/assign', 'assign')->name('lines.assign');
            Route::post('lines/{line}/move', 'move')->name('lines.move');
        });
        Route::post('blocks', 'block')->middleware('perm:rooms.manage')->name('blocks');
        Route::delete('blocks/{block}', 'unblock')->middleware('perm:rooms.manage')->name('blocks.release');
        Route::get('desk', 'desk')->middleware('perm:frontdesk.view')->name('desk');
        Route::post('lines/{line}/check-in', 'checkIn')->middleware('perm:frontdesk.manage')->name('checkin');
        Route::post('stays/{stay}/{action}', 'stay')->middleware('perm:frontdesk.manage')->name('stays.act');
    });

    Route::controller(Folio::class)->group(function () {
        Route::middleware('perm:frontdesk.manage')->group(function () {
            Route::post('folios/{folio}/charge', 'charge')->name('folios.charge');
            Route::post('folios/{folio}/close', 'close')->name('folios.close');
            Route::post('folios/{folio}/redeem', 'redeem')->name('folios.redeem');
            Route::post('folio-lines/{line}/reverse', 'reverse')->name('folios.reverse');
        });
        Route::middleware('perm:payments.manage')->group(function () {
            Route::post('folios/{folio}/pay', 'pay')->name('folios.pay');
            Route::post('folios/{folio}/request', 'request')->name('folios.request');
            Route::post('intents/{intent}/check', 'check')->name('intents.check');
        });
        Route::get('payments', 'payments')->middleware('perm:payments.view')->name('payments');
        Route::get('payments/{payment}/receipt', 'receipt')->middleware('perm:payments.view')->name('payments.receipt');
        Route::post('payments/{payment}/refund', 'refund')->middleware('perm:refunds.manage')->name('payments.refund');
        Route::post('refunds/{refund}', 'decideRefund')->middleware(['perm:refunds.approve', 'password.confirm'])->name('refunds.decide');
        Route::get('invoices', 'invoices')->middleware('perm:invoices.view')->name('invoices');
        Route::get('invoices/{invoice}/pdf', 'pdf')->middleware('perm:invoices.view')->name('invoices.pdf');
        Route::post('folios/{folio}/invoice', 'invoice')->middleware('perm:invoices.manage')->name('folios.invoice');
        Route::post('invoices/{invoice}/fiscal', 'retryFiscal')->middleware('perm:invoices.manage')->name('invoices.fiscal');
        Route::post('invoices/{invoice}/credit', 'credit')->middleware('perm:invoices.reverse')->name('invoices.credit');
    });

    Route::controller(Ops::class)->group(function () {
        Route::get('housekeeping', 'housekeeping')->middleware('perm:housekeeping.view')->name('housekeeping');
        Route::post('housekeeping', 'newTask')->middleware('perm:housekeeping.manage')->name('housekeeping.new');
        Route::post('housekeeping/{task}/{action}', 'task')->middleware('perm:housekeeping.manage')->name('housekeeping.act');
        Route::get('maintenance', 'maintenance')->middleware('perm:maintenance.view')->name('maintenance');
        Route::post('maintenance', 'report')->middleware('perm:maintenance.manage')->name('maintenance.report');
        Route::post('maintenance/{item}/{action}', 'work')->middleware('perm:maintenance.manage')->name('maintenance.act');
        Route::get('requests', 'requests')->middleware('perm:services.view')->name('requests');
        Route::post('requests/{item}', 'requestUpdate')->middleware('perm:services.manage')->name('requests.update');
        Route::get('guests/{guest}', 'guest')->middleware('perm:guests.view')->name('guests.show');
        Route::post('guests/{guest}/identity', 'identity')->middleware('perm:guests.identity')->name('guests.identity');
        Route::post('guests/{guest}/anonymize', 'anonymize')->middleware(['perm:guests.export', 'password.confirm'])->name('guests.anonymize');
        Route::post('guests/{guest}/points', 'points')->middleware('perm:loyalty.manage')->name('guests.points');
        Route::post('guests/{guest}/message', 'sendMessage')->middleware('perm:guests.manage')->name('guests.message');
        Route::get('feedback', 'feedback')->middleware('perm:guests.view')->name('feedback');
        Route::post('feedback/{item}', 'respond')->middleware('perm:guests.manage')->name('feedback.respond');
        Route::get('messages', 'messages')->middleware('perm:communication.view')->name('messages');
        Route::post('messages/{item}/retry', 'retryMessage')->middleware('perm:communication.manage')->name('messages.retry');
    });

    Route::controller(Pos::class)->middleware('feature:pos')->group(function () {
        Route::get('pos', 'terminal')->middleware('perm:pos.view')->name('pos');
        Route::get('kitchen', 'kitchen')->middleware('perm:pos.view')->name('kitchen');
        Route::post('pos', 'store')->middleware('perm:pos.manage')->name('pos.store');
        Route::post('orders/{order}/settle', 'settle')->middleware('perm:pos.manage')->name('orders.settle');
        Route::post('orders/{order}/status', 'status')->middleware('perm:pos.manage')->name('orders.status');
    });
    Route::post('shift', [Pos::class, 'shift'])->middleware('perm:payments.manage')->name('shift');

    Route::controller(Back::class)->group(function () {
        Route::middleware('feature:inventory')->group(function () {
            Route::get('stock', 'stock')->middleware('perm:inventory.view')->name('stock');
            Route::post('stock', 'move')->middleware('perm:inventory.manage')->name('stock.move');
            Route::get('purchasing', 'orders')->middleware('perm:procurement.view')->name('purchasing');
            Route::post('purchasing', 'order')->middleware('perm:procurement.manage')->name('purchasing.order');
            Route::post('purchasing/{order}/{action}', 'orderAct')->whereIn('action', ['approve', 'reject', 'receive'])->middleware('perm:procurement.manage')->name('purchasing.act');
            Route::post('bills', 'bill')->middleware('perm:procurement.manage')->name('bills');
            Route::post('bills/{bill}/pay', 'payBill')->middleware('perm:procurement.manage')->name('bills.pay');
        });
        Route::middleware('feature:accounting')->group(function () {
            Route::get('journal', 'journal')->middleware('perm:accounting.view')->name('journal');
            Route::post('journal', 'post')->middleware('perm:accounting.manage')->name('journal.post');
            Route::post('journal/{entry}/reverse', 'reverseEntry')->middleware('perm:accounting.reverse')->name('journal.reverse');
            Route::get('statements', 'statements')->middleware('perm:accounting.view')->name('statements');
            Route::post('periods', 'period')->middleware(['perm:accounting.approve', 'password.confirm'])->name('periods');
            Route::get('bank', 'bank')->middleware('perm:accounting.view')->name('bank');
            Route::post('bank/{account}/import', 'import')->middleware('perm:accounting.manage')->name('bank.import');
            Route::post('bank-lines/{line}/match', 'match')->middleware('perm:accounting.manage')->name('bank.match');
            Route::get('expenses', 'expenses')->middleware('perm:accounting.view')->name('expenses');
            Route::post('expenses', 'expense')->middleware('perm:accounting.manage')->name('expenses.store');
            Route::post('expenses/{expense}', 'decideExpense')->middleware('perm:accounting.approve')->name('expenses.decide');
        });
        Route::middleware('feature:payroll')->group(function () {
            Route::get('payroll', 'payroll')->middleware('perm:payroll.view')->name('payroll');
            Route::post('payroll', 'draft')->middleware('perm:payroll.manage')->name('payroll.draft');
            Route::get('payroll/{run}', 'run')->middleware('perm:payroll.view')->name('payroll.show');
            Route::post('payroll/{run}/approve', 'approveRun')->middleware(['perm:payroll.approve', 'password.confirm'])->name('payroll.approve');
            Route::post('payroll/{run}/pay', 'payRun')->middleware(['perm:payroll.approve', 'password.confirm'])->name('payroll.pay');
            Route::get('leave', 'leave')->middleware('perm:hr.view')->name('leave');
            Route::post('leave/{leave}', 'decideLeave')->middleware('perm:hr.approve')->name('leave.decide');
        });
        Route::get('payslips/{payslip}', 'payslip')->name('payslips');
    });

    Route::controller(Settings::class)->group(function () {
        Route::get('settings', 'company')->middleware('perm:settings.view')->name('settings');
        Route::post('settings', 'saveCompany')->middleware('perm:settings.manage')->name('settings.save');
        Route::get('users', 'users')->middleware('perm:users.view')->name('users');
        Route::post('users', 'addUser')->middleware('perm:users.manage')->name('users.add');
        Route::post('users/invite', 'invite')->middleware('perm:users.manage')->name('users.invite');
        Route::post('users/{member}', 'member')->middleware(['perm:users.manage', 'password.confirm'])->name('users.update');
        Route::post('roles/{role?}', 'role')->middleware(['perm:users.manage', 'password.confirm'])->name('roles');
        Route::get('integrations', 'integrations')->middleware(['perm:integrations.view', 'feature:integrations'])->name('integrations');
        Route::post('integrations/{provider}', 'saveIntegration')->middleware(['perm:integrations.manage', 'feature:integrations', 'password.confirm'])->name('integrations.save');
        Route::get('subscription', 'subscription')->middleware('perm:subscription.view')->name('subscription');
        Route::post('subscription', 'choosePlan')->middleware('perm:subscription.manage')->name('subscription.choose');
        Route::get('subscription/return/{reference}', 'subscriptionReturn')->name('subscription.return');
        Route::post('subscription/{invoice}/pay', 'paySubscription')->middleware('perm:subscription.manage')->name('subscription.pay');
        Route::get('support', 'support')->middleware('perm:support.view')->name('support');
        Route::post('support', 'ticket')->middleware('perm:support.manage')->name('support.store');
        Route::get('support/{ticket}', 'ticket')->middleware('perm:support.view')->name('support.show');
        Route::post('support/{ticket}', 'ticket')->middleware('perm:support.manage')->name('support.reply');
        Route::get('audit', 'audit')->middleware('perm:audit.view')->name('audit');
        Route::get('reports/{report?}', 'reports')->middleware('perm:reports.view')->name('reports');
        Route::post('reports/{report}/export', 'export')->middleware(['perm:reports.export', 'feature:exports'])->name('reports.export');
        Route::get('exports/{export}', 'download')->name('exports');
        Route::post('data-export', 'dataExport')->middleware('password.confirm')->name('data-export');
    });

    Route::controller(Resource::class)->group(function () {
        Route::get('room-codes', 'qrSheet')->middleware('feature:guest_portal')->name('qr');
        Route::post('room-codes/{room}', 'newQr')->middleware('perm:rooms.manage')->name('qr.new');
        Route::post('rate-rules/{rule}/decide', 'approveRate')->middleware('perm:rates.approve')->name('rates.decide');
        Route::get('list/{key}', 'index')->name('resource');
        Route::get('list/{key}/new', 'form')->name('resource.create');
        Route::post('list/{key}', 'save')->name('resource.store');
        Route::get('list/{key}/{id}', 'form')->whereNumber('id')->name('resource.edit');
        Route::put('list/{key}/{id}', 'save')->whereNumber('id')->name('resource.update');
        Route::delete('list/{key}/{id}', 'destroy')->whereNumber('id')->name('resource.delete');
    });
});

// ---- Public booking site ----
Route::controller(Site::class)->middleware('throttle:public')->group(function () {
    Route::get('language/{locale}', 'locale')->name('site.locale');
    Route::get('stay/{tenant}/{property}', 'show')->name('site.property');
    Route::get('widget/{tenant}/{property}', 'show')->name('site.widget');
    Route::post('stay/{tenant}/{property}', 'book')->name('site.book');
    Route::get('booking/{token}', 'booking')->name('site.booking');
    Route::post('booking/{token}/pay', 'pay')->name('site.pay');
    Route::post('booking/{token}/cancel', 'cancel')->name('site.cancel');
    Route::post('booking/{token}/review', 'review')->name('site.review');
    Route::get('pay/return/{reference}', 'payReturn')->name('pay.return');
    Route::get('media/{tenant}/room/{type}', 'photo')->name('site.photo')->withoutMiddleware('throttle:public');
    Route::get('media/{tenant}/logo', 'logo')->name('site.logo')->withoutMiddleware('throttle:public');
    Route::match(['get', 'post'], 'sandbox/pay/{reference}', 'sandbox')->name('sandbox.pay');
});
Route::post('webhooks/pay/{tenant}/{provider}', [Site::class, 'webhook'])->middleware('throttle:300,1')->name('webhooks.pay');
Route::post('webhooks/subscription/{provider}', [Site::class, 'platformWebhook'])->middleware('throttle:300,1')->name('webhooks.platform');

// ---- Guest room portal ----
Route::controller(Portal::class)->prefix('room/{qr}')->middleware('throttle:portal')->group(function () {
    Route::get('/', 'show')->name('portal');
    Route::post('enter', 'enter')->name('portal.enter');
    Route::post('request', 'request')->name('portal.request');
    Route::post('order', 'order')->name('portal.order');
    Route::post('feedback', 'feedback')->name('portal.feedback');
    Route::post('leave', 'leave')->name('portal.leave');
});

// ---- CodeSphere Africa console ----
Route::prefix('platform')->name('platform.')->group(function () {
    Route::middleware('guest:platform')->group(function () {
        Route::get('login', [Auth::class, 'login'])->name('login');
        Route::post('login', [Auth::class, 'attempt'])->middleware('throttle:login');
        Route::get('two-step', [Auth::class, 'challenge'])->name('2fa');
        Route::post('two-step', [Auth::class, 'answer'])->middleware('throttle:login');
    });
    Route::middleware('auth:platform')->group(function () {
        Route::post('logout', [Auth::class, 'logout'])->name('logout');
        Route::controller(Platform::class)->group(function () {
            Route::get('/', 'home')->name('home');
            Route::get('organizations', 'tenants')->name('tenants');
            Route::get('organizations/{tenant}', 'tenant')->name('tenant');
            Route::post('organizations/{tenant}/{action}', 'tenantAct')->name('tenant.act');
            Route::get('plans', 'plans')->name('plans');
            Route::post('plans/{plan?}', 'plan')->name('plan');
            Route::post('promos', 'promo')->name('promo');
            Route::get('tickets', 'tickets')->name('tickets');
            Route::get('tickets/{id}', 'ticket')->name('ticket');
            Route::post('tickets/{id}', 'ticket');
            Route::get('attachments/{message}', 'attachment')->name('attachment');
            Route::get('system', 'system')->name('system');
            Route::post('announcements', 'announce')->name('announce');
            Route::post('payroll-rules', 'rule')->name('rule');
            Route::post('gateways/{provider}', 'gateway')->name('gateway');
            Route::post('retry', 'retry')->name('retry');
            Route::get('profile', 'profile')->name('profile');
            Route::post('profile', 'twoFactor')->name('profile.2fa');
        });
    });
});
