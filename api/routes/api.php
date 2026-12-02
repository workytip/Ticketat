<?php

use App\Http\Controllers\Api\V1\Admin\AdminController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BadgeController;
use App\Http\Controllers\Api\V1\CheckInController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\EventInvitationController;
use App\Http\Controllers\Api\V1\EventPaymentController;
use App\Http\Controllers\Api\V1\EventRegistrationController;
use App\Http\Controllers\Api\V1\EventSeatController;
use App\Http\Controllers\Api\V1\FakeGatewayController;
use App\Http\Controllers\Api\V1\GatePassController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\OrganizationMemberController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PublicEventController;
use App\Http\Controllers\Api\V1\RegistrationController;
use App\Http\Controllers\Api\V1\ScannerDeviceController;
use App\Http\Controllers\Api\V1\SeatController;
use App\Http\Controllers\Api\V1\SocialAuthController;
use App\Http\Controllers\Api\V1\TicketTypeController;
use App\Http\Controllers\Api\V1\VenueController;
use App\Http\Middleware\AuthenticateScannerDevice;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;

/*
| API routes, served under /api. The version is part of the URL; a new
| version is added only for breaking changes (docs/api/conventions.md).
|
| throttle:auth = 5 attempts per minute per email + IP (AppServiceProvider).
| {provider} is bound to the SocialProvider enum, so unknown providers 404.
| `organization` middleware (ResolveOrganization): non-members get 404 and the
| organization becomes spatie's current team for permission checks.
*/
// OAuth2 token endpoint (Passport) for third-party clients such as scanner devices:
// POST /api/oauth/token  grant_type=client_credentials, client_id, client_secret, scope=badges:scan
Route::post('oauth/token', [AccessTokenController::class, 'issueToken'])
    ->middleware('throttle:oauth')->name('passport.token');

Route::prefix('v1')->name('v1.')->group(function () {
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:auth')->name('register');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth')->name('login');

        Route::get('{provider}/redirect', [SocialAuthController::class, 'redirect'])->name('social.redirect');
        Route::post('{provider}/callback', [SocialAuthController::class, 'callback'])->middleware('throttle:auth')->name('social.callback');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('me', [AuthController::class, 'me'])->name('me');
            Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        });
    });

    // Public pages: no token needed
    Route::get('events', [PublicEventController::class, 'index'])->name('public.events.index');
    Route::get('events/{slug}', [PublicEventController::class, 'show'])->name('public.events.show');

    // Registration: signing in is optional (a Bearer token links it to the account)
    Route::post('events/{slug}/registrations', [RegistrationController::class, 'store'])
        ->middleware('throttle:registrations')->name('registrations.store');
    Route::get('registrations/{reference}', [RegistrationController::class, 'show'])->name('registrations.show');
    Route::post('registrations/{reference}/cancel', [RegistrationController::class, 'cancel'])->name('registrations.cancel');
    Route::post('registrations/{reference}/checkout', [PaymentController::class, 'checkout'])
        ->middleware('throttle:registrations')->name('registrations.checkout');
    Route::get('registrations/{reference}/payments', [PaymentController::class, 'index'])->name('registrations.payments');
    Route::get('registrations/{reference}/badges', [BadgeController::class, 'index'])->name('registrations.badges');
    Route::get('badges/public-key', [BadgeController::class, 'publicKey'])->name('badges.public-key');
    Route::get('gate-passes/public-key', [GatePassController::class, 'publicKey'])->name('gate-passes.public-key');
    Route::get('registrations/{reference}/seats', [SeatController::class, 'show'])->name('registrations.seats.show');
    Route::put('registrations/{reference}/seats', [SeatController::class, 'update'])
        ->middleware('throttle:registrations')->name('registrations.seats.update');

    // Scanner devices: Passport client credentials token with the badges:scan scope
    Route::prefix('device')->middleware([AuthenticateScannerDevice::class, 'throttle:devices'])->name('device.')->group(function () {
        Route::get('/', [DeviceController::class, 'show'])->name('show');
        Route::post('gate-pass', [DeviceController::class, 'gatePass'])->name('gate-pass');
    });

    // Payment providers call this; authenticity comes from the signature, not a token
    Route::post('webhooks/{gateway}', [PaymentController::class, 'webhook'])->name('webhooks.payments');

    // Fake payment provider (local development and tests only)
    if (config('egypt-payments.gateways.fake.enabled')) {
        Route::prefix('fake-gateway/{reference}')->name('fake-gateway.')->group(function () {
            Route::get('/', [FakeGatewayController::class, 'show'])->name('show');
            Route::post('pay', [FakeGatewayController::class, 'pay'])->name('pay');
            Route::post('fail', [FakeGatewayController::class, 'fail'])->name('fail');
        });
    }

    // Invitation link: the token is the credential (signing in is optional)
    Route::middleware('throttle:registrations')->group(function () {
        Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
        Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])->name('invitations.accept');
        Route::post('invitations/{token}/decline', [InvitationController::class, 'decline'])->name('invitations.decline');
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me/registrations', [RegistrationController::class, 'mine'])->name('me.registrations');

        Route::get('organizations', [OrganizationController::class, 'index'])->name('organizations.index');
        Route::post('organizations', [OrganizationController::class, 'store'])->name('organizations.store');

        // Platform admins only (EnsurePlatformAdmin: anyone else gets 404). Read-only, across
        // every organization: docs/api/admin.md
        Route::prefix('admin')->middleware('admin')->name('admin.')->group(function () {
            Route::get('overview', [AdminController::class, 'overview'])->name('overview');
            Route::get('organizations', [AdminController::class, 'organizations'])->name('organizations');
            Route::get('users', [AdminController::class, 'users'])->name('users');
            Route::get('events', [AdminController::class, 'events'])->name('events');
            Route::get('payments', [AdminController::class, 'payments'])->name('payments');
        });

        Route::prefix('organizations/{organization}')->middleware('organization')->name('organizations.')->group(function () {
            Route::get('/', [OrganizationController::class, 'show'])->name('show');
            Route::patch('/', [OrganizationController::class, 'update'])->name('update');

            Route::get('members', [OrganizationMemberController::class, 'index'])->name('members.index');
            Route::post('members', [OrganizationMemberController::class, 'store'])->name('members.store');
            Route::patch('members/{member}', [OrganizationMemberController::class, 'update'])->name('members.update');
            Route::delete('members/{member}', [OrganizationMemberController::class, 'destroy'])->name('members.destroy');

            Route::get('scanner-devices', [ScannerDeviceController::class, 'index'])->name('scanner-devices.index');
            Route::post('scanner-devices', [ScannerDeviceController::class, 'store'])->name('scanner-devices.store');
            Route::delete('scanner-devices/{device}', [ScannerDeviceController::class, 'destroy'])->name('scanner-devices.destroy');

            Route::apiResource('venues', VenueController::class);

            Route::apiResource('events', EventController::class);
            Route::post('events/{event}/publish', [EventController::class, 'publish'])->name('events.publish');
            Route::apiResource('events.ticket-types', TicketTypeController::class)
                ->except('show')
                ->parameters(['ticket-types' => 'ticketType'])
                ->scoped();

            Route::scopeBindings()->group(function () {
                Route::get('events/{event}/registrations', [EventRegistrationController::class, 'index'])->name('events.registrations.index');
                Route::post('events/{event}/registrations/{registration}/approve', [EventRegistrationController::class, 'approve'])->name('events.registrations.approve');
                Route::post('events/{event}/registrations/{registration}/reject', [EventRegistrationController::class, 'reject'])->name('events.registrations.reject');
                Route::post('events/{event}/registrations/{registration}/refund', [EventRegistrationController::class, 'refund'])->name('events.registrations.refund');

                Route::get('events/{event}/check-ins', [CheckInController::class, 'index'])->name('events.check-ins.index');
                Route::post('events/{event}/gate-pass', [GatePassController::class, 'store'])->name('events.gate-pass');

                Route::get('events/{event}/payments', [EventPaymentController::class, 'index'])->name('events.payments');

                Route::get('events/{event}/seat-map', [EventSeatController::class, 'show'])->name('events.seat-map');
                Route::put('events/{event}/seat-assignments', [EventSeatController::class, 'update'])->name('events.seat-assignments');

                Route::get('events/{event}/invitations', [EventInvitationController::class, 'index'])->name('events.invitations.index');
                Route::post('events/{event}/invitations', [EventInvitationController::class, 'store'])->name('events.invitations.store');
                Route::post('events/{event}/invitations/{invitation}/resend', [EventInvitationController::class, 'resend'])->name('events.invitations.resend');
                Route::post('events/{event}/invitations/{invitation}/revoke', [EventInvitationController::class, 'revoke'])->name('events.invitations.revoke');
            });
        });
    });
});
