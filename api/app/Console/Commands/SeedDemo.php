<?php

namespace App\Console\Commands;

use App\Actions\Event\CreateEvent;
use App\Actions\Event\PublishEvent;
use App\Actions\Invitation\AcceptInvitation;
use App\Actions\Invitation\SendInvitations;
use App\Actions\Payment\HandlePaymentWebhook;
use App\Actions\Payment\StartCheckout;
use App\Actions\Registration\CancelRegistration;
use App\Actions\Registration\DecideRegistration;
use App\Actions\Registration\RegisterForEvent;
use App\Actions\Venue\CreateVenue;
use App\Enums\OrganizationRole;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\User;
use App\Models\Venue;
use App\Services\MembershipService;
use App\Services\OrganizationService;
use App\Services\Payments\PaymentGateways;
use App\Services\SeatingService;
use App\Services\TicketTypeService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Fills the demo with realistic data: one organizer ("Ticketat Demo") with two venues,
 * five events that cover every combination of settings, and attendees in every status.
 *
 *   php artisan demo:seed --owner=you@example.com   (add --fresh to rebuild it)
 *
 * **Why through the Actions, not factories or raw inserts.** The data is created the same
 * way the app creates it (CreateEvent, RegisterForEvent, StartCheckout, the payment
 * webhook...). So every side effect is real: integration events in the outbox (the Go
 * check-in service learns about every registration, so the demo badges scan at the door),
 * payments with their items, seats with their unique checks, emails (written to the log
 * on the demo). Factories need Faker, which is not installed on the server (--no-dev).
 *
 * **The owner.** --owner is the account that will own the demo organization. If it does
 * not exist it is created with a random password, printed once: no known password is
 * ever committed (DatabaseSeeder's test user must never exist on a public server).
 *
 * Dates are relative to now, so the demo always looks current. "Live check-in demo" starts
 * two hours from now: check-in opens 3 hours before a start, so its badges scan at once.
 * Run it again with --fresh before showing the demo to move that event to today again.
 */
final class SeedDemo extends Command
{
    protected $signature = 'demo:seed
        {--owner= : Email of the account that owns the demo organization}
        {--fresh : Delete the existing demo organization first}';

    protected $description = 'Create a demo organization with venues, events and attendees';

    private const SLUG = 'ticketat-demo';

    private User $owner;

    private CarbonImmutable $now;

    public function handle(OrganizationService $organizations, MembershipService $memberships): int
    {
        $email = (string) $this->option('owner');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Give the owner account: --owner=you@example.com');

            return self::FAILURE;
        }

        $existing = Organization::query()->where('slug', self::SLUG)->first();
        if ($existing !== null) {
            if (! $this->option('fresh')) {
                $this->error('The demo organization already exists. Use --fresh to rebuild it.');

                return self::FAILURE;
            }
            $this->deleteOrganization($existing);
            $this->line('Deleted the previous demo organization.');
        }

        $this->owner = $this->ownerAccount($email);
        $this->now = CarbonImmutable::now();

        // The creator becomes the owner; the slug is fixed so --fresh can find it again
        $organization = $organizations->create($this->owner, ['name' => 'Ticketat Demo', 'slug' => self::SLUG]);

        // Everything below runs "inside" the organization, like a request under
        // /organizations/ticketat-demo: tenant scopes and permissions use it
        $memberships->inOrganization($organization, function () use ($memberships, $organization): void {
            $this->team($memberships, $organization);
            [$cairo, $alex] = $this->venues();

            $this->conference($cairo);
            $this->concert($cairo);
            $this->graduation($alex);
            $this->gala($cairo);
            $this->liveCheckIn($alex);
        });

        $this->newLine();
        $this->info('Demo ready: organization "Ticketat Demo" (/dashboard/'.self::SLUG.').');

        return self::SUCCESS;
    }

    /**
     * The owner's account: the existing one, or a new one with a random password shown once.
     */
    private function ownerAccount(string $email): User
    {
        $user = User::query()->where('email', strtolower($email))->first();
        if ($user !== null) {
            return $user;
        }

        $password = Str::password(16);
        $user = User::query()->create(['name' => 'Demo Owner', 'email' => strtolower($email), 'password' => Hash::make($password)]);
        $this->warn("Created {$email} with the password: {$password}  (shown once, change it after signing in)");

        return $user;
    }

    /**
     * A manager and a staff member, so the role differences can be shown. They get random
     * passwords nobody knows: they exist to appear in the member list, not to sign in.
     */
    private function team(MembershipService $memberships, Organization $organization): void
    {
        foreach ([['Nour Hassan', 'manager', OrganizationRole::Manager], ['Karim Adel', 'staff', OrganizationRole::Staff]] as [$name, $key, $role]) {
            $email = "demo-{$key}@ticketat.elawady.site";
            User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'password' => Hash::make(Str::password(32))]);
            $memberships->add($organization, $email, $role);
        }
    }

    /**
     * @return array{0: Venue, 1: Venue}
     */
    private function venues(): array
    {
        $venues = app(CreateVenue::class);

        return [
            $venues->handle(['name' => 'Cairo International Convention Center', 'address' => 'El Nasr Road, Nasr City', 'city' => 'Cairo', 'sections' => [
                ['name' => 'VIP', 'rows' => 2, 'seats_per_row' => 10],
                ['name' => 'Hall', 'rows' => 6, 'seats_per_row' => 20],
                ['name' => 'Balcony', 'rows' => 3, 'seats_per_row' => 15],
            ]]),
            $venues->handle(['name' => 'Bibliotheca Alexandrina Great Hall', 'address' => 'El Shatby', 'city' => 'Alexandria', 'sections' => [
                ['name' => 'Graduates', 'rows' => 4, 'seats_per_row' => 15],
                ['name' => 'Guests', 'rows' => 5, 'seats_per_row' => 20],
            ]]),
        ];
    }

    /**
     * Public + open, paid, with approval and a refund deadline: the classic conference.
     */
    private function conference(Venue $venue): void
    {
        $event = $this->event($venue, 'Egypt Tech Summit 2027', 'Two days of talks on cloud, AI and fintech in Egypt, with workshops and a startup expo.',
            'public', 'open', days: 21, hours: 9, length: 32, refundDays: 14);
        $attendee = $this->ticketType($event, 'Attendee', 75000, 300);
        $student = $this->ticketType($event, 'Student', 25000, 60, approval: true);
        $press = $this->ticketType($event, 'Press', 0, 20, approval: true);
        $this->publish($event);

        // Paid and confirmed (through the fake gateway's signed webhook, like a real payment)
        foreach (['Ahmed Samir', 'Mariam Fawzy', 'Youssef Nabil', 'Salma Ibrahim', 'Omar Khaled', 'Laila Mostafa', 'Hany Ragab', 'Dina Saad'] as $i => $name) {
            $this->pay($this->register($event, $attendee, $name, company: ['Vodafone', 'Instabug', 'Fawry', 'Valeo', 'Swvl', 'Paymob', 'IBM', 'Microsoft'][$i]));
        }
        // Registered, still paying: shows the countdown and "awaiting payment"
        $this->register($event, $attendee, 'Tarek Fouad', company: 'Orange');
        // Waiting for the organizer
        foreach (['Habiba Ali', 'Ziad Hamdy'] as $name) {
            $this->register($event, $student, $name, company: 'Cairo University');
        }
        // Approved: a free ticket is confirmed at once
        $this->decide($this->register($event, $press, 'Rana El Sayed', company: 'Al-Ahram'), approve: true);
        $this->register($event, $press, 'Mahmoud Gaber', company: 'Masrawy');
        // Rejected, with the reason the attendee receives
        $this->decide($this->register($event, $student, 'Seif Ashraf', company: 'GUC'), approve: false, reason: 'Student tickets are for undergraduates only.');
        // Paid, then cancelled before the deadline: refunded automatically
        $refunded = $this->register($event, $attendee, 'Nada Wael', company: 'Etisalat');
        $this->pay($refunded);
        app(CancelRegistration::class)->handle($refunded->refresh());
    }

    /**
     * Public + attendee choice: a concert where people pick their seats on the live map.
     */
    private function concert(Venue $venue): void
    {
        $event = $this->event($venue, 'Cairo Jazz Night', 'An evening of Egyptian and international jazz, with a live seat map.',
            'public', 'attendee_choice', days: 10, hours: 20, length: 3, refundDays: 7);
        $vip = $this->ticketType($event, 'VIP', 150000, 20, sections: ['VIP']);
        $standard = $this->ticketType($event, 'Standard', 60000, 165, sections: ['Hall', 'Balcony']);
        $this->publish($event);

        $seats = $this->seatsOf($venue);
        foreach ([['Sherif Mounir', $vip, 'VIP · A1'], ['Yasmin Raouf', $vip, 'VIP · A2'], ['Adham Lotfy', $standard, 'Hall · C5'],
            ['Farida Kamal', $standard, 'Hall · C6'], ['Mostafa Zaki', $standard, 'Balcony · A3']] as [$name, $type, $seat]) {
            $registration = $this->register($event, $type, $name);
            $this->pay($registration);
            $this->seat($event, $registration, $seats[$seat]);
        }
        // Paid, no seat chosen yet
        $this->pay($this->register($event, $standard, 'Aya Hesham'));
    }

    /**
     * Invite only + attendee choice: graduates accept with guests and pick their seats.
     */
    private function graduation(Venue $venue): void
    {
        $event = $this->event($venue, 'Class of 2026 Graduation', 'The graduation ceremony of the Faculty of Engineering. By invitation only.',
            'invite_only', 'attendee_choice', days: 30, hours: 17, length: 3);
        $graduate = $this->ticketType($event, 'Graduate', 0, 60, sections: ['Graduates']);
        $guest = $this->ticketType($event, 'Guest', 0, 100, sections: ['Guests']);
        $this->publish($event);

        $graduates = [['Malak Tamer', 'malak'], ['Hassan Reda', 'hassan'], ['Jana Emad', 'jana'], ['Adam Sobhy', 'adam'], ['Lina Magdy', 'lina']];
        $sent = app(SendInvitations::class)->handle($event, [
            'ticket_type_id' => $graduate->id, 'guest_ticket_type_id' => $guest->id, 'guest_allowance' => 2,
            'invitations' => array_map(fn ($g) => ['email' => "{$g[1]}.grad@example.com", 'name' => $g[0]], $graduates),
        ], $this->owner);

        $seats = $this->seatsOf($venue);
        // Two accept with guests and pick seats; one accepts without seats yet; the rest stay pending
        foreach (array_slice($sent['created'], 0, 3) as $i => $invitation) {
            $guests = $i < 2 ? [['name' => 'Parent of '.$invitation->name], ['name' => 'Sibling of '.$invitation->name]] : [];
            $host = app(AcceptInvitation::class)->handle($invitation, [], $guests, null)['registration'];
            if ($i < 2) {
                $this->seat($event, $host, $seats['Graduates · A'.($i + 1)]);
                foreach ($host->guests()->get() as $j => $guestRegistration) {
                    $this->seat($event, $guestRegistration, $seats['Guests · A'.($i * 2 + $j + 1)]);
                }
            }
        }
    }

    /**
     * Invite only + assigned: protocol seating, placed by the organizer.
     */
    private function gala(Venue $venue): void
    {
        $event = $this->event($venue, 'Partners Gala Dinner', 'Annual dinner for our partners and sponsors. Protocol seating.',
            'invite_only', 'assigned', days: 45, hours: 19, length: 4);
        $vip = $this->ticketType($event, 'Partner', 0, 20, sections: ['VIP']);
        $this->publish($event);

        $sent = app(SendInvitations::class)->handle($event, [
            'ticket_type_id' => $vip->id, 'guest_allowance' => 1,
            'invitations' => [['email' => 'ceo.partner@example.com', 'name' => 'Eng. Sameh Fathy'], ['email' => 'cfo.sponsor@example.com', 'name' => 'Dr. Heba Nour'],
                ['email' => 'director.bank@example.com', 'name' => 'Mr. Wael Barakat']],
        ], $this->owner);

        $seats = $this->seatsOf($venue);
        foreach (array_slice($sent['created'], 0, 2) as $i => $invitation) {
            $host = app(AcceptInvitation::class)->handle($invitation, [], [['name' => 'Guest of '.$invitation->name]], null)['registration'];
            // The first one is seated by the protocol team; the second waits in "no seat yet"
            if ($i === 0) {
                $this->seat($event, $host, $seats['VIP · A5'], organizer: true);
            }
        }
    }

    /**
     * Public + open, free, starting in two hours: its badges scan at the gate right now.
     */
    private function liveCheckIn(Venue $venue): void
    {
        $start = $this->now->addHours(2);
        $event = app(CreateEvent::class)->handle([
            'venue_id' => $venue->id, 'title' => 'Live Check-in Demo', 'access_mode' => 'public', 'seating_mode' => 'open',
            'description' => 'Starts soon: open the scanner from the dashboard and scan these badges.',
            'starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHours(4)->toIso8601String(),
        ]);
        $ticket = $this->ticketType($event, 'Visitor', 0, 100);
        $this->publish($event);

        foreach (['Ali Mansour', 'Nesma Galal', 'Khaled Yehia', 'Reem Atef', 'Bassem Shawky'] as $name) {
            $this->register($event, $ticket, $name);
        }
    }

    // ---------------------------------------------------------------------------------------

    private function event(Venue $venue, string $title, string $description, string $access, string $seating,
        int $days, int $hours, int $length, ?int $refundDays = null): Event
    {
        $start = $this->now->setTimezone('Africa/Cairo')->startOfDay()->addDays($days)->addHours($hours);

        return app(CreateEvent::class)->handle(array_filter([
            'venue_id' => $venue->id, 'title' => $title, 'description' => $description,
            'access_mode' => $access, 'seating_mode' => $seating,
            'starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHours($length)->toIso8601String(),
            'refund_deadline' => $refundDays !== null ? $start->subDays($days - $refundDays)->toIso8601String() : null,
        ]));
    }

    /**
     * @param  list<string>  $sections  section names of the event's venue
     */
    private function ticketType(Event $event, string $name, int $price, int $capacity, bool $approval = false, array $sections = []): TicketType
    {
        $ids = $event->venue->sections()->whereIn('name', $sections)->pluck('id')->all();

        return app(TicketTypeService::class)->create($event, array_filter([
            'name' => $name, 'price' => $price, 'capacity' => $capacity, 'requires_approval' => $approval,
            'section_ids' => $ids ?: null,
        ], fn ($v) => $v !== null));
    }

    private function publish(Event $event): void
    {
        app(PublishEvent::class)->handle($event);
        $this->line("  {$event->title}");
    }

    private function register(Event $event, TicketType $type, string $name, ?string $company = null): Registration
    {
        $email = Str::slug($name, '.').'@example.com';

        return app(RegisterForEvent::class)->handle($event->refresh(), array_filter([
            'ticket_type_id' => $type->id, 'name' => $name, 'email' => $email, 'company' => $company,
        ]), null)['registration'];
    }

    private function decide(Registration $registration, bool $approve, ?string $reason = null): void
    {
        $decide = app(DecideRegistration::class);
        $approve ? $decide->approve($registration, $this->owner) : $decide->reject($registration, $this->owner, $reason);
    }

    /**
     * Pays like an attendee would: opens a checkout with the fake gateway, then hands its
     * signed "succeeded" webhook to the same handler the webhook URL uses.
     */
    private function pay(Registration $registration): void
    {
        $gateways = app(PaymentGateways::class);
        if (! in_array('fake', $gateways->available(), true)) {
            return; // without the fake gateway the registration stays awaiting payment
        }

        $payment = app(StartCheckout::class)->handle($registration->refresh(), 'fake');
        $fake = $gateways->gateway('fake');
        app(HandlePaymentWebhook::class)->handle('fake', $fake->parseWebhook($fake->webhook($payment->checkoutReference())));
    }

    /**
     * @return array<string, int> "VIP · A1" => seat id
     */
    private function seatsOf(Venue $venue): array
    {
        $map = [];
        foreach ($venue->sections()->with('seats')->get() as $section) {
            foreach ($section->seats as $seat) {
                $map["{$section->name} · {$seat->row}{$seat->number}"] = $seat->id;
            }
        }

        return $map;
    }

    private function seat(Event $event, Registration $registration, int $seatId, bool $organizer = false): void
    {
        app(SeatingService::class)->assign($event, [['registration' => $registration->refresh(), 'seat_id' => $seatId]], $organizer ? $this->owner : null);
    }

    /**
     * Removes an organization and everything in it, in an order the foreign keys allow
     * (registrations before ticket types and seats, events before venues).
     */
    private function deleteOrganization(Organization $organization): void
    {
        DB::transaction(function () use ($organization): void {
            $events = Event::withoutGlobalScopes()->where('organization_id', $organization->id)->pluck('id');
            Payment::withoutGlobalScopes()->where('organization_id', $organization->id)->delete();
            Registration::withoutGlobalScopes()->whereIn('event_id', $events)->whereNotNull('host_registration_id')->delete();
            Registration::withoutGlobalScopes()->whereIn('event_id', $events)->delete();
            Invitation::withoutGlobalScopes()->whereIn('event_id', $events)->delete();
            Event::withoutGlobalScopes()->whereKey($events)->delete();
            Venue::withoutGlobalScopes()->where('organization_id', $organization->id)->delete();
            DB::table(config('permission.table_names.model_has_roles'))->where(config('permission.column_names.team_foreign_key'), $organization->id)->delete();
            $organization->delete();
        });
    }
}
