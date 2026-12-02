<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Http;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Response;
use Throwable;

/**
 * Answers the gateway's health probe the way Laravel's own health route answers: it fires
 * DiagnosingHealth, so every listener of the application's health check runs, and answers 200, or
 * 500 when a listener throws.
 */
final readonly class HealthProbe
{
    public function __construct(private Dispatcher $events, private ExceptionHandler $exceptions) {}

    public function __invoke(): Response
    {
        try {
            $this->events->dispatch(new DiagnosingHealth);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return new Response('', 500);
        }

        return new Response('', 200);
    }
}
