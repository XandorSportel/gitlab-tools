<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\PlanningTagController;
use App\Http\Controllers\Admin\PlanningTaskTemplateController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BurndownController;
use App\Http\Controllers\DiscordAccountController;
use App\Http\Controllers\McpConnectionController;
use App\Http\Controllers\PlanningBoardController;
use App\Http\Controllers\PlanningController;
use App\Services\AdminAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:registration')->name('register.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/', [BurndownController::class, 'index'])->name('burndown.index');
    Route::get('/retrospective', [BurndownController::class, 'retrospective'])->name('retrospective.index');
    Route::get('/chart/{milestone}', [BurndownController::class, 'show'])->whereNumber('milestone')->name('burndown.show');
    Route::prefix('planning')->name('planning.')->middleware('can:view planning')->group(function () {
        Route::get('/', [PlanningBoardController::class, 'index'])->name('index');
        Route::get('/tasks', [PlanningController::class, 'index'])->name('tasks.index');
        Route::get('/tasks/create', [PlanningController::class, 'create'])
            ->can('create planning tasks')->name('tasks.create');
        Route::post('/tasks', [PlanningController::class, 'store'])
            ->can('create planning tasks')->name('tasks.store');
        Route::get('/issues/{issue}/tasks/create', [PlanningController::class, 'create'])
            ->whereNumber('issue')->can('create planning tasks')->name('create');
        Route::post('/issues/{issue}/tasks', [PlanningController::class, 'store'])
            ->whereNumber('issue')->can('create planning tasks')->name('store');
        Route::post('/issues/{issue}/tasks/templates', [PlanningController::class, 'storeTemplates'])
            ->whereNumber('issue')->can('create planning tasks')->name('templates.store');
        Route::patch('/issues/{issue}/merge-request', [PlanningBoardController::class, 'updateMergeRequest'])
            ->whereNumber('issue')->can('edit planning tasks')->name('merge-request.update');
        Route::patch('/issues/{issue}/tags', [PlanningBoardController::class, 'updateTags'])
            ->whereNumber('issue')->can('manage planning tags')->name('tags.update');
        Route::get('/{task}/edit', [PlanningController::class, 'edit'])->whereNumber('task')->can('edit planning tasks')->name('edit');
        Route::patch('/{task}', [PlanningController::class, 'update'])->whereNumber('task')->can('edit planning tasks')->name('update');
        Route::patch('/{task}/completion', [PlanningController::class, 'updateCompletion'])
            ->whereNumber('task')->can('edit planning tasks')->name('completion.update');
        Route::delete('/{task}', [PlanningController::class, 'destroy'])->whereNumber('task')->can('delete planning tasks')->name('destroy');
    });
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('/', function (): RedirectResponse {
            foreach (AdminAccess::Pages as $page => $adminPage) {
                if (auth()->user()->can($adminPage['permission'])) {
                    return redirect()->route('admin.'.$page.'.index');
                }
            }

            abort(403);
        })->name('index');

        Route::middleware('can:admin users')->group(function () {
            Route::resource('users', UserController::class)->except('show');
            Route::patch('/users/{user}/access', [UserController::class, 'updateAccess'])
                ->can('admin permissions')->name('users.access');
        });

        Route::resource('roles', RoleController::class)->except('show')->middleware('can:admin roles');
        Route::resource('permissions', PermissionController::class)->only(['index', 'store', 'update', 'destroy'])
            ->middleware('can:admin permissions');
        Route::resource('tags', PlanningTagController::class)->only(['index', 'store', 'update', 'destroy'])
            ->middleware('can:admin planning tags');
        Route::resource('task-templates', PlanningTaskTemplateController::class)->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['task-templates' => 'template'])->middleware('can:admin planning task templates');
    });
    Route::get('/profile', [AccountController::class, 'profile'])->name('profile');
    Route::patch('/profile', [AccountController::class, 'updateProfile'])->name('profile.update');
    Route::put('/profile/password', [AccountController::class, 'updatePassword'])->name('profile.password');
    Route::post('/profile/discord', [DiscordAccountController::class, 'connect'])->name('profile.discord.connect');
    Route::get('/profile/discord/callback', [DiscordAccountController::class, 'callback'])->name('profile.discord.callback');
    Route::delete('/profile/discord', [DiscordAccountController::class, 'disconnect'])->name('profile.discord.disconnect');
    Route::get('/settings', [AccountController::class, 'settings'])->name('settings');
    Route::get('/settings/mcp', [McpConnectionController::class, 'show'])->name('settings.mcp.show');
    Route::post('/settings/mcp', [McpConnectionController::class, 'store'])
        ->middleware('throttle:6,1')->name('settings.mcp.store');
    Route::delete('/settings/mcp', [McpConnectionController::class, 'destroy'])->name('settings.mcp.destroy');
    Route::patch('/settings/planning', [AccountController::class, 'updatePlanningSettings'])
        ->can('view planning')->name('settings.planning.update');
    Route::patch('/settings/burndown', [AccountController::class, 'updateBurndownSettings'])->name('settings.burndown.update');
    Route::delete('/settings/burndown', [AccountController::class, 'resetBurndownSettings'])->name('settings.burndown.reset');
});
