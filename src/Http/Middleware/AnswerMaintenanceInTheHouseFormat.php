<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http\Middleware;

use Closure;
use ErrorException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Pushery\FrontlineApi\Http\GatewayCheck;
use Pushery\FrontlineApi\Support\SheetJson;
use TypeError;

/**
 * Answers a request on the API host that Laravel's maintenance mode stops with the 503 the gateway
 * reads as maintenance: one error with the code `maintenance`, in the format of the gateway's own
 * errors.
 *
 * Laravel stops such a request before it reaches the router and answers it, depending on the request
 * and on the options of `php artisan down`, with its error page, its own JSON, a prerendered page, a
 * redirect or another status. The gateway tells maintenance from an outage by this one answer, on its
 * health probe as on every other request, so on the API host the package answers in that format
 * instead, always with 503. What maintenance lets through stays as it is: a path it excepts and a
 * request with its bypass cookie reach the router, the secret path keeps its redirect that sets the
 * bypass cookie, and on every other host nothing changes.
 *
 * Maintenance answers before the router, so before the check on the route has seen a signature. A
 * request the gateway did not sign gets the 404 of an unknown path here instead, the request to the
 * secret path included, as the check on the route would answer it. A request that bypasses the
 * gateway so learns neither that the entrance is under maintenance nor, against the 404 of a method
 * no route of its path serves, which paths exist. The signature is checked against the longest
 * timeout a route can declare, as everywhere before the router; with the check switched off, every
 * request gets the answer of maintenance.
 *
 * The package runs it right after the refusal of a method no route of a path serves, so it sees the
 * public name the gateway sent.
 */
final readonly class AnswerMaintenanceInTheHouseFormat
{
    /**
     * The form of a request id the gateway sends, a UUID in lower case, which the answer repeats. A
     * value of any other form gets an id of its own instead.
     */
    private const string REQUEST_ID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    public function __construct(
        private Application $app,
        private Repository $config,
    ) {}

    /**
     * @param  Closure(Request): mixed  $next
     * @return mixed the response of the rest of the stack, the 503 of maintenance in the house format, or the 404 of an unknown path
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $down = $this->answeredByMaintenance($request, $response);

        if ($down === null) {
            return $response;
        }

        if (! GatewayCheck::signedBeforeRouting($request, $this->config, $this->app)) {
            // The exception and the message the router throws for a path no route matches.
            abort(404, sprintf('The route %s could not be found.', $request->path()));
        }

        if ($this->onTheSecretPath($request, $down)) {
            return $response;
        }

        $sent = $request->headers->get('Frontline-Request-Id');
        $requestId = is_string($sent) && preg_match(self::REQUEST_ID, $sent) === 1 ? $sent : Str::uuid7()->toString();

        return new Response(SheetJson::encode(['errors' => [[
            'status' => '503',
            'code' => 'maintenance',
            'title' => 'Under maintenance',
            'detail' => 'The service is under maintenance. Retry later.',
            'meta' => ['request_id' => $requestId],
        ]]]), 503, [
            'Cache-Control' => 'no-store, private',
            'Content-Type' => 'application/vnd.api+json',
            'Request-Id' => $requestId,
        ]);
    }

    /**
     * The record of maintenance, where maintenance answered a request on the API host: the request
     * never reached the router, the application is down, and the request is on the secret path, or
     * the answer has the status maintenance gives or is its redirect. Maintenance answers with one of
     * Laravel's own response classes: a page, JSON or a redirect. Null where maintenance did not
     * answer.
     *
     * @param  mixed  $response  what the rest of the stack returned, of whatever class the application answers with
     * @return array<array-key, mixed>|null
     */
    private function answeredByMaintenance(Request $request, mixed $response): ?array
    {
        $host = $this->config->get('frontline-api.host');

        if ((! $response instanceof Response && ! $response instanceof JsonResponse && ! $response instanceof RedirectResponse)
            || $request->route() !== null
            || ! is_string($host) || $host === '' || $request->getHost() !== $host
            || ! $this->app->isDownForMaintenance()) {
            return null;
        }

        try {
            $down = $this->app->maintenanceMode()->data();
        } catch (ErrorException|TypeError) {
            // The record of maintenance is gone or unreadable: the application came up meanwhile.
            return null;
        }

        if ($this->onTheSecretPath($request, $down)) {
            return $down;
        }

        $status = $down['status'] ?? null;
        $stopped = $response->getStatusCode() === (is_numeric($status) ? (int) $status : 503)
            || (isset($down['redirect']) && $response->isRedirect());

        return $stopped ? $down : null;
    }

    /**
     * Whether the request is on the secret path of `php artisan down --secret`, which answers with the
     * redirect that sets the bypass cookie.
     *
     * @param  array<array-key, mixed>  $down  the record of maintenance
     */
    private function onTheSecretPath(Request $request, array $down): bool
    {
        $secret = $down['secret'] ?? null;

        return is_string($secret) && hash_equals($secret, $request->path());
    }
}
