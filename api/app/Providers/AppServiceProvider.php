<?php

namespace App\Providers;

use App\Services\Integration\Buses\InMemoryBus;
use App\Services\Integration\Buses\RabbitMqBus;
use App\Services\Integration\Buses\RedisStreamsBus;
use App\Services\Integration\EventBus;
use App\Services\Integration\EventSubscriber;
use App\Services\Integration\RabbitMq\AmqpConnector;
use App\Services\Integration\Subscribers\RabbitMqSubscriber;
use App\Services\Integration\Subscribers\RedisStreamsSubscriber;
use App\Support\CurrentOrganization;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped: a fresh instance for every request and queued job, so a tenant never leaks into the next one.
        $this->app->scoped(CurrentOrganization::class);

        // Only the token endpoint is exposed (routes/api.php): no authorization-code or
        // device-code screens until a feature needs them.
        Passport::ignoreRoutes();

        // Integration events (ADR 0006): one adapter per broker behind one interface
        $this->app->singleton(EventBus::class, fn ($app) => match (config('integration.bus')) {
            'memory' => new InMemoryBus,
            'rabbitmq' => new RabbitMqBus(new AmqpConnector(config('integration.rabbitmq.url')), config('integration.rabbitmq.exchange')),
            default => new RedisStreamsBus(
                $app['redis']->connection(config('integration.redis.connection')),
                config('integration.redis.stream'),
                config('integration.redis.max_length'),
            ),
        });

        $this->app->bind(EventSubscriber::class, fn ($app) => config('integration.bus') === 'rabbitmq'
            ? new RabbitMqSubscriber(
                new AmqpConnector(config('integration.rabbitmq.url')),
                config('integration.consume.stream'),
                config('integration.consume.group'),
                config('integration.consume.bindings'),
                config('integration.rabbitmq.retry_after_ms'),
                prefetch: config('integration.rabbitmq.prefetch'),
            )
            : new RedisStreamsSubscriber(
                $app['redis']->connection(config('integration.redis.connection')),
                config('integration.consume.stream'),
                config('integration.consume.group'),
                config('integration.consume.consumer'),
            ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
        $this->configurePaginationShape();
        $this->configurePassport();
    }

    /**
     * OAuth2 server for third-party clients. Sanctum stays for our own apps.
     * Scanner devices use the client credentials grant with the badges:scan scope.
     */
    private function configurePassport(): void
    {
        Passport::tokensCan([
            'badges:scan' => 'Check attendees in at the door',
        ]);

        // A scanner works one event day; it asks for a new token after that.
        Passport::tokensExpireIn(now()->addHours(12));
    }

    /**
     * Paginated API responses follow the camelCase convention (meta.perPage, not meta.per_page)
     * and drop Laravel's HTML-oriented meta.links list. Applies to every ::collection($paginator).
     */
    private function configurePaginationShape(): void
    {
        JsonResource::macro('paginationInformation', function (Request $request, array $paginated, array $default): array {
            return [
                'links' => $default['links'],
                'meta' => [
                    'currentPage' => $paginated['current_page'],
                    'lastPage' => $paginated['last_page'],
                    'perPage' => $paginated['per_page'],
                    'from' => $paginated['from'],
                    'to' => $paginated['to'],
                    'total' => $paginated['total'],
                ],
            ];
        });
    }

    /**
     * Register and login: 5 attempts per minute for each email + IP pair,
     * to slow down password guessing without blocking a whole network.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(5)->by(
            Str::lower((string) $request->input('email')).'|'.$request->ip(),
        ));

        // OAuth token requests: per client, so many devices behind one venue IP still work.
        RateLimiter::for('oauth', fn (Request $request) => Limit::perMinute(10)->by((string) $request->input('client_id').'|'.$request->ip()));

        // Scanner devices: one gate scans fast, but not more than 2 badges per second.
        RateLimiter::for('devices', fn (Request $request) => Limit::perMinute(120)->by((string) $request->attributes->get('scannerDevice')?->getKey() ?: $request->ip()));

        // Public registration: 10 per minute per IP, so a script cannot fill an event.
        RateLimiter::for('registrations', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
    }
}
