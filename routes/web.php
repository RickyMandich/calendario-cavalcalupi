<?php

use App\Http\Controllers\KeyBunchController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CalendarImportController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\IcsCalendarController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\SessionSwapController;
use App\Http\Controllers\TelegramLinkController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\UserController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    return redirect()->route('calendar.index');
});

// Public ICS feed endpoint
Route::get('/calendar/ics/{token}', IcsCalendarController::class)->name('calendar.ics');

// Bot Telegram: webhook chiamato da Telegram (protetto dal segreto nell'header, senza CSRF né sessione)
// e pagina pubblica del link di collegamento (l'ospite può accedere o registrarsi e poi torna qui).
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware([ValidateCsrfToken::class, StartSession::class, ShareErrorsFromSession::class])
    ->name('telegram.webhook');
Route::get('/telegram/link/{token}', [TelegramLinkController::class, 'show'])->name('telegram.link.show');

// Scelta della password da link email (reimpostazione e invito).
// Senza middleware `guest`: il link deve funzionare anche in un browser dove qualcuno è già collegato.
Route::get('/reset-password/{token}', [PasswordResetController::class, 'show'])->name('password.reset');
Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:6,1')->name('password.update');
Route::get('/invite/{token}', [PasswordResetController::class, 'showInvite'])->middleware('signed')->name('invite.show');
Route::post('/invite/{token}', [PasswordResetController::class, 'acceptInvite'])->middleware(['signed', 'throttle:6,1'])->name('invite.accept');

// Authentication routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.submit')->middleware('throttle:10,1');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.submit')->middleware('throttle:6,1');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->name('password.email')->middleware('throttle:6,1');
});

// Quick login: registrato SOLO in ambiente locale (account demo con password nota).
if (app()->environment('local')) {
    Route::middleware('guest')->get('/quick-login/{role}', [AuthController::class, 'quickLogin'])->name('quick.login');
}

Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

// Main Calendar Dashboard (pubblico, sola lettura)
Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
Route::get('/calendar/events', [CalendarController::class, 'events'])->name('calendar.events');
Route::get('/calendar/availability', [CalendarController::class, 'availability'])->name('calendar.availability');

Route::middleware('auth')->group(function () {
    // Verifica email (senza middleware `verified`: l'utente non verificato deve poter navigare)
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])
        ->middleware('throttle:6,1')->name('verification.send');

    // Profilo dell'utente loggato (senza `verified`: chi non ha confermato l'email può comunque correggerla)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'updateName'])->name('profile.update');
    Route::put('/profile/email', [ProfileController::class, 'updateEmail'])->middleware('throttle:6,1')->name('profile.email');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1')->name('profile.password');
    Route::post('/profile/ics-token', [ProfileController::class, 'regenerateIcsToken'])->middleware('throttle:6,1')->name('profile.ics-token');

    // Collegamento Telegram (senza `verified`: vale anche per chi si è appena registrato dal link del bot)
    Route::post('/telegram/link/{token}', [TelegramLinkController::class, 'confirm'])->middleware('throttle:10,1')->name('telegram.link.confirm');
    Route::post('/profile/telegram/link', [TelegramLinkController::class, 'start'])->middleware('throttle:6,1')->name('profile.telegram.link');
    Route::put('/profile/telegram/channel', [TelegramLinkController::class, 'updateChannel'])->name('profile.telegram.channel');
    Route::delete('/profile/telegram', [TelegramLinkController::class, 'destroy'])->name('profile.telegram.unlink');

    // Events Management
    Route::get('/events/create', [EventController::class, 'create'])->name('events.create');
    Route::post('/events', [EventController::class, 'store'])->name('events.store');
    Route::get('/events/{event}', [EventController::class, 'show'])->name('events.show');
    Route::get('/events/{event}/edit', [EventController::class, 'edit'])->name('events.edit');
    Route::put('/events/{event}', [EventController::class, 'update'])->name('events.update');
    Route::delete('/events/{event}', [EventController::class, 'destroy'])->name('events.destroy');

    // Richieste di scambio sessioni
    Route::get('/swap-requests', [SessionSwapController::class, 'index'])->name('swap-requests.index');
    Route::post('/events/{event}/swap-requests', [SessionSwapController::class, 'store'])->name('swap-requests.store');
    Route::delete('/swap-requests/{swapRequest}', [SessionSwapController::class, 'destroy'])->name('swap-requests.destroy');

    // Segnalazioni e richieste al CD (ogni utente loggato; l'autore vede le sue, il CD tutte)
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/create', [ReportController::class, 'create'])->name('reports.create');
    Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:10,1')->name('reports.store');
    Route::get('/reports/{report}', [ReportController::class, 'show'])->name('reports.show');
    Route::post('/reports/{report}/comments', [ReportController::class, 'storeComment'])->middleware('throttle:20,1')->name('reports.comments.store');
    Route::put('/reports/{report}/status', [ReportController::class, 'updateStatus'])->name('reports.status');

    // Mazzi di chiavi della sede (li vede ogni utente loggato; li gestisce il CD)
    Route::get('/key-bunches', [KeyBunchController::class, 'index'])->name('key-bunches.index');
    Route::post('/key-bunches', [KeyBunchController::class, 'store'])->name('key-bunches.store');
    Route::put('/key-bunches/{bunch}', [KeyBunchController::class, 'update'])->name('key-bunches.update');
    Route::delete('/key-bunches/{bunch}', [KeyBunchController::class, 'destroy'])->name('key-bunches.destroy');
    Route::post('/key-bunches/{bunch}/delegate', [KeyBunchController::class, 'delegate'])->name('key-bunches.delegate');
    Route::post('/key-bunches/{bunch}/return', [KeyBunchController::class, 'return'])->name('key-bunches.return');

    // Admin Group Management (CD & ADMIN)
    Route::prefix('admin')->name('admin.')->middleware('can:manage-groups')->group(function () {
        Route::get('/groups', [GroupController::class, 'index'])->name('groups.index');
        Route::post('/groups', [GroupController::class, 'store'])->name('groups.store');
        Route::put('/groups/{group}', [GroupController::class, 'update'])->name('groups.update');
        Route::post('/groups/{group}/users', [GroupController::class, 'assignUser'])->name('groups.users.assign');
        Route::delete('/groups/{group}/users/{user}', [GroupController::class, 'removeUser'])->name('groups.users.remove');
        Route::put('/groups/{group}/users/{user}/manager', [GroupController::class, 'setManager'])->name('groups.users.manager');
    });

    // Manage users (Admin & CD)
    Route::prefix('admin')->name('admin.')->middleware('can:manage-users')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->middleware('throttle:10,1')->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset'])
            ->middleware('throttle:6,1')->name('users.password-reset');
        Route::post('/users/{user}/ics-token', [UserController::class, 'regenerateIcsToken'])->name('users.ics-token');
        Route::delete('/users/{user}/telegram', [UserController::class, 'unlinkTelegram'])->name('users.telegram.unlink');
        Route::put('/users/{user}/role', [UserController::class, 'updateRole'])->name('users.role');
        Route::put('/users/{user}/verified', [UserController::class, 'setVerified'])->name('users.verified');
        Route::post('/users/{user}/verification-notification', [UserController::class, 'resendVerification'])
            ->middleware('throttle:6,1')->name('users.verification');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });

    // Manage rooms (Admin & CD)
    Route::prefix('admin')->name('admin.')->middleware('can:manage-rooms')->group(function () {
        Route::get('/rooms', [RoomController::class, 'index'])->name('rooms.index');
        Route::post('/rooms', [RoomController::class, 'store'])->name('rooms.store');
        Route::put('/rooms/{room}', [RoomController::class, 'update'])->name('rooms.update');
        Route::delete('/rooms/{room}', [RoomController::class, 'destroy'])->name('rooms.destroy');
    });

    // Importazione calendario dal foglio Excel mensile, solo .xlsx/.xls (Admin & CD)
    Route::prefix('admin/import/calendar')->name('admin.import.')->middleware('can:import-calendar')->group(function () {
        Route::get('/', [CalendarImportController::class, 'create'])->name('create');
        Route::post('/', [CalendarImportController::class, 'store'])->name('store');
        Route::post('/confirm', [CalendarImportController::class, 'confirm'])->name('confirm');
        Route::delete('/', [CalendarImportController::class, 'cancel'])->name('cancel');
    });
});
