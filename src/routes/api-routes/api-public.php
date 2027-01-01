<?php

// Public unrestricted API

use App\Http\Controllers\Api\v3\AccountApiController;
use App\Http\Controllers\Api\v3\AccountFeedApiController;
use App\Http\Controllers\Api\v3\BookApiController;
use App\Http\Controllers\Api\v3\EntryApiController;
use App\Http\Controllers\Api\v3\InflectionApiController;
use App\Http\Controllers\Api\v3\LexicalEntryApiController;
use App\Http\Controllers\Api\v3\PasskeyApiController;
use App\Http\Controllers\Api\v3\SenseApiController;
use App\Http\Controllers\Api\v3\SentenceApiController;
use App\Http\Controllers\Api\v3\SpeechApiController;
use App\Http\Controllers\Api\v3\UtilityApiController;
use App\Http\Controllers\Api\v3\WordListApiController;
use Illuminate\Support\Facades\Route;

Route::group([
    'prefix' => API_PATH,
], function () {

    // Documented at /developers: keep public/openapi.json in step
    Route::get('entries', [EntryApiController::class, 'index'])
        ->middleware('throttle:entry-searches')
        ->name('api.entries');
    Route::get('entries/{id}', [EntryApiController::class, 'show'])
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC])
        ->middleware('throttle:entries')
        ->name('api.entries.show');

    Route::get('book/group', [BookApiController::class, 'getGroups'])
        ->name('api.book.groups');
    Route::get('book/languages', [BookApiController::class, 'getLanguages'])
        ->name('api.book.languages');
    Route::get('book/translate/{glossId}', [BookApiController::class, 'get'])
        ->where(['glossId' => REGULAR_EXPRESSION_NUMERIC])
        ->middleware('throttle:entries')
        ->name('api.book.gloss');
    Route::get('book/translate/version/{id}', [BookApiController::class, 'getFromVersion'])
        ->middleware('throttle:entries')
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC]);
    Route::post('book/entities/{groupId}/{entityId?}', [BookApiController::class, 'entities'])
        ->where([
            'groupId' => REGULAR_EXPRESSION_NUMERIC,
            'entityId' => REGULAR_EXPRESSION_NUMERIC,
        ])
        ->middleware('throttle:entries')
        ->name('api.book.entities');
    Route::post('book/find', [BookApiController::class, 'find'])
        ->middleware('throttle:60,1')
        ->name('api.book.find');

    Route::get('sense/find', [SenseApiController::class, 'find'])
        ->middleware('throttle:60,1')
        ->name('api.sense.find');

    Route::get('speech/{id?}', [SpeechApiController::class, 'index'])
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC]);

    Route::get('inflection/{id?}', [InflectionApiController::class, 'index'])
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC]);
    Route::get('inflection/auto/{lexicalEntryId}', [InflectionApiController::class, 'getAutoInflections'])
        ->where(['lexicalEntryId' => REGULAR_EXPRESSION_NUMERIC]);

    Route::get('lexical-entry/{id}', [LexicalEntryApiController::class, 'get'])
        ->middleware('throttle:entries')
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC]);
    Route::post('lexical-entry/suggest', [LexicalEntryApiController::class, 'suggest']);

    Route::resource('sentence', SentenceApiController::class, ['only' => [
        'show',
    ]]);

    // A word list flagged `is_public` is readable without an account. The controller rejects a
    // private list belonging to somebody else.
    Route::get('word-lists/{id}', [WordListApiController::class, 'show'])
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC])
        ->name('api.word-lists.show');

    Route::get('account/{id}/avatar', [AccountApiController::class, 'getAvatar'])
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC]);
    Route::post('account/find', [AccountApiController::class, 'findAccount']);
    Route::get('account/{id}/feed', [AccountFeedApiController::class, 'getFeed'])
        ->where(['id' => REGULAR_EXPRESSION_NUMERIC]);
});

// Public crawler-gated API
Route::group([
    'prefix' => API_PATH,
    'middleware' => 'reject.crawlers',
], function () {

    // Passkey authentication (public - no auth required)
    Route::post('passkey/login/challenge', [PasskeyApiController::class, 'generateAuthenticationChallenge'])
        ->middleware('throttle:6,1')
        ->name('api.passkey.login-challenge');
    Route::post('passkey/login/verify', [PasskeyApiController::class, 'verifyAuthenticationResponse'])
        ->middleware('throttle:3,1')
        ->name('api.passkey.login-verify');

    Route::post('utility/markdown', [UtilityApiController::class, 'parseMarkdown']);
    Route::post('utility/error', [UtilityApiController::class, 'logError'])
        ->middleware('throttle:10,1');
    Route::post('utility/missing-word', [UtilityApiController::class, 'reportMissingWord'])
        ->middleware('throttle:5,1');
});
