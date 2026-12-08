---
name: frontline-api-for-laravel
description: >
  Install, configure, and apply the Frontline API for Laravel package in a Laravel
  application.
license: MIT
metadata:
  author: pushery
---

# Frontline API for Laravel

Use this skill when a Laravel application installs or integrates the
`pushery/frontline-api-for-laravel` package. The full reference is at
<https://docs.pushery.com/frontline-api-for-laravel/>.

## Primary Goal

Apply the package's public API in the smallest correct way for the consuming
application.

## Workflow

### 1. Install

```bash
composer require pushery/frontline-api-for-laravel
```

The service provider is registered automatically through package discovery.

### 2. Configure

Publish the configuration file:

```bash
php artisan vendor:publish --tag="frontline-api-config"
```

Every option in `config/frontline-api.php` is documented inline.

The other publish tags:

| Tag | Publishes |
|---|---|
| `frontline-api-lang` | the translations, to override them in the application |
| `frontline-api-migrations` | the migrations, in the steps below |
| `frontline-api` | every group at once, the migrations included |

The migrations run from the package with `php artisan migrate`, and the package keeps
registering them after they are published. To keep them in the application instead, call
`\Pushery\FrontlineApi\FrontlineApiServiceProvider::ignoreMigrations(tablesExist: true)` in the `register`
method of one of the application's service providers before the application's first
`php artisan migrate`, then publish and run them. `tablesExist: true` says the application
migrates the copy, so what the package schedules against its tables keeps running:

```bash
php artisan vendor:publish --tag="frontline-api-migrations"
php artisan migrate
```

Publish them only after that call, through this tag or through the `frontline-api` tag, which
publishes the migrations with every other group. Without the call, the name `vendor:publish` gave
a copy decides what `migrate` does with it. A copy named with the current date runs beside the
package's own file and fails on a table that already exists. A copy that kept the package's file
name is the same migration as that file, and `migrate` runs it once.

`tablesExist: true` keeps the package's schedule, which publishes the sheets and the heartbeat
every minute and counts and prunes the meter from these tables. `ignoreMigrations()` alone
declines the tables and takes all of that off the schedule.

Publish the migrations once. For a migration a later release adds, which its release notes name,
copy that one file from `vendor/pushery/frontline-api-for-laravel/database/migrations` into
`database/migrations` under a name like the copies already there: renamed to start with the
current date where they carry the date they were published on, under its own name where they
kept theirs. Then run `php artisan migrate`. Publishing the tag again writes a second copy of each
migration it names with the current date, and `migrate` fails on the tables the first copies
created. Where the migrations have already run from the package, copy the files under their own
names instead of publishing them, so the `migrations` table recognizes them as run.

### 3. Apply the package

The package works only behind a Frontline API gateway, a separate service that is not yet publicly
available. The gateway forwards the requests of the application's API host to Laravel and reads
its rules from sheets this package publishes. Set what the gateway and the package share in `.env`:

```dotenv
FRONTLINE_API_PRODUCT=acme
FRONTLINE_API_ENVIRONMENT=live
FRONTLINE_API_HOST=api.example.com
# The secret the gateway signs with: at least 43 characters of A-Z, a-z, 0-9, - and _
FRONTLINE_API_GATEWAY_SECRET=
# The addresses the gateway connects from, one IP address each: a range matches no connection
FRONTLINE_API_GATEWAY_ADDRESSES=127.0.0.1,::1
```

While the gateways run in observe mode, set the same mode here, as they have `FRONTLINE_MODE`:

```dotenv
FRONTLINE_API_GATEWAY_MODE=observe
```

In observe mode a signed request that matches no route of the product sheet reaches the route
Laravel matches. In `enforce` mode, the default, it gets the 404 of an unknown path.

Make the key the sheets are signed with and set the two lines it prints. Every gateway takes the
public half it prints:

```bash
php artisan frontline:signing-key 2026-11
```

The store is Redis 6.2 or later, or Valkey. Add a Redis connection named `frontline` to
`config/database.php` with an empty `options.prefix` and `database` 0: the gateways read every name
exactly as the package writes it, and only from database 0. Add a disk named `frontline` to
`config/filesystems.php` on the bucket the gateways read while the store is down, with no `root`
and no `prefix`: the gateways read the copies from the top of the bucket. Implement
`Pushery\FrontlineApi\Contracts\KeySource` and `Pushery\FrontlineApi\Contracts\TierSource`, and name
the two classes under `sources` in `config/frontline-api.php`.

Issue the keys with `Pushery\FrontlineApi\Keys\HouseKey::issue()`, show the key once, and store only
its `id`, `fingerprint` and `tenant`. Where the application checks a key itself, read it with
`HouseKey::bearerFrom($request)` and `HouseKey::read()`, never with Laravel's `bearerToken()`, which
takes headers the gateway refuses.

Put the gateway's check and Laravel's own limits on the routes of the API host, and declare them:

```php
use Illuminate\Support\Facades\Route;
use Pushery\FrontlineApi\Http\Middleware\VerifyFrontlineSignature;

Route::domain('api.example.com')
    ->middleware([VerifyFrontlineSignature::class, 'throttle:frontline'])
    ->frontline(limitClass: 'standard')
    ->group(base_path('routes/api.php'));
```

A checked route asks a key for one ability, through Sanctum's `CheckAbilities` or
`CheckForAnyAbility` or a middleware named in `frontline-api.ability_middleware`, or declares
`anyAbility: true` when every valid key may call it. Hold every route of the API host to what the
gateway takes, and to the check of its signature running first, with one test:

```php
use Pushery\FrontlineApi\Testing\RouteDeclarationCheck;

it('declares every route on the API host', function () {
    expect(RouteDeclarationCheck::problems())->toBe([]);
});
```

A route behind which one path serves many operations, such as an MCP server, names the header
the operation travels in and the operations the gateway counts and limits apart, each with a limit
class of the tiers. `OperationHeader::MCP` takes the operation from the headers of the Model Context
Protocol. A server of `laravel/mcp` ends the chain with `frontlineMcp()`, which names the GET and the
DELETE route `Mcp::web()` adds on the same path, `api.mcp.listen` and `api.mcp.end`, and declares the
transport of the protocol on all three:

```php
use App\Mcp\Servers\LinksServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Pushery\FrontlineApi\Http\Middleware\VerifyFrontlineSignature;
use Pushery\FrontlineApi\Routing\OperationHeader;

Route::domain('api.example.com')->middleware(VerifyFrontlineSignature::class)->group(function (): void {
    Mcp::web('mcp', LinksServer::class)
        ->name('api.mcp')
        ->middleware(CheckAbilities::class.':mcp:use')
        ->frontline(operationHeader: OperationHeader::MCP, operations: ['tools/call:search' => 'heavy', 'tools/list' => 'standard'])
        ->frontlineMcp();
});
```

The two routes beside the server take no other middleware of the route, so the check of the
signature goes on the group around the server. A server in `routes/ai.php` belongs in the same
group there: on another host or on none, the check does not read it, and the product sheet does
not carry it.

`throttle:frontline` counts with the numbers of the caller's tier, in the cache store of Laravel's
rate limiter, which may be any store: it keeps two windows of each limit per caller there. Register
it in the `boot` method of a service provider, with the way to tell a caller's tier:

```php
use Illuminate\Http\Request;
use Pushery\FrontlineApi\Limits\SecondLine;

SecondLine::register(fn (Request $request): ?string => $request->user()?->tier);
```

In observe mode the gateway sends a request whose key it does not know yet without the key. Where
the application checks keys itself, pass `keyOf:`, a closure that returns the `Key` it checked the
request with, as the key source writes it, or null, and such a request counts under that key. Return
a key only once its fingerprint matched the request's credential.

Where the application describes its API with Scramble, attach the package's transformer in the
same `boot` method, so the OpenAPI document carries each route's ability, limit class and largest
request body, the same as the route list:

```php
use Dedoc\Scramble\Scramble;
use Pushery\FrontlineApi\OpenApi\RouteDeclarationTransformer;

Scramble::configure()->withOperationTransformers(RouteDeclarationTransformer::class);
```

That one line also keeps every route declared with `stealth: true` out of the document, with the
tags and schemas only that route brought in, and the gateway's health probe, under whichever path
`frontline-api.gateway.health_path` gives it: the transformer adds the document transformer that
takes them out. A checked route requires the `bearer` scheme, whose `bearerFormat` is
`frontline-key/1`. Each operation also names the refusals of the gateway it can meet, `401`, `403`,
`406`, `413`, `415` and `429` as its route declares, as responses whose schema is
`FrontlineErrorDocument`, the gateway's error document.

Write the route list the gateway reads, and check it in CI:

```bash
php artisan frontline:routes
php artisan frontline:routes --check
```

Run the scheduler and a queue worker. Every minute the package publishes each sheet that changed,
renews the others, sends its heartbeat and counts the meter stream. In each deployment, publish at
once and check the result:

```bash
php artisan frontline:publish
php artisan frontline:status
```

Block a route at once without a deployment, and lift the block again:

```bash
php artisan frontline:block api.imports.store --reason="Imports overload the database."
php artisan frontline:unblock api.imports.store
```

## Examples

Publish a tenant's key sheet as soon as one of its keys changes. The publication waits for the
transaction around the change to commit:

```php
use Pushery\FrontlineApi\Events\KeysChanged;
use Pushery\FrontlineApi\Keys\KeyScope;

KeysChanged::dispatch(KeyScope::tenant('t1'));
```

Test a route of the API host with the headers the gateway sends:

```php
use Pushery\FrontlineApi\Testing\GatewayHeaders;

it('lets the gateway through', function () {
    $url = 'https://api.example.com/v1/projects';

    $this->withHeaders(GatewayHeaders::for('GET', $url, config('frontline-api.gateway.secret'), keyId: 'abcdefghijkl'))
        ->get($url)
        ->assertOk();
});
```

Test what the application publishes without Redis: `FakeSheetStore::bind()` holds the store in
memory and fakes the disk of the copies, `FakeSheetStore::useTestSigningKey()` signs with a key from
a fixed seed in the environment `testing`, and `sheet()` returns a published sheet decoded:

```php
use Pushery\FrontlineApi\Testing\FakeSheetStore;

it('publishes the key sheet', function () {
    $store = FakeSheetStore::bind();
    FakeSheetStore::useTestSigningKey();

    $this->artisan('frontline:publish', ['--keys' => true])->assertSuccessful();

    expect($store->sheet('keys')['kind'])->toBe('key_sheet');
});
```

Read the package's health checks for the application's health page:

```php
use Pushery\FrontlineApi\Health\FrontlineHealth;

$results = app(FrontlineHealth::class)->check();
```

## Anti-Patterns

- Listening to `DiagnosingHealth` with the package's checks. `/up` and the gateway's probe fire it,
  and a stale sheet would take every server out of the gateway's rotation. Show the checks on a
  health page of the application instead.
- Setting `trustProxies` in `bootstrap/app.php` for the gateway. The package trusts the gateway for
  each request the gateway signed, and an address listed there could speak for it.
- A key prefix on the `frontline` Redis connection. The gateways read the names exactly as written,
  and the package refuses such a connection.
- A database other than 0 on the `frontline` Redis connection, also in the path of its `url`. The
  gateways read only database 0, and the package refuses such a connection.
- A `root` or a `prefix` on the `frontline` disk, or a `scoped` disk in its place. The gateways read
  the copies from the top of their bucket, and the package refuses an `s3` disk that would write
  them anywhere else.
- `FRONTLINE_API_REQUIRE_SIGNATURE=false` outside `local` and `testing`. The check stays on there
  regardless, and the health check reports the setting as a failure.
- A route on the API host without a name, without a limit class (from the route, its group, its
  entry under `routes` or `frontline-api.declaration.limit_class`), or, on a checked route, without
  an ability from its middleware or `anyAbility: true`. The gateway knows a route only by its name,
  counts it under its limit class and asks the key for its ability, and
  `php artisan frontline:routes --check` reports a route that lacks any of them.
- Limits of Laravel's own with numbers of their own. Register `SecondLine` instead, so the numbers
  come from the same tiers as the gateway's.
- Every key of a large product in the product scope. A gateway reloads a key sheet of more than
  20,000 keys slowly and refuses one of more than 100,000, and the package does not publish such a
  sheet. Let the key source name a scope per tenant, so that each tenant's keys get a sheet of
  their own.
