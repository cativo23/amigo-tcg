<?php

use App\Http\Controllers\CollectionExportController;
use App\Http\Controllers\DeckSyncController;
use App\Http\Controllers\SalesExportController;
use App\Http\Middleware\StartSessionForMembers;
use App\Livewire\Admin\AddCollectionItem;
use App\Livewire\Admin\CollectionItems;
use App\Livewire\Admin\Import;
use App\Livewire\Admin\Sales;
use App\Livewire\Admin\SetGrid;
use App\Livewire\Admin\Sets as AdminSets;
use App\Livewire\Decks\Index as DecksIndex;
use App\Livewire\Decks\PrintSheet as DecksPrintSheet;
use App\Livewire\Decks\Show as DecksShow;
use App\Livewire\Gallery\Activity;
use App\Livewire\Gallery\CardShow;
use App\Livewire\Gallery\Index;
use App\Livewire\Gallery\Sets;
use App\Livewire\Gallery\Show;
use App\Livewire\Gallery\Wishlist;
use App\Livewire\Home;
use App\Livewire\Staff\InviteManager;
use App\Livewire\Staff\MemberManager;
use App\Livewire\Staff\OwnerStats;
use App\Livewire\Staff\PhotoReports;
use App\Livewire\Staff\PlatformSettings;
use App\Modules\Decks\Http\StandardIndexController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// The public pages a stranger only reads start a session just for a visitor who
// already holds a session or remember-me cookie (a member, or someone mid-form);
// an anonymous visit stores nothing and sets no cookie. These pages need no CSRF
// cookie either. A stranger's Livewire action from such a page carries no token
// and passes on the browser's Sec-Fetch-Site: same-origin header.
$publicRead = fn () => Route::withoutMiddleware([StartSession::class, PreventRequestForgery::class])
    ->middleware(StartSessionForMembers::class);

$publicRead()->get('/', Home::class)->name('home');

// Breeze's installer wired 'dashboard' as the post-login landing route
// name (see resources/views/livewire/pages/auth/login.blade.php's
// redirectIntended default). Rather than hunting down and changing that
// constant, the route keeps its name but now forwards to the real
// landing page below — one obvious place to change if the target moves.
Route::redirect('/dashboard', '/admin')
    ->middleware(['auth'])
    ->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

// Gated on the use-collection permission, not just auth — a
// platform-management-only admin (content admin, billing admin, when
// those exist) must not get a personal gallery just by being an admin.
// super-admin passes regardless via AppServiceProvider's Gate::before.
Route::middleware(['auth', 'verified', 'can:use-collection'])->group(function () {
    Route::get('/admin/add', AddCollectionItem::class)
        ->name('admin.collection.add');

    Route::get('/admin/import', Import::class)
        ->name('admin.collection.import');

    Route::get('/admin', CollectionItems::class)
        ->name('admin.collection.index');

    Route::get('/admin/sets', AdminSets::class)
        ->name('admin.sets.index');

    Route::get('/admin/sets/{setTcgdexId}', SetGrid::class)
        ->where('setTcgdexId', '[A-Za-z0-9.\-]+')
        ->name('admin.sets.show');

    Route::get('/admin/export', CollectionExportController::class)
        ->name('admin.collection.export');

    Route::get('/admin/sales', Sales::class)
        ->name('admin.sales.index');

    Route::get('/admin/sales/export', SalesExportController::class)
        ->name('admin.sales.export');
});

// Platform-management, not "my collection" — deliberately a separate
// top-level segment from /admin/* so the two concepts (managing the
// platform vs. managing your own gallery) never share a URL prefix.
Route::get('/staff/invites', InviteManager::class)
    ->middleware(['auth', 'verified', 'can:manage-invites'])
    ->name('staff.invites');

Route::get('/staff/settings', PlatformSettings::class)
    ->middleware(['auth', 'verified', 'can:manage-platform-settings'])
    ->name('staff.settings');

Route::get('/staff/stats', OwnerStats::class)
    ->middleware(['auth', 'verified', 'can:manage-platform-settings'])
    ->name('staff.stats');

Route::get('/staff/members', MemberManager::class)
    ->middleware(['auth', 'verified', 'can:manage-members'])
    ->name('staff.members');

Route::get('/staff/reports', PhotoReports::class)
    ->middleware(['auth', 'verified', 'can:manage-members'])
    ->name('staff.reports');

// Every auth.php route (login, register, forgot-password, the
// reset-password/{token} and verify-email/{id}/{hash} routes) MUST be
// registered before any /{username}/... route below. Since the gallery
// URL structure dropped its literal "gallery" middle segment,
// /{username}/{setTcgdexId} is now a bare two-segment dynamic/dynamic
// pattern with nothing anchoring it — it would otherwise match a URL
// like /reset-password/{token} just as well as auth.php's own route
// does, and whichever was registered first would win.
require __DIR__.'/auth.php';

// Static legal pages. Registered before the /{username} wildcard below,
// and both words are in User::reservedUsernames() so no account can
// shadow them.
$publicRead()->group(function () {
    Route::view('/privacy', 'legal.privacy')->name('privacy');
    Route::view('/terms', 'legal.terms')->name('terms');
});

// The Standard card index the deck builder and the server share: a static,
// cacheable file, so it starts no session and sets no cookie. Registered
// before the gallery routes below, or /{username}/{setTcgdexId} would read it
// as a collector "decks" with a set "index.json"; `decks` is also in
// User::reservedUsernames().
Route::get('/decks/index.json', StandardIndexController::class)
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('decks.index-file');

// The signed-in user's decks as JSON (account mode of the deck pages). Dotted
// paths, because a deck id can never contain a dot: no id can shadow them, and
// they sit before /{username}/{setTcgdexId}.
Route::middleware(['auth', 'verified', 'throttle:deck-sync'])->group(function () {
    Route::get('/decks/account.json', [DeckSyncController::class, 'index'])->name('decks.account.index');
    Route::post('/decks/sync.json', [DeckSyncController::class, 'sync'])->name('decks.account.sync');
    Route::put('/decks/{id}.json', [DeckSyncController::class, 'upsert'])
        ->where('id', '[A-Za-z0-9_-]{1,64}')->name('decks.account.upsert');
    Route::delete('/decks/{id}.json', [DeckSyncController::class, 'destroy'])
        ->where('id', '[A-Za-z0-9_-]{1,64}')->name('decks.account.destroy');
});

// The deck builder. Its pages are shells for the visitor's own decks,
// registered here for the same reason as the index file above:
// /{username}/{setTcgdexId} would otherwise read /decks/{id} as a collector
// "decks" with a set. The id pattern is the one the database enforces on a
// deck's client_id.
$publicRead()->group(function () {
    Route::get('/decks', DecksIndex::class)->name('decks.index');
    Route::get('/decks/{id}', DecksShow::class)
        ->where('id', '[A-Za-z0-9_-]{1,64}')
        ->name('decks.show');
    // The printable sheet. Three segments, so it must also come before the
    // collector card page /{username}/{setTcgdexId}/{localId}.
    Route::get('/decks/{id}/print', DecksPrintSheet::class)
        ->where('id', '[A-Za-z0-9_-]{1,64}')
        ->name('decks.print');
});

// Public gallery. The literal segments (sets, activity, movimientos) MUST
// be registered before the `{setTcgdexId}` wildcard or the wildcard eats
// them. tcgdex set ids are short alphanumerics ("me05", "swsh12pt5") so
// none of these words can collide with a real set.
$publicRead()->group(function () {
    Route::get('/{username}/sets', Sets::class)
        ->name('gallery.sets');

    Route::get('/{username}/activity', Activity::class)
        ->name('gallery.activity');

    // The screen shipped under its Spanish working title; the URL follows the
    // English UI now, and the old path keeps working for anyone who linked it.
    Route::get('/{username}/movimientos', fn (string $username) => redirect()->route('gallery.activity', ['username' => $username], 301))
        ->name('gallery.movimientos');

    Route::get('/{username}/wishlist', Wishlist::class)
        ->name('gallery.wishlist');

    // Old URL, before the gallery moved from /{username}/gallery to
    // /{username} — keeps working for anyone who linked it. Must also be
    // registered here, before the {setTcgdexId} wildcard below, or the
    // wildcard would eat "gallery" as a fake set id instead of ever
    // reaching this redirect.
    Route::get('/{username}/gallery', fn (string $username) => redirect()->route('gallery.index', ['username' => $username], 301));

    Route::get('/{username}/{setTcgdexId}', Show::class)
        ->name('gallery.show');

    Route::get('/{username}/{setTcgdexId}/{localId}', CardShow::class)
        ->name('gallery.card');

    // The collector's whole collection, at the shortest possible URL — the
    // one meant to actually get shared. Kept as the LAST route in the file,
    // after every literal top-level path above (admin, profile, dashboard,
    // and everything auth.php just registered), for the same single-segment
    // collision reason.
    Route::get('/{username}', Index::class)
        ->name('gallery.index');
});
