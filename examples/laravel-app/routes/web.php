<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Reflag\Laravel\Facades\Reflag;

/*
 * Without a signed-in user, this demo takes the context from the query string:
 *   ?user[id]=user-123&user[plan]=pro&company[id]=acme&company[tier]=gold&other[region]=eu
 * In a real app, omit the context and Reflag uses the signed-in user.
 */
$context = static fn (Request $request): array => array_filter([
    'user' => ['id' => 'demo-user', ...(array) $request->query('user', [])],
    'company' => (array) $request->query('company', []),
    'other' => (array) $request->query('other', []),
]);

Route::get('/', fn (Request $request) => view('welcome', ['context' => $context($request)]));

Route::get('/api', fn () => [
    'message' => 'Reflag PHP SDK Laravel example',
    'mode' => Reflag::isOffline() ? 'offline-demo' : 'live',
    'status' => Reflag::status()->name,
    'flagStateVersion' => Reflag::flagStateVersion(),
    'tryUrls' => [
        '/',
        '/flags/demo-flag',
        '/flags/new-dashboard?user[id]=user-123&company[id]=acme',
        '/flags/new-dashboard?user[id]=user-123&company[id]=acme&company[plan]=enterprise',
        '/config/model?company[id]=acme',
        '/bootstrap?user[id]=user-123&user[name]=Ada&company[id]=acme',
    ],
]);

Route::get('/flags/{key}', function (Request $request, string $key) use ($context) {
    $reflag = Reflag::bind($context($request));

    return ['key' => $key, 'enabled' => $reflag->getFlag($key), 'context' => $context($request)];
});

// Multivariate flags hold any JSON value.
Route::get('/config/{key}', function (Request $request, string $key) use ($context) {
    return ['key' => $key, 'value' => Reflag::bind($context($request))->getFlag($key, null)];
});

Route::get('/bootstrap', fn (Request $request) => Reflag::getFlagsForBootstrap($context($request)));

Route::post('/track/{event}', function (Request $request, string $event) use ($context) {
    Reflag::bind($context($request))->track($event, $request->json()->all() ?: null);

    return response()->noContent();
});
