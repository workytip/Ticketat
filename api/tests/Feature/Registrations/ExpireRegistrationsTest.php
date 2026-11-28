<?php

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Facades\Notification;

it('expires only unpaid registrations past their window, across organizations', function () {
    Notification::fake();
    $due = Registration::factory()->count(2)->status(RegistrationStatus::AwaitingPayment)->create(['expires_at' => now()->subMinute()]);
    $notDue = Registration::factory()->status(RegistrationStatus::AwaitingPayment)->create(['expires_at' => now()->addMinute()]);
    $confirmed = Registration::factory()->create();

    $this->artisan('registrations:expire')->expectsOutput('Expired 2 registration(s).')->assertSuccessful();

    expect(Registration::withoutGlobalScopes()->whereKey($due->pluck('id'))->pluck('status')->unique()->all())->toBe([RegistrationStatus::Expired])
        ->and($notDue->fresh()->status)->toBe(RegistrationStatus::AwaitingPayment)
        ->and($confirmed->fresh()->status)->toBe(RegistrationStatus::Confirmed);
    Notification::assertSentOnDemandTimes(RegistrationUpdated::class, 2);
});

it('renders every registration email with its manage link', function (RegistrationStatus $status) {
    $registration = Registration::factory()->status($status)->create(['access_token' => 'tok']);

    $mail = (new RegistrationUpdated($registration))->toMail(new stdClass);
    $text = implode(' ', [$mail->subject, ...$mail->introLines]);

    expect($text)->not->toContain('registration_mail.')
        ->and($text)->toContain($registration->event->title);

    if ($status !== RegistrationStatus::Rejected) {
        expect($mail->actionUrl)->toBe("http://localhost:5173/registrations/{$registration->reference}?token=tok");
    }
})->with(RegistrationStatus::cases());
