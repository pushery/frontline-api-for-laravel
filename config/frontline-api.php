<?php

declare(strict_types=1);

use Pushery\FrontlineApi\Routing\ApiHost;
use Pushery\FrontlineApi\Support\EnvSwitch;
use Pushery\FrontlineApi\Support\EnvValue;

return [

    /*
    |--------------------------------------------------------------------------
    | Frontline API for Laravel
    |--------------------------------------------------------------------------
    |
    | Configuration for the package. Published to config/frontline-api.php with
    | `php artisan vendor:publish --tag=frontline-api-config`.
    |
    | Read environment values with env() here and nowhere else. Outside a config
    | file env() returns null the moment the host app caches its config, so the
    | value silently collapses to its default in production and nowhere else.
    |
    | Every value below is read typed: a switch with EnvSwitch::read(), a number
    | tested and held to its floor before it is cast, a name checked against its
    | form. A value of another form reads as the default, or as not set where a
    | setting has no default. A switch is the one exception: `true`, `(true)`,
    | `1`, `yes` and `on` switch it on, `false`, `(false)`, `0`, `no` and `off`
    | switch it off, and a missing or empty line keeps its default, as do
    | `empty`, `(empty)`, `null` and `(null)`. A spelling that names neither on
    | nor off stops the boot with an error that names the variable.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Product and environment
    |--------------------------------------------------------------------------
    |
    | Every sheet names the product and the environment it is for, and a
    | gateway refuses a sheet for another product or environment than its own.
    | The product is the name the keys start with, 2 to 10 letters a-z; the
    | environment is `live` or `test`. Neither has a default, and until both
    | are set no sheet is published and the meter stream is not read.
    |
    */
    'product' => EnvValue::matching(env('FRONTLINE_API_PRODUCT'), '/\A[a-z]{2,10}\z/'),

    'environment' => EnvValue::choice(env('FRONTLINE_API_ENVIRONMENT'), ['live', 'test']),

    /*
    |--------------------------------------------------------------------------
    | Store and copies
    |--------------------------------------------------------------------------
    |
    | `store.connection` names the Redis connection in config/database.php that
    | the sheets are written to and the meter is read from. It needs a single
    | Redis or Valkey server, never a cluster, a prefix of an empty string and
    | database 0, because the gateway reads every name exactly as the protocol
    | writes it, from one server and only from database 0. `copies.disk`
    | names the filesystem disk on the object storage that keeps a copy of every
    | signed sheet, which a gateway reads when it starts while the store is
    | unreachable.
    |
    */
    'store' => [
        'connection' => EnvValue::text(env('FRONTLINE_API_STORE_CONNECTION'), 'frontline'),
    ],

    'copies' => [
        'disk' => EnvValue::text(env('FRONTLINE_API_COPIES_DISK'), 'frontline'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signing
    |--------------------------------------------------------------------------
    |
    | The Ed25519 secret key every sheet is signed with, base64-encoded, and the
    | label the gateways know its public key by, such as `2026-11`. To change
    | the key, give every gateway the new public key first, then set the new
    | key here as the next key, which signs beside the current one, and finally
    | make it the current key alone. Keys have no default.
    |
    */
    'signing' => [
        'key' => EnvValue::secret(env('FRONTLINE_API_SIGNING_KEY')),
        'key_id' => EnvValue::matching(env('FRONTLINE_API_SIGNING_KEY_ID'), '/\A[a-z0-9][a-z0-9.-]{0,62}\z/'),
        'next_key' => EnvValue::secret(env('FRONTLINE_API_SIGNING_NEXT_KEY')),
        'next_key_id' => EnvValue::matching(env('FRONTLINE_API_SIGNING_NEXT_KEY_ID'), '/\A[a-z0-9][a-z0-9.-]{0,62}\z/'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sheets
    |--------------------------------------------------------------------------
    |
    | How many days a published sheet stays valid. Every sheet is published
    | again at least once a day, so the lifetime bounds how long a gateway that
    | no longer receives new sheets keeps working with an old one. The protocol
    | allows at most 7 days, and a gateway refuses a sheet that claims more.
    | Three days is the least: renewed after 20 hours, a sheet still has 52
    | hours left, more than the 48 below which an alert on a gateway's
    | `frontline_sheet_expires_in_seconds` or
    | `frontline_key_sheets_expire_in_seconds` warns that it expires soon. A
    | value below three or above seven keeps the default. A day counts 24
    | hours, whatever time zone the application runs in.
    |
    */
    'sheets' => [
        'expires_after_days' => is_numeric($days = env('FRONTLINE_API_SHEETS_EXPIRES_AFTER_DAYS')) && (int) $days >= 3 && (int) $days <= 7
            ? (int) $days
            : 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Backend
    |--------------------------------------------------------------------------
    |
    | The most requests the gateways of the product forward to this
    | application at once, all together: the workers of the PHP-FPM pool that
    | serves the API. Each gateway applies its share, the number divided by
    | the live gateways and never below 1. In observe mode a gateway forwards
    | a request over it as well. The product sheet carries it to every
    | gateway, which takes at most 100,000. A value below one or above that
    | keeps the default.
    |
    */
    'backend' => [
        'max_concurrency' => is_numeric($concurrency = env('FRONTLINE_API_BACKEND_MAX_CONCURRENCY')) && (int) $concurrency >= 1 && (int) $concurrency <= 100000
            ? (int) $concurrency
            : 32,
    ],

    /*
    |--------------------------------------------------------------------------
    | Meter
    |--------------------------------------------------------------------------
    |
    | How many days the counts the gateways report are kept. Counts of an older
    | minute are pruned once a day. A value below one keeps the default. A
    | day counts 24 hours, whatever time zone the application runs in.
    |
    */
    'meter' => [
        'retention_days' => is_numeric($retention = env('FRONTLINE_API_METER_RETENTION_DAYS')) && (int) $retention >= 1
            ? (int) $retention
            : 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Health
    |--------------------------------------------------------------------------
    |
    | The thresholds of the health checks and of `frontline:status`. A sheet is
    | renewed after 20 hours even when nothing changed, so a sheet published
    | longer ago than `sheet_stale_after_minutes` missed its renewal. The meter
    | stream is read every minute, so a stream last read longer ago than
    | `meter_stale_after_minutes` has stopped, and one whose oldest batch not
    | yet counted was added longer ago than that has fallen behind. A value
    | below one keeps the default.
    |
    */
    'health' => [
        'sheet_stale_after_minutes' => is_numeric($sheetStale = env('FRONTLINE_API_HEALTH_SHEET_STALE_AFTER_MINUTES')) && (int) $sheetStale >= 1
            ? (int) $sheetStale
            : 1320,
        'meter_stale_after_minutes' => is_numeric($meterStale = env('FRONTLINE_API_HEALTH_METER_STALE_AFTER_MINUTES')) && (int) $meterStale >= 1
            ? (int) $meterStale
            : 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateway
    |--------------------------------------------------------------------------
    |
    | `secret` is the string the gateway signs every request with, at least 43
    | characters of A-Z, a-z, 0-9, - and _, and `previous_secret` the one before
    | it while a change is under way; neither has a default, and a secret with
    | any other character is ignored. `addresses` are the addresses the gateway
    | connects from, separated by commas, which the application trusts as its
    | only proxy: one IP address each, since a range, a name or an address with
    | a port matches no connection. `require_signature` refuses a request on
    | the API host without a valid signature, and is switched off only in local
    | development and in tests, where no gateway runs. `health_path` is the
    | path of the health probe the gateway sends. `mode` is the mode the
    | gateways run in, `enforce` or `observe`, set the same as their
    | `FRONTLINE_MODE`: in `observe` a signed request that matches no route of
    | the product sheet carries no route name, and reaches the route the
    | application matches.
    |
    */
    'gateway' => [
        'secret' => EnvValue::secret(env('FRONTLINE_API_GATEWAY_SECRET')),
        'previous_secret' => EnvValue::secret(env('FRONTLINE_API_GATEWAY_PREVIOUS_SECRET')),
        'addresses' => EnvValue::list(env('FRONTLINE_API_GATEWAY_ADDRESSES'), ['127.0.0.1', '::1']),
        'require_signature' => EnvSwitch::read(env('FRONTLINE_API_REQUIRE_SIGNATURE'), true, 'FRONTLINE_API_REQUIRE_SIGNATURE'),
        'health_path' => EnvValue::text(env('FRONTLINE_API_HEALTH_PATH'), '/frontline/health'),
        'mode' => EnvValue::choice(env('FRONTLINE_API_GATEWAY_MODE'), ['enforce', 'observe']) ?? 'enforce',
    ],

    /*
    |--------------------------------------------------------------------------
    | Sources
    |--------------------------------------------------------------------------
    |
    | Where the application's keys and tiers come from. `keys` names a class
    | that implements Pushery\FrontlineApi\Contracts\KeySource, `tiers` one that
    | implements Pushery\FrontlineApi\Contracts\TierSource; the package resolves
    | each from the container. Binding either interface in a service provider
    | works as well, and that binding takes the place of the class named here.
    |
    */
    'sources' => [
        'keys' => null,
        'tiers' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes on the API host
    |--------------------------------------------------------------------------
    |
    | `host` is the domain of the routes the gateway serves. A route gets its
    | declaration from `->frontline(...)` on the route or its group, and from an
    | entry under `routes`, keyed by the route's name, which wins over both: that
    | is how a route a package registers is declared. A field neither sets takes
    | its default: the limit class, the body limit and the timeout from
    | `declaration`, the others a fixed value or one that follows from the
    | route. A route takes and answers JSON:API unless it declares other media
    | types.
    |
    | `ability_middleware` names the middleware whose parameters are the
    | ability a route asks a key for, such as `abilities:links:read`.
    | `abilities` lists the abilities your keys can carry: the check of the
    | routes reports a route that asks for one it does not name. Bind your own
    | Pushery\FrontlineApi\Contracts\AbilityCatalog where they live elsewhere.
    | `php artisan frontline:routes` writes the routes into `routes_file`,
    | relative to the base path, and `--check` compares the file with them.
    |
    */
    'host' => EnvValue::matching(env('FRONTLINE_API_HOST'), ApiHost::FORM),

    'declaration' => [
        'limit_class' => EnvValue::matching(env('FRONTLINE_API_DECLARATION_LIMIT_CLASS'), '/\A[a-z][a-z0-9_]{0,31}\z/'),
        // At most 2^53 - 1, the largest whole number JSON, PHP and Go read alike.
        'max_body_bytes' => is_numeric($bytes = env('FRONTLINE_API_DECLARATION_MAX_BODY_BYTES')) && (int) $bytes >= 0 && (int) $bytes <= 9007199254740991
            ? (int) $bytes
            : 1048576,
        'timeout_seconds' => is_numeric($timeout = env('FRONTLINE_API_DECLARATION_TIMEOUT_SECONDS')) && (int) $timeout >= 1 && (int) $timeout <= 3600
            ? (int) $timeout
            : 30,
        'stream_timeout_seconds' => is_numeric($streamTimeout = env('FRONTLINE_API_DECLARATION_STREAM_TIMEOUT_SECONDS')) && (int) $streamTimeout >= 1 && (int) $streamTimeout <= 3600
            ? (int) $streamTimeout
            : 300,
    ],

    'ability_middleware' => [
        'Laravel\Sanctum\Http\Middleware\CheckAbilities',
        'Laravel\Sanctum\Http\Middleware\CheckForAnyAbility',
    ],

    'abilities' => [
        // 'links:read',
    ],

    'routes_file' => 'resources/api/frontline-routes.json',

    'routes' => [
        // 'inbound-mail.receive' => [
        //     'behavior' => 'bypassed',
        //     'reason' => 'foreign_signature',
        //     'guard_limit' => ['per' => 'ip', 'per_minute' => 600],
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | A model of the application in place of one the package ships, keyed by
    | the package's class. It extends the package's model and may add relations,
    | scopes or casts of its own. A class that does not extend it is ignored,
    | and the package's model is used.
    |
    */
    'models' => [
        // \Pushery\FrontlineApi\Models\MeterCount::class => \App\Models\MeterCount::class,
        // \Pushery\FrontlineApi\Models\RouteBlock::class => \App\Models\RouteBlock::class,
    ],

];
