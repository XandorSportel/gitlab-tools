<?php

use App\Http\Controllers\DiscordPlanningController;
use App\Http\Middleware\AuthenticateDiscordBot;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/discord')->name('api.discord.')->middleware(AuthenticateDiscordBot::class)->group(function () {
    Route::get('issues', [DiscordPlanningController::class, 'index'])->name('issues.index');
    Route::get('issues/{number}', [DiscordPlanningController::class, 'show'])->whereNumber('number')->name('issues.show');
    Route::patch('issues/{number}/tasks', [DiscordPlanningController::class, 'complete'])->whereNumber('number')->name('tasks.complete');
});
