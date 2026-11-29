<?php

use App\Http\Controllers\Api\WordPressToolsController;
use Illuminate\Support\Facades\Route;

// The WordPress tools (docs/wordpress.md). Each change is a job that runs WP-CLI in the container
// of the website.
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::post('websites/{websiteId}/wordpress/plugins', [WordPressToolsController::class, 'install'])->defaults('kind', 'plugin')->middleware('throttle:30,1,post-wordpress-plugins');
    Route::patch('websites/{websiteId}/wordpress/plugins/{name}', [WordPressToolsController::class, 'update'])->defaults('kind', 'plugin')->middleware('throttle:30,1,patch-wordpress-plugins');
    Route::delete('websites/{websiteId}/wordpress/plugins/{name}', [WordPressToolsController::class, 'destroy'])->defaults('kind', 'plugin')->middleware('throttle:30,1,delete-wordpress-plugins');
    Route::post('websites/{websiteId}/wordpress/sign-in', [WordPressToolsController::class, 'signIn'])->middleware('throttle:20,1,post-wordpress-sign-in');
    Route::post('websites/{websiteId}/wordpress/themes', [WordPressToolsController::class, 'install'])->defaults('kind', 'theme')->middleware('throttle:30,1,post-wordpress-themes');
    Route::patch('websites/{websiteId}/wordpress/themes/{name}', [WordPressToolsController::class, 'update'])->defaults('kind', 'theme')->middleware('throttle:30,1,patch-wordpress-themes');
    Route::delete('websites/{websiteId}/wordpress/themes/{name}', [WordPressToolsController::class, 'destroy'])->defaults('kind', 'theme')->middleware('throttle:30,1,delete-wordpress-themes');
    Route::get('websites/{websiteId}/wordpress/users', [WordPressToolsController::class, 'users']);
    Route::post('websites/{websiteId}/wordpress/users/{userId}/password', [WordPressToolsController::class, 'password'])->whereNumber('userId')->middleware('throttle:10,1,post-wordpress-user-password');
});
