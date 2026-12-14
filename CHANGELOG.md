# Changelog

## [0.2.1](https://github.com/reflagcom/php-sdk/compare/v0.2.0...v0.2.1) (2026-12-14)


### Bug Fixes

* default the push URL to Reflag's and drop the channels parameter ([#8](https://github.com/reflagcom/php-sdk/issues/8)) ([0a3954f](https://github.com/reflagcom/php-sdk/commit/0a3954f6abac0e3b63cb5ccb6a16a67665808366))


### Miscellaneous Chores

* disable npm install scripts in interop test packages ([#10](https://github.com/reflagcom/php-sdk/issues/10)) ([17e5011](https://github.com/reflagcom/php-sdk/commit/17e5011aea416d576cbc6deae578cd1dedfaa3a2))

## [0.2.0](https://github.com/reflagcom/php-sdk/compare/v0.1.0...v0.2.0) (2026-12-03)


### Features

* log flag updates from the listener; pass exceptions in PSR-3 context ([#5](https://github.com/reflagcom/php-sdk/issues/5)) ([c8e1723](https://github.com/reflagcom/php-sdk/commit/c8e1723329d5ca1dca61f9cf384496f99dde0589))


### Miscellaneous Chores

* stop pinning the release version ([#7](https://github.com/reflagcom/php-sdk/issues/7)) ([68320da](https://github.com/reflagcom/php-sdk/commit/68320da8f9fe077bb7ff94607c2d79db3aade182))

## [0.1.0](https://github.com/reflagcom/php-sdk/compare/v0.1.0...v0.1.0) (2026-12-03)


### ⚠ BREAKING CHANGES

* remove event tracking for now
* make getFlag the only flag read method

### Features

* initial PHP and Laravel SDK ([5ece588](https://github.com/reflagcom/php-sdk/commit/5ece588c06ea0b27c14df5c50ecd30477ea2ca8c))
* **laravel:** route middleware, facade test assertions; README for Laravel users ([#2](https://github.com/reflagcom/php-sdk/issues/2)) ([335d30d](https://github.com/reflagcom/php-sdk/commit/335d30d2a376a26264a06a70c2e302106cfa1ee8))
* make getFlag the only flag read method ([475106d](https://github.com/reflagcom/php-sdk/commit/475106d2592f7f68af928d1d8d66f9cec2debaed))
* remove event tracking for now ([a619b37](https://github.com/reflagcom/php-sdk/commit/a619b370019a05cc76432151333fac5f14ef255a))


### Bug Fixes

* align push listener logging with the .NET SDK ([b6a788f](https://github.com/reflagcom/php-sdk/commit/b6a788f6497b71dc1fe7db209e9bad545ad6f151))
* issues from a code review of src/ ([43ea465](https://github.com/reflagcom/php-sdk/commit/43ea46593a9d34fe79be52fb3dacc5857f575d75))
* keep push listener connected on TLS read timeouts ([b2585ba](https://github.com/reflagcom/php-sdk/commit/b2585baa31de2d028666ccc78ff6227836f7a935))
* match the reference evaluator on whitespace, line terminators and final sigma ([cfc710b](https://github.com/reflagcom/php-sdk/commit/cfc710b677cda6bdbcd5f7876907ddb7c2ac403c))
* prevent stale fallback snapshot writes ([#1](https://github.com/reflagcom/php-sdk/issues/1)) ([d23ef04](https://github.com/reflagcom/php-sdk/commit/d23ef04b6184ea6725a900ecf088f650165d55fa))
* REFLAG_FLAGS_* are base overrides; fakes ignore them ([3dfeae8](https://github.com/reflagcom/php-sdk/commit/3dfeae87bc075934c1c9b456d77107a19efe354d))


### Miscellaneous Chores

* ignore example PHPUnit cache ([689f84f](https://github.com/reflagcom/php-sdk/commit/689f84f6876f12596401c2461aa8ebe300895b2f))
* release the first version as 0.1.0 ([#3](https://github.com/reflagcom/php-sdk/issues/3)) ([864b8ae](https://github.com/reflagcom/php-sdk/commit/864b8ae9406fddc678874d4b7a9411c63db42dca))
