# Ticketat

Open-source live event ticketing platform with a real-time seat map.

**Live:** https://ticketat.elawady.site · **Docs:** [API reference](docs/api) · [Decisions (ADRs)](docs/decisions) · [Postman collection](docs/postman)

| Choose your seat, live | Organizer dashboard | Door scanner |
|---|---|---|
| ![Seat map](docs/screenshots/seats-live-taken-en.png) | ![Seating](docs/screenshots/dashboard-seating-en.png) | ![Scanner](docs/screenshots/scanner-welcome.png) |

## Highlights

- **Real-time seat map:** when someone takes a seat, every open map updates instantly (Laravel Reverb, WebSockets); seat uniqueness is enforced in the database, not just the UI
- **Check-in that survives outages:** a separate Go service verifies Ed25519-signed QR badges offline, so the doors keep working while the API is down
- **Reliable events between services:** transactional outbox, Redis Streams by default or RabbitMQ as a second broker, with shared contracts tested on both sides
- **Payments behind an interface:** Paymob and Kashier through [laravel-egypt-payments](https://github.com/workytip/laravel-egypt-payments), a package extracted from this project
- **Multi-tenant organizations** with roles, Sanctum for people and Passport for scanner devices
- **Arabic and English** with full RTL support
- **Deployed without Docker** on one Ubuntu server by two scripts: Nginx, PHP-FPM, Supervisor, Let's Encrypt

## Stack

- **api/**: Laravel 13 (API only), Pest
- **web/**: React 19, TypeScript, Vite, TanStack Query, Tailwind, Arabic + English (RTL). See [web/README.md](web/README.md)
- **checkin/**: Go check-in service: verifies badges offline and records check-ins, so the door works while the API is down. See [checkin/README.md](checkin/README.md) and [ADR 0006](docs/decisions/0006-check-in-as-a-go-service.md)
- **contracts/**: formats shared between services, tested on both sides
- MySQL 8.4, Redis 7 (cache, queues, events between services); RabbitMQ 4 as an optional event broker ([ADR 0008](docs/decisions/0008-rabbitmq-as-a-second-broker.md))

## Run with Docker

```bash
docker-compose up -d --build
docker-compose exec api php artisan migrate --seed
docker-compose exec api php artisan badges:keys   # paste the two lines into api/.env
docker-compose exec api php artisan gate-passes:keys   # same: passes for the check-in service
docker-compose exec api php artisan passport:keys # OAuth keys for scanner devices
```

- API: http://localhost:8000
- Web: http://localhost:5173
- WebSocket (Reverb): ws://localhost:8080
- Check-in service (Go): http://localhost:8090
- Events between the services go through Redis Streams. To use RabbitMQ instead: `BROKER=rabbitmq docker-compose --profile rabbitmq up -d` (management UI on http://localhost:15672)
- Also started: queue worker (emails, broadcasts), scheduler (expires unpaid registrations), outbox relay and integration consumer (events between the API and the check-in service)

## Run locally (without Docker)

Requires PHP 8.3 (with the sockets extension), Composer and Node 24.

```bash
# API
cd api
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan badges:keys       # paste the two lines into .env (badge QR signing)
php artisan gate-passes:keys  # paste the two lines into .env (scanners at the check-in service)
php artisan passport:keys     # OAuth keys for scanner devices
php artisan serve

# In other terminals
php artisan queue:work        # emails and broadcasts
php artisan reverb:start      # WebSocket server, live seat map
php artisan schedule:work     # expires unpaid registrations
php artisan outbox:relay      # integration events for the check-in service (Redis)
php artisan integration:consume  # check-ins from the check-in service (dashboard, live)

# Web (another terminal)
cd web
cp .env.example .env
npm install
npm run dev
```

## Deploy

One Ubuntu server, no Docker: Nginx, PHP-FPM, Supervisor, MySQL, PostgreSQL, Redis, and two scripts. See [deploy/README.md](deploy/README.md).

## Tests

```bash
cd api && vendor/bin/pest
cd web && npm test && npm run lint && npm run build
cd checkin && go vet ./... && go test -race ./...
# Go integration tests use a real PostgreSQL and Redis when these are set (CI sets them):
#   TEST_DATABASE_URL=postgres://checkin:secret@localhost:5433/checkin?sslmode=disable TEST_REDIS_URL=redis://localhost:6379/15 TEST_AMQP_URL=amqp://guest:guest@localhost:5672/
# The API's RabbitMQ tests run when RabbitMQ is reachable at AMQP_URL (default localhost)
```

## License

[MIT](LICENSE)
