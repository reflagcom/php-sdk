# Laravel example

Snippets for a Laravel 12/13 app with `composer require reflag/sdk` and `REFLAG_SECRET_KEY` set.

- `DashboardController.php`: reads flags for the signed-in user and tracks an event.
- `dashboard.blade.php`: Blade directives and browser bootstrap.
- `DashboardTest.php`: a feature test that uses `Reflag::fake()`.
- `routes-console.php`: scheduling, and the Supervisor command for push updates.
