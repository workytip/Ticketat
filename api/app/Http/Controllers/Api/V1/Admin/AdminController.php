<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The platform admin's read-only view of everything (docs/api/admin.md).
 *
 * **Across tenants on purpose.** Everywhere else, tenant models (events, registrations,
 * payments...) are filtered to the current organization by OrganizationScope, and querying
 * them without one is an error, so a forgotten filter can never leak another tenant's data.
 * The admin is the one place that must see every organization, so each query here says so
 * explicitly with withoutGlobalScopes(). The `admin` middleware (EnsurePlatformAdmin) has
 * already checked that the user is a platform admin.
 *
 * **Read-only.** Nothing here changes data; actions (suspend, retry a refund) are a later step.
 */
final class AdminController extends Controller
{
    /**
     * Platform totals, money per gateway and currency, and the health of the background work.
     */
    public function overview(): array
    {
        $paid = [PaymentStatus::Succeeded, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded];

        // Money is grouped by gateway AND currency: adding EGP to USD would be meaningless
        $money = Payment::withoutGlobalScopes()->whereIn('status', $paid)
            ->selectRaw('gateway, currency, count(*) as payments, sum(amount) as collected, sum(refunded_amount) as refunded')
            ->groupBy('gateway', 'currency')->orderBy('gateway')->get()
            ->map(fn ($row) => [
                'gateway' => $row->gateway, 'currency' => $row->currency, 'payments' => (int) $row->payments,
                'collected' => (int) $row->collected, 'refunded' => (int) $row->refunded, 'net' => (int) $row->collected - (int) $row->refunded,
            ]);

        $unpublished = OutboxEvent::query()->whereNull('published_at');

        return [
            'totals' => [
                'users' => User::query()->count(),
                'organizations' => Organization::query()->count(),
                'events' => Event::withoutGlobalScopes()->count(),
                'publishedEvents' => Event::withoutGlobalScopes()->where('status', 'published')->count(),
                'registrations' => Registration::withoutGlobalScopes()->count(),
                'confirmedRegistrations' => Registration::withoutGlobalScopes()->where('status', RegistrationStatus::Confirmed)->count(),
                'checkIns' => CheckIn::query()->count(),
            ],
            'money' => $money,
            // What needs a person: each number should normally be 0
            'health' => [
                'failedRefunds' => Refund::query()->where('status', RefundStatus::Failed)->count(),
                // A refund still pending after an hour means the queue worker is stuck or the gateway keeps failing
                'stuckRefunds' => Refund::query()->where('status', RefundStatus::Pending)->where('created_at', '<', now()->subHour())->count(),
                // Integration events not yet sent to the check-in service (outbox:relay down, or the broker refusing)
                'unpublishedEvents' => (clone $unpublished)->count(),
                // The oldest waiting event's time (outbox rows have occurred_at, no created_at),
                // as ISO 8601 like every date in the API
                'oldestUnpublishedAt' => (clone $unpublished)->orderBy('id')->first()?->occurred_at->toIso8601String(),
                'checkIn' => $this->checkInService(),
            ],
        ];
    }

    /**
     * GET /admin/organizations?search=
     */
    public function organizations(Request $request): AnonymousResourceCollection
    {
        $page = Organization::query()
            ->when($request->query('search'), fn (Builder $q, string $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('slug', 'like', "%{$s}%")))
            // withCount on scoped relations must drop the tenant scope too
            ->withCount(['events' => fn ($q) => $q->withoutGlobalScopes(), 'venues' => fn ($q) => $q->withoutGlobalScopes()])
            ->addSelect(['members_count' => $this->membershipCount('organizations.id', 'organization_id', 'model_id')])
            ->latest('id')
            ->paginate($this->perPage($request))->withQueryString()
            ->through(fn (Organization $o) => [
                'id' => $o->id, 'name' => $o->name, 'slug' => $o->slug,
                'members' => (int) $o->members_count, 'events' => $o->events_count, 'venues' => $o->venues_count,
                'createdAt' => $o->created_at?->toIso8601String(),
            ]);

        return JsonResource::collection($page);
    }

    /**
     * GET /admin/users?search=
     */
    public function users(Request $request): AnonymousResourceCollection
    {
        $page = User::query()
            ->when($request->query('search'), fn (Builder $q, string $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")))
            ->addSelect(['users.*', 'organizations_count' => $this->membershipCount('users.id', 'model_id', 'organization_id')])
            ->latest('id')
            ->paginate($this->perPage($request))->withQueryString()
            ->through(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'isAdmin' => (bool) $u->is_admin,
                'organizations' => (int) $u->organizations_count, 'createdAt' => $u->created_at?->toIso8601String(),
            ]);

        return JsonResource::collection($page);
    }

    /**
     * GET /admin/events?search=&status=draft|published
     */
    public function events(Request $request): AnonymousResourceCollection
    {
        $page = Event::withoutGlobalScopes()
            ->with('organization:id,name,slug')
            ->when($request->query('search'), fn (Builder $q, string $s) => $q->where('title', 'like', "%{$s}%"))
            ->when($request->query('status'), fn (Builder $q, string $s) => $q->where('status', $s))
            ->withCount(['registrations' => fn ($q) => $q->withoutGlobalScopes(), 'checkIns'])
            ->latest('starts_at')
            ->paginate($this->perPage($request))->withQueryString()
            ->through(fn (Event $e) => [
                'id' => $e->id, 'title' => $e->title, 'slug' => $e->slug, 'status' => $e->status->value,
                'accessMode' => $e->access_mode->value, 'seatingMode' => $e->seating_mode->value,
                'organization' => ['name' => $e->organization?->name, 'slug' => $e->organization?->slug],
                'registrations' => $e->registrations_count, 'checkIns' => $e->check_ins_count,
                'startsAt' => $e->starts_at?->toIso8601String(),
            ]);

        return JsonResource::collection($page);
    }

    /**
     * GET /admin/payments?status=&gateway=
     */
    public function payments(Request $request): AnonymousResourceCollection
    {
        $page = Payment::withoutGlobalScopes()
            ->with(['event' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'title', 'organization_id'), 'event.organization:id,name'])
            ->when($request->query('status'), fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($request->query('gateway'), fn (Builder $q, string $g) => $q->where('gateway', $g))
            ->latest('id')
            ->paginate($this->perPage($request))->withQueryString()
            ->through(fn (Payment $p) => [
                'id' => $p->id, 'gateway' => $p->gateway, 'status' => $p->status->value,
                'amount' => $p->amount, 'refundedAmount' => $p->refunded_amount, 'currency' => $p->currency,
                'event' => $p->event?->title, 'organization' => $p->event?->organization?->name,
                'failureReason' => $p->failure_reason,
                'paidAt' => $p->paid_at?->toIso8601String(), 'createdAt' => $p->created_at?->toIso8601String(),
            ]);

        return JsonResource::collection($page);
    }

    /**
     * Distinct organizations of a user, or members of an organization, counted from spatie's
     * role assignments (each assignment carries the organization: the teams feature).
     */
    private function membershipCount(string $outerColumn, string $matchColumn, string $countColumn): \Illuminate\Database\Query\Builder
    {
        return DB::table(config('permission.table_names.model_has_roles'))
            ->selectRaw("count(distinct {$countColumn})")
            ->whereColumn($matchColumn, $outerColumn)
            ->where('model_type', (new User)->getMorphClass());
    }

    private function perPage(Request $request): int
    {
        return max(1, min((int) $request->query('perPage', 25), 100));
    }

    /**
     * Asks the check-in service whether it is ready and how far behind it is, with a short
     * timeout: the overview must load even when that service is down.
     *
     * @return array{status: string, lag: int|null}
     */
    private function checkInService(): array
    {
        try {
            $response = Http::timeout(2)->acceptJson()->get(config('gate_passes.check_in_url').'/ready');

            return ['status' => (string) ($response->json('status') ?? 'unknown'), 'lag' => $response->json('lag')];
        } catch (Throwable) {
            return ['status' => 'unreachable', 'lag' => null];
        }
    }
}
