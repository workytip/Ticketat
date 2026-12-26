<?php

/*
| The demo site (docs: deploy/README.md, "Demo data").
|
| owner: when set, routes/console.php rebuilds the demo (php artisan demo:seed --fresh)
| on the 1st of each month at 04:00 Cairo time, owned by this account. Leave it empty on a
| real deployment: the rebuild deletes and recreates the "Ticketat Demo" organization.
*/

return [
    'owner' => env('DEMO_OWNER_EMAIL'),
];
