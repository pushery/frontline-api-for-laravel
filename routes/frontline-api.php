<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Pushery\FrontlineApi\Http\HealthProbe;
use Pushery\FrontlineApi\Http\Middleware\VerifyFrontlineSignature;
use Pushery\FrontlineApi\Routing\ApiHost;
use Pushery\FrontlineApi\Routing\RouteDeclarations;

/*
 * Routes of the Frontline API for Laravel package, loaded by its service provider through
 * loadRoutesFrom().
 *
 * The gateway's health probe, on the API host and at the path both sides configure, behind the
 * check of the gateway's signature. Without an API host the package registers no route.
 */
$host = ApiHost::in(config());
$healthPath = config('frontline-api.gateway.health_path');

if ($host !== null && is_string($healthPath) && $healthPath !== '') {
    Route::domain($host)
        ->middleware(VerifyFrontlineSignature::class)
        ->get($healthPath, HealthProbe::class)
        ->name(RouteDeclarations::HEALTH_ROUTE);
}
