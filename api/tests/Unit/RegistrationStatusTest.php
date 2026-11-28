<?php

use App\Enums\RegistrationStatus as S;

it('allows only the documented transitions', function (S $from, S $to, bool $allowed) {
    expect($from->canMoveTo($to))->toBe($allowed);
})->with([
    [S::PendingApproval, S::Confirmed, true],
    [S::PendingApproval, S::AwaitingPayment, true],
    [S::PendingApproval, S::Rejected, true],
    [S::AwaitingPayment, S::Confirmed, true],
    [S::AwaitingPayment, S::Expired, true],
    [S::Confirmed, S::Cancelled, true],
    [S::Confirmed, S::PendingApproval, false],
    [S::AwaitingPayment, S::Rejected, false],
    [S::Cancelled, S::Confirmed, false],
    [S::Rejected, S::PendingApproval, false],
    [S::Expired, S::Confirmed, false],
]);

it('counts only open statuses as holding a spot', function () {
    expect(S::holdingSpot())->toBe([S::PendingApproval, S::AwaitingPayment, S::Confirmed]);
});
