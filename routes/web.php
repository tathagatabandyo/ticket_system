<?php

use Illuminate\Support\Facades\Route;

Route::get('/rag-studio', fn () => view('rag.studio'))->name('rag.studio');

Route::get('/', function () {
    return view('welcome');
});
