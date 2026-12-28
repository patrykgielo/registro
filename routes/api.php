<?php

use App\Http\Controllers\Api\EventTrackingController;
use App\Http\Controllers\Api\ServiceAreaController;
use App\Http\Controllers\ServiceAreaWaitlistController;
use App\Http\Middleware\RequireTenant;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Rate limits: Local/staging = relaxed, Production = strict
$isProduction = app()->environment('production');

// Service Area Validation (throttled)
// ResolveTenant + RequireTenant: these are same-origin fetch() calls from pages
// already loaded on the tenant subdomain (serviceAreaMap.js uses relative URLs),
// so Host-header-based resolution works transparently. Without this, the query
// was completely unscoped — see VULN-003 gap #2.
Route::middleware([ResolveTenant::class, RequireTenant::class, $isProduction ? 'throttle:10,1,service-area-validate' : 'throttle:100,1,service-area-validate'])->group(function () {
    Route::post('/service-area/validate', [ServiceAreaController::class, 'validateLocation'])
        ->name('api.service-area.validate');
});

// Service Areas for Map Display (throttled)
Route::middleware([ResolveTenant::class, RequireTenant::class, $isProduction ? 'throttle:30,1,service-area-map' : 'throttle:300,1,service-area-map'])->group(function () {
    Route::get('/service-area/areas', [ServiceAreaController::class, 'getServiceAreas'])
        ->name('api.service-area.areas');
});

// Waitlist Submission (strict rate limiting)
// ResolveTenant + RequireTenant: the entry is owned by the tenant whose page the visitor
// is on (BelongsToOrganization stamps organization_id from it) and the "outside the area?"
// check must run against THAT tenant's areas only. Same-origin fetch() from the tenant
// subdomain, like the two routes above.
Route::middleware([ResolveTenant::class, RequireTenant::class, $isProduction ? 'throttle:3,1,service-area-waitlist' : 'throttle:30,1,service-area-waitlist'])->group(function () {
    Route::post('/service-area/waitlist', [ServiceAreaWaitlistController::class, 'store'])
        ->name('api.service-area.waitlist');
});

// Frontend event tracking (guest + authenticated, tenant-scoped)
// ResolveTenant must run BEFORE throttle:analytics so the per-tenant bucket key is available.
Route::middleware([\App\Http\Middleware\ResolveTenant::class, 'throttle:analytics'])->group(function () {
    Route::post('/track', [EventTrackingController::class, 'store'])
        ->name('api.analytics.track');
});
