<?php

use Illuminate\Support\Facades\Route;
use Modules\DeviceSubscriptions\Http\Controllers\AppDownloadController;
use Modules\DeviceSubscriptions\Http\Controllers\AppRemoteConfigController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceAdminController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceCatalogController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceNotificationController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceShopController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceStatementAdminController;
use Modules\DeviceSubscriptions\Http\Controllers\DeviceStatementController;
use Modules\DeviceSubscriptions\Http\Controllers\PlanController;
use Modules\DeviceSubscriptions\Http\Controllers\Sync\BootstrapDownloadController;
use Modules\DeviceSubscriptions\Http\Controllers\Sync\SyncChangeController;
use Modules\DeviceSubscriptions\Http\Controllers\Sync\SyncEnrollmentController;
use Modules\DeviceSubscriptions\Http\Middleware\RejectRevokedSeat;

/*
 * DeviceSubscriptions routes (ADR 0010).
 *
 * Three groups:
 *  1. Legacy compatibility shim — unversioned /api/*, exact legacy contract, so the
 *     already-shipped app works the moment the Drive-JSON base URL is repointed.
 *     Device self-service is public (the app sends no token); the two admin
 *     endpoints are moved behind auth:sanctum (the ADR 0010 security fix). This
 *     group is the documented, time-boxed exception to §7's /api/v1 rule and is
 *     retired once a new app version adopts the versioned API below.
 *  2. Versioned device API — /api/v1/device/*, auth:product (ADR 0004), for the
 *     next app release. Same controllers, same response shapes, just authenticated.
 *  3. Versioned staff API — /api/v1/device-subscriptions, auth:sanctum, platform
 *     envelope, for the dashboard.
 */

// 1. Legacy shim ------------------------------------------------------------------

/*
 * The shim's endpoints, registered under two prefixes from one definition so the
 * surfaces cannot drift apart:
 *
 *  - /api/*        — the shared surface every shipped build points at today.
 *  - /api/{app}/*  — the same contract namespaced per app (Phase D). getPlans is
 *                    the only device endpoint with no app_name in the body, so the
 *                    slug is what lets one backend serve different plans per app.
 *                    An app moves onto it by editing its remote-config base URL:
 *                    no store release, and reverting is the same one-value edit.
 */
$legacyEndpoints = function (): void {
    // Public device self-service (shipped app, no auth).
    Route::post('create_device', [DeviceController::class, 'createDevice']);
    Route::post('check_device', [DeviceController::class, 'checkDevice']);
    Route::post('update_my_data', [DeviceController::class, 'updateMyData']);
    Route::post('add_review', [DeviceController::class, 'addReview']);
    Route::get('getPlans', [PlanController::class, 'index']);
    Route::get('app-download', [AppDownloadController::class, 'index']);

    // Admin — public in legacy, now staff-only (activateDevice/getDevice).
    // test_send_notifications is intentionally NOT ported (see the sweep command).
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('activateDevice', [DeviceAdminController::class, 'activate']);
        Route::get('getDevice', [DeviceAdminController::class, 'index']);
    });
};

Route::prefix('api')->group($legacyEndpoints);

/*
 * `app` excludes any version segment (v1, and any future v2…). Nothing under
 * /api/v1 ends in one of the literal segments above, so no route is shadowed today
 * — but this group is registered before most modules' /api/v1 routes, and the guard
 * keeps a future `/api/v1/<one of those names>` from silently resolving here.
 *
 * Note the pattern is embedded mid-regex by the route compiler, so `$` would anchor
 * to the end of the whole URI rather than this segment: the exclusion has to be a
 * prefix rule, not an anchored one.
 */
Route::prefix('api/{app}')
    ->where(['app' => '(?!v\d)[a-z][a-z0-9_-]*'])
    ->group($legacyEndpoints);

/*
 * The startup remote-config, registered only under the namespaced prefix — it is
 * per-app by definition, and the un-namespaced surface carries nothing that could
 * identify which app is asking.
 *
 * Not part of $legacyEndpoints for that reason, and because it is new: no shipped
 * build calls `/api/remote-config`, so there is no compatibility to preserve.
 */
Route::get('api/{app}/remote-config', AppRemoteConfigController::class)
    ->where(['app' => '(?!v\d)[a-z][a-z0-9_-]*'])
    ->name('api.device.remote-config');

/*
 * Public read-only statement links (ADR 0013). Create/revoke are device calls in the
 * namespaced shim style (the device names itself by app_name + device_id); the read
 * is the public endpoint evotech-web renders. New, so namespaced-only like
 * remote-config — no shipped build calls an un-namespaced variant.
 */
Route::prefix('api/{app}')
    ->where(['app' => '(?!v\d)[a-z][a-z0-9_-]*'])
    ->middleware('throttle:statement-create')
    ->group(function (): void {
        Route::post('statements', [DeviceStatementController::class, 'store'])
            ->name('api.device.statements.store');
        Route::delete('statements/{token}', [DeviceStatementController::class, 'destroy'])
            ->name('api.device.statements.destroy');
    });

Route::get('api/v1/statements/{token}', [DeviceStatementController::class, 'show'])
    ->middleware('throttle:statement-read')
    ->name('api.v1.statements.show');

// 2. Versioned device API (auth:product) ------------------------------------------
Route::prefix('api/v1/device')
    ->name('api.v1.device.')
    ->middleware(['auth:product', 'throttle:product'])
    ->group(function (): void {
        Route::post('register', [DeviceController::class, 'createDevice'])->name('register');
        Route::post('check', [DeviceController::class, 'checkDevice'])->name('check');
        Route::post('profile', [DeviceController::class, 'updateMyData'])->name('profile');
        Route::post('review', [DeviceController::class, 'addReview'])->name('review');
        Route::get('plans', [PlanController::class, 'index'])->name('plans');
    });

// 3. Versioned staff API (auth:sanctum) -------------------------------------------
Route::prefix('api/v1')
    ->name('api.v1.')
    ->middleware('auth:sanctum')
    ->group(function (): void {
        Route::get('device-subscriptions', [DeviceAdminController::class, 'indexV1'])
            ->name('device-subscriptions.index');
        Route::get('device-subscriptions/plans', [DeviceAdminController::class, 'plansV1'])
            ->name('device-subscriptions.plans');
        Route::post('device-subscriptions/{deviceSubscription}/activate', [DeviceAdminController::class, 'activateV1'])
            ->name('device-subscriptions.activate');
        Route::post('device-subscriptions/{deviceSubscription}/decline', [DeviceAdminController::class, 'declineV1'])
            ->name('device-subscriptions.decline');
        Route::delete('device-subscriptions/{deviceSubscription}', [DeviceAdminController::class, 'destroyV1'])
            ->name('device-subscriptions.destroy');

        // The shop behind a device (ADR 0011, 5c): a recovery code for a main phone
        // that lost its shop, and the only number such a code may be sent to.
        Route::post('device-subscriptions/{deviceSubscription}/recovery-code', [DeviceShopController::class, 'createRecoveryCode'])
            ->name('device-subscriptions.recovery-code.store');
        Route::patch('device-subscriptions/{deviceSubscription}/shop-phone', [DeviceShopController::class, 'updatePhone'])
            ->name('device-subscriptions.shop-phone.update');

        // Shared statement links (ADR 0013): what a device has shared, and stopping one.
        Route::get('device-subscriptions/{deviceSubscription}/statements', [DeviceStatementAdminController::class, 'index'])
            ->name('device-subscriptions.statements.index');
        Route::delete('device-statements/{deviceStatement}', [DeviceStatementAdminController::class, 'destroy'])
            ->name('device-statements.destroy');

        /*
         * Catalog editor. Note these sit alongside `device-subscriptions/plans`,
         * which is a different thing and stays: that one serves the legacy-shaped
         * list the activate dialog picks from, matching exactly what the device
         * sees. These are the admin views — disabled plans included, writable.
         */
        Route::get('device-apps', [DeviceCatalogController::class, 'apps'])
            ->name('device-apps.index');
        Route::patch('device-apps/{deviceApp}', [DeviceCatalogController::class, 'updateApp'])
            ->name('device-apps.update');

        Route::get('device-plans', [DeviceCatalogController::class, 'plans'])
            ->name('device-plans.index');
        Route::post('device-plans', [DeviceCatalogController::class, 'storePlan'])
            ->name('device-plans.store');
        Route::patch('device-plans/{devicePlan}', [DeviceCatalogController::class, 'updatePlan'])
            ->name('device-plans.update');
        Route::delete('device-plans/{devicePlan}', [DeviceCatalogController::class, 'destroyPlan'])
            ->name('device-plans.destroy');

        /*
         * Custom notifications — offers, updates, announcements. Two-step by
         * design: `test` sends to one device (the operator's phone) before
         * `broadcast` sends to an app's audience; `index` is the sent history.
         */
        Route::get('device-notifications', [DeviceNotificationController::class, 'index'])
            ->name('device-notifications.index');
        Route::post('device-notifications/test', [DeviceNotificationController::class, 'test'])
            ->name('device-notifications.test');
        Route::post('device-notifications/broadcast', [DeviceNotificationController::class, 'broadcast'])
            ->name('device-notifications.broadcast');
    });

// 4. Multi-device sync API (auth:device-sync, ADR 0011) ---------------------------
/*
 * One subscription = one business owning N devices. Every route here is scoped to
 * the authenticated seat's business (isolation is the feature's paramount property),
 * with two deliberate exceptions:
 *
 *  - `enroll` is public: a joining device has no seat yet and proves itself with the
 *    single-use join token in its body.
 *  - the bootstrap download is credential-less but `signed`: the short-lived
 *    signature minted for the enrolling device IS the authorization (ADR 0008 style).
 *
 * All additive — no legacy shim route changes, so Fawateer 1.0.1 is untouched.
 */
Route::prefix('api/v1/sync')
    ->name('api.v1.sync.')
    ->group(function (): void {
        // Public owner-onboarding: a licensed device stands up its sync business
        // and gets its owner seat token (authenticated by its licensing identity,
        // it has no seat yet). The head of the enrollment chain. A device that already
        // is a main phone must prove it, with its token or a recovery code (5c).
        Route::post('business', [SyncEnrollmentController::class, 'establish'])
            ->middleware('throttle:sync')
            ->name('business.establish');

        // Public joiner entry point (throttled per IP).
        Route::post('enroll', [SyncEnrollmentController::class, 'enroll'])
            ->middleware('throttle:sync')
            ->name('enroll');

        // Signed, credential-less bootstrap snapshot delivery.
        Route::get('bootstrap/{joinToken}', BootstrapDownloadController::class)
            ->middleware('signed')
            ->name('bootstrap');

        // Everything else: per-device seat auth + per-seat rate limit. A removed phone
        // is told so (DEVICE_REVOKED) before the guard answers a plain 401.
        Route::middleware([RejectRevokedSeat::class, 'auth:device-sync', 'throttle:sync'])->group(function (): void {
            // Owner-only seat administration (enforced in the controller).
            Route::post('join-tokens', [SyncEnrollmentController::class, 'mintJoinToken'])
                ->name('join-tokens.mint');
            Route::post('join-tokens/{joinToken}/bootstrap', [SyncEnrollmentController::class, 'attachBootstrap'])
                ->name('join-tokens.bootstrap');
            Route::get('devices', [SyncEnrollmentController::class, 'devices'])
                ->name('devices.index');
            // The calling phone's own seat, for any role. It must stay above
            // `devices/{seat}`, which would read "me" as a seat id and answer 404.
            Route::patch('devices/me', [SyncEnrollmentController::class, 'updateOwnDevice'])
                ->name('devices.me');
            Route::patch('devices/{seat}', [SyncEnrollmentController::class, 'renameDevice'])
                ->name('devices.rename');
            Route::delete('devices/{seat}', [SyncEnrollmentController::class, 'revokeDevice'])
                ->name('devices.revoke');

            // The change log — any authenticated device.
            Route::post('changes', [SyncChangeController::class, 'push'])
                ->name('changes.push');
            Route::get('changes', [SyncChangeController::class, 'pull'])
                ->name('changes.pull');
        });
    });
