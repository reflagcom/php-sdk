# Reflag Laravel example

A tiny Laravel app that uses the SDK from this repository, the PHP counterpart of the .NET minimal API example.

## Run

```bash
cd examples/laravel-app
composer install
cp .env.example .env
php artisan key:generate
php artisan serve
```

Open <http://localhost:8000>. With no secret key, the app starts in **offline-demo** mode: there is no network I/O, `demo-flag` is on and `new-dashboard` is off, set by `REFLAG_FLAGS_ENABLED` and `REFLAG_FLAGS_DISABLED` in `.env`.

## Run against Reflag

```dotenv
REFLAG_SECRET_KEY=your-secret-key
REFLAG_OFFLINE=false
```

Definitions are cached in the app's cache store (`file` here). They are refreshed after responses once they are older than a minute. To pick up changes within seconds, also run:

```bash
php artisan reflag:listen
```

## Try it

The context comes from query parameters in standard PHP array syntax, because this demo has no signed-in users. In a real app you omit the context, and Reflag uses the authenticated user.

```bash
curl http://localhost:8000/api
curl 'http://localhost:8000/flags/demo-flag'
curl 'http://localhost:8000/flags/new-dashboard?user[id]=user-123&company[id]=acme&company[plan]=enterprise'
curl 'http://localhost:8000/config/model?company[id]=acme'
curl 'http://localhost:8000/bootstrap?user[id]=user-123&user[name]=Ada&company[id]=acme'
curl -X POST -H 'Content-Type: application/json' -d '{"format":"csv"}' \
  'http://localhost:8000/track/report-exported?user[id]=user-123'
```

| Route | Shows |
| --- | --- |
| `/` | Blade `@flag`/`@elseflag`, a multivariate `getFlag` default, and `@reflagBootstrap` |
| `/flags/{key}` | `Reflag::bind($context)->getFlag($key)` |
| `/config/{key}` | `getFlag($key, null)`: any JSON value of a multivariate flag |
| `/bootstrap` | `getFlagsForBootstrap($context)` for browser SDKs (client-visible flags only) |
| `/track/{event}` | `track($event, $attributes)` |

In offline mode, `/config/model` returns `null` and `/bootstrap` has no flags, because there are no definitions.

## Test

```bash
vendor/bin/phpunit
```

`tests/Feature/ExampleTest.php` uses `Reflag::fake()` to set flag values and to assert on flag checks and tracked events. It makes no network calls.

## Files

- `routes/web.php`: every Reflag call the app makes.
- `resources/views/welcome.blade.php`: the Blade directives.
- `routes/console.php`: optional scheduling of `reflag:refresh` and `reflag:flush`.
- `.env.example`: the Reflag environment variables.
