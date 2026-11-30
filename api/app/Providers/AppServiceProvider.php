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
use App\Services\Payments\StripeGateway;
use App\Support\CurrentOrganization;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Stripe\StripeClient;
use Workytip\EgyptPayments\PaymentsManager;

/**
 * Tells Laravel's service container how to build the app's services.
 *
 * The container builds objects for us: when a class asks for an EventBus in its
 * constructor, Laravel looks here to know *which* EventBus to give. This is where
 * configuration (.env) becomes concrete classes, and the only place that knows, for
 * example, that INTEGRATION_BUS=rabbitmq means RabbitMqBus. Everything else depends on
 * the interface (dependency injection), which is what makes the broker swappable.
 *
 * register() only declares bindings (nothing is built yet); boot() runs after every
 * provider is registered, for setup that may use other services.
 */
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

        // Integration events (ADR 0006, 0008): one adapter per broker behind one interface.
        // singleton: built once per process and reused, so the relay keeps one connection
        // open instead of reconnecting for every event. The closure runs only when an
        // EventBus is first asked for, so a web request that never publishes never connects.
        $this->app->singleton(EventBus::class, fn ($app) => match (config('integration.bus')) {
            'memory' => new InMemoryBus,
            'rabbitmq' => new RabbitMqBus(new AmqpConnector(config('integration.rabbitmq.url')), config('integration.rabbitmq.exchange')),
            default => new RedisStreamsBus(
                $app['redis']->connection(config('integration.redis.connection')),
                config('integration.redis.stream'),
                config('integration.redis.max_length'),
            ),
        });

        // bind (not singleton): a new subscriber each time one is asked for. Only
        // `integration:consume` asks, once, and it keeps it for the life of the process.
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
        $this->configurePaymentGateways();
    }

    /**
     * Paymob, Kashier and the fake gateway come from workytip/laravel-egypt-payments. Stripe
     * is Ticketat's own adapter, added to the same manager with extend(): from then on
     * EgyptPayments::gateway('stripe') works like the others. The closure runs only when
     * Stripe is first used.
     */
    private function configurePaymentGateways(): void
    {
        $this->app->make(PaymentsManager::class)->extend('stripe', fn () => new StripeGateway(
            new StripeClient((string) config('payments.gateways.stripe.secret')),
            (string) config('payments.gateways.stripe.webhook_secret'),
            config('payments.cancel_url'),
        ));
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
     * Named rate limiters, used on routes as ->middleware('throttle:auth'). Each one says
     * how many requests are allowed per minute, and by() says *for whom* the count is kept
     * (per IP, per email, per device). Past the limit Laravel answers 429 Too Many Requests.
     *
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
