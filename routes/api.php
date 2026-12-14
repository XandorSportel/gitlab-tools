<?php

use App\Http\Controllers\DiscordPlanningController;
use App\Http\Middleware\AuthenticateDiscordBot;
use App\Http\Middleware\AuthenticateMcpToken;
use App\Mcp\Servers\GitLabToolsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('mcp', GitLabToolsServer::class)
    ->middleware(['throttle:120,1', AuthenticateMcpToken::class, 'throttle:60,1,mcp-user'])
    ->name('api.mcp');

Route::get('v1/issues/lookup', [DiscordPlanningController::class, 'lookup'])
    ->middleware('throttle:30,1')->name('api.issues.lookup');

Route::prefix('v1/discord')->name('api.discord.')->middleware(AuthenticateDiscordBot::class)->group(function () {
    Route::get('issues', [DiscordPlanningController::class, 'index'])->name('issues.index');
    Route::get('issues/{number}', [DiscordPlanningController::class, 'show'])->whereNumber('number')->name('issues.show');
    Route::post('issues/{number}/tasks', [DiscordPlanningController::class, 'store'])->whereNumber('number')->name('tasks.store');
    Route::delete('issues/{number}/tasks/{task}', [DiscordPlanningController::class, 'destroy'])->whereNumber(['number', 'task'])->name('tasks.destroy');
    Route::patch('issues/{number}/tasks', [DiscordPlanningController::class, 'complete'])->whereNumber('number')->name('tasks.complete');
});
