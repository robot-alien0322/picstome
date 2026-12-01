<?php

use Illuminate\Support\Facades\Route;

// Print store (Eugene fork)
Route::livewire('/settings/prints', 'pages::settings.prints')->name('settings.prints')->middleware(['auth', 'verified']);
