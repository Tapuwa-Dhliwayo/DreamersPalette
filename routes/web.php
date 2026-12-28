<?php

use App\Http\Controllers\Content\DiscoveryController;
use App\Http\Controllers\Studio\AtlasFoundationController;
use App\Http\Controllers\Studio\AtlasMapController;
use App\Http\Controllers\Studio\DownloadCompileController;
use App\Http\Controllers\Studio\DraftMapImageController;
use App\Http\Controllers\Studio\ExportDraftController;
use App\Http\Controllers\Studio\MapFoundationImageController;
use App\Http\Controllers\Studio\MapImageController;
use App\Http\Controllers\Studio\MapPreviewController;
use App\Http\Middleware\PreventAuthenticationCaching;
use App\Livewire\Studio\Account\ExternalAccess;
use App\Livewire\Studio\Account\Profile;
use App\Livewire\Studio\Account\Security;
use App\Livewire\Studio\AssistantConnections;
use App\Livewire\Studio\Incidents;
use App\Livewire\Studio\Manuscripts\Compile;
use App\Livewire\Studio\Manuscripts\Details;
use App\Livewire\Studio\Manuscripts\Editorial;
use App\Livewire\Studio\Manuscripts\Index;
use App\Livewire\Studio\Manuscripts\Publishing;
use App\Livewire\Studio\Manuscripts\RestoreDraft;
use App\Livewire\Studio\Manuscripts\ReviewAccess;
use App\Livewire\Studio\Manuscripts\Workspace;
use App\Livewire\Studio\Worlds\Activity;
use App\Livewire\Studio\Worlds\Calendars;
use App\Livewire\Studio\Worlds\Development;
use App\Livewire\Studio\Worlds\Home;
use App\Livewire\Studio\Worlds\Maps;
use App\Livewire\Studio\Worlds\Reasoning;
use App\Livewire\Studio\Worlds\Sandbox;
use App\Livewire\Studio\Worlds\Thinking;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;

Route::middleware(PreventAuthenticationCaching::class)->group(__DIR__.'/auth.php');

Route::get('/account', Profile::class)->middleware([PreventAuthenticationCaching::class, 'auth:web', 'auth.session', 'verified', 'can:account.view'])->name('account.profile');
Route::get('/account/security', Security::class)->middleware([PreventAuthenticationCaching::class, 'auth:web', 'auth.session', 'verified', 'can:account.security.manage'])->name('account.security');
Route::get('/account/connections', ExternalAccess::class)->middleware([PreventAuthenticationCaching::class, 'auth:web', 'auth.session', 'verified', 'can:account.view', 'can:account.external-access'])->name('account.connections');

Route::prefix('studio')->name('studio.')->middleware([PreventAuthenticationCaching::class, 'auth:web', 'auth.session', 'verified', 'can:dashboard.access'])->group(function (): void {
    Route::get('/', Index::class)->middleware('can:manuscripts.view')->name('index');
    Route::get('/reviews', App\Livewire\Studio\Reviews\Index::class)->middleware('can:reviews.view')->name('reviews');
    Route::get('/reviews/{grant}', App\Livewire\Studio\Reviews\Workspace::class)->whereNumber('grant')->middleware('can:reviews.view')->name('review');
    Route::get('/incidents', Incidents::class)->middleware('can:incidents.manage')->name('incidents');
    Route::get('/assistant-connections', AssistantConnections::class)->middleware(PermissionMiddleware::class.':worlds.update|poems.update|manuscripts.update')->name('assistant-connections');
    Route::get('/worlds/{world}/sandbox', Sandbox::class)->whereNumber('world')->middleware('can:worlds.update')->name('world.sandbox');
    Route::get('/worlds', App\Livewire\Studio\Worlds\Index::class)->middleware('can:worlds.view')->name('worlds');
    Route::get('/worlds/{world}/calendars', Calendars::class)->whereNumber('world')->middleware('can:worlds.view')->name('world.calendars');
    Route::get('/worlds/{world}/maps', Maps::class)->whereNumber('world')->middleware('can:worlds.view')->name('world.maps');
    Route::get('/worlds/{world}/maps/{map}/atlas', [AtlasMapController::class, 'show'])->whereNumber(['world', 'map'])->middleware('can:worlds.update')->name('world.map.atlas');
    Route::post('/worlds/{world}/maps/{map}/atlas', [AtlasMapController::class, 'save'])->whereNumber(['world', 'map'])->middleware('can:worlds.update')->name('world.map.atlas.save');
    Route::get('/worlds/{world}/maps/{map}/image', MapImageController::class)->whereNumber(['world', 'map'])->middleware('can:worlds.view')->name('world.map.image');
    Route::get('/worlds/{world}/maps/{map}/foundations/{manifest}', [AtlasFoundationController::class, 'manifest'])->whereNumber(['world', 'map'])->where('manifest', '[0-9a-f]{64}')->middleware('can:worlds.view')->name('world.map.foundation');
    Route::get('/worlds/{world}/maps/{map}/foundations/{manifest}/blobs', [AtlasFoundationController::class, 'blobs'])->whereNumber(['world', 'map'])->where('manifest', '[0-9a-f]{64}')->middleware('can:worlds.view')->name('world.map.foundation.blobs');
    Route::get('/worlds/{world}/maps/{map}/foundations/{manifest}/{realm}', MapFoundationImageController::class)->whereNumber(['world', 'map'])->where(['manifest' => '[0-9a-f]{64}', 'realm' => '[a-z][a-z0-9-]{0,39}'])->middleware('can:worlds.view')->name('world.map.foundation-image');
    Route::get('/worlds/{world}/maps/{map}/previews/{preview}', MapPreviewController::class)->whereNumber(['world', 'map', 'preview'])->middleware('can:worlds.view')->name('world.map.preview');
    Route::get('/worlds/{world}/reasoning', Reasoning::class)->whereNumber('world')->middleware('can:worlds.view')->name('world.reasoning');
    Route::get('/worlds/{world}/thinking', Thinking::class)->whereNumber('world')->middleware('can:worlds.view')->name('world.thinking');
    Route::get('/worlds/{world}/develop', Development::class)->whereNumber('world')->middleware('can:worlds.view')->name('world.develop');
    Route::get('/worlds/{world}/magic', App\Livewire\Studio\Worlds\Workspace::class)->whereNumber('world')->middleware('can:worlds.view')->name('world.magic');
    Route::get('/worlds/{world}/activity', Activity::class)->withTrashed()->whereNumber('world')->middleware('can:worlds.view')->name('world.activity');
    Route::get('/worlds/{world}', Home::class)->whereNumber('world')->middleware('can:worlds.view')->name('world');
    Route::get('/manuscripts/{manuscript}/review-access', ReviewAccess::class)->middleware('can:manuscripts.view')->whereNumber('manuscript')->name('manuscript.review-access');
    Route::get('/manuscripts/{manuscript}/publishing', Publishing::class)->middleware('can:manuscripts.view')->whereNumber('manuscript')->name('manuscript.publishing');
    Route::get('/manuscripts/{manuscript}/drafts/{draft}/maps/{map}/image', DraftMapImageController::class)->middleware('can:manuscripts.view')->whereNumber(['manuscript', 'draft', 'map'])->name('draft.map.image');
    Route::get('/manuscripts/{manuscript}/editorial', Editorial::class)->middleware('can:manuscripts.update')->whereNumber('manuscript')->name('manuscript.editorial');
    Route::get('/manuscripts/{manuscript}/details', Details::class)->middleware('can:manuscripts.view')->whereNumber('manuscript')->name('manuscript.details');
    Route::get('/manuscripts/{manuscript}/drafts/{draft}/restore', RestoreDraft::class)->middleware('can:manuscripts.view')->whereNumber(['manuscript', 'draft'])->name('draft.restore');
    Route::get('/manuscripts/{manuscript}/compile', Compile::class)->middleware('can:manuscripts.view')->whereNumber('manuscript')->name('compile');
    Route::get('/manuscripts/{manuscript}/compiles/{compile}/download', DownloadCompileController::class)->middleware(['can:manuscripts.view', 'signed'])->whereNumber(['manuscript', 'compile'])->name('compile.download');
    Route::get('/manuscripts/{manuscript}', Workspace::class)->middleware('can:manuscripts.view')->whereNumber('manuscript')->name('manuscript');
    Route::get('/manuscripts/{manuscript}/drafts/{draft}/export', ExportDraftController::class)
        ->middleware('can:manuscripts.view')->whereNumber(['manuscript', 'draft'])->name('draft.export');
});

Route::middleware([PreventAuthenticationCaching::class, 'auth:web', 'auth.session', 'verified', 'can:dashboard.access'])->group(function (): void {
    Route::view('/dashboard', 'app');
    foreach (['collections', 'poems', 'books', 'chapters'] as $resource) {
        Route::view('/dashboard/'.$resource, 'app')->middleware('can:'.$resource.'.view');
        Route::view('/dashboard/'.$resource.'/new', 'app')->middleware('can:'.$resource.'.create');
        Route::view('/dashboard/'.$resource.'/{id}/edit', 'app')->whereNumber('id')->middleware('can:'.$resource.'.update');
    }
    Route::view('/dashboard/poems/{id}/analysis', 'app')->whereNumber('id')->middleware('can:poems.update');
    Route::view('/dashboard/trash', 'app')->middleware('can:trash.view');
});
// Account settings live in the studio shell; keep the earlier publishing URL working.
Route::redirect('/dashboard/security', '/account/security');
Route::view('/preview/collections/{slug}', 'app')->middleware(['auth:web', 'auth.session', 'verified', 'can:collections.preview']);

Route::get('/sitemap.xml', [DiscoveryController::class, 'sitemap']);
Route::get('/', [DiscoveryController::class, 'index']);
Route::get('/{section}', [DiscoveryController::class, 'index'])->whereIn('section', ['collections', 'books']);
Route::get('/{section}/{slug}', [DiscoveryController::class, 'show'])->whereIn('section', ['collections', 'poems', 'books']);
Route::get('/books/{slug}/chapter/{number}', [DiscoveryController::class, 'chapter'])->whereNumber('number');

// Reserved server paths must never turn into a successful SPA response by accident.
Route::view('/{path?}', 'app')
    ->where('path', '^(?!api(?:/|$)|oauth(?:/|$)|mcp(?:/|$)|\.well-known(?:/|$)|studio(?:/|$)|livewire(?:[-/]|$)|sanctum(?:/|$)|up(?:/|$)|dashboard(?:/|$)|preview(?:/|$)|user(?:/|$)|passkeys(?:/|$)|login(?:/|$)|logout(?:/|$)|register(?:/|$)|forgot-password(?:/|$)|reset-password(?:/|$)|two-factor-challenge(?:/|$)|email(?:/|$)|verify-email(?:/|$)).*');
