<?php

declare(strict_types=1);

/*
| One side of a race: a second PROCESS with its own MySQL connection, started by
| the race cases in TypedCreditsTest. Prints what it decided.
|
|   php credit-race.php place|charge <student id> <class session id>
*/

use App\Models\User;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Payments\Actions\ChargeSessionSeats;
use App\Shared\Contracts\SessionCreditHolds;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $operation, $studentId, $sessionId] = $argv;

$session = ClassSession::query()->withoutWorkspaceScope()->findOrFail((int) $sessionId);

echo match ($operation) {
    'place' => app(SessionCreditHolds::class)->place(
        User::query()->findOrFail((int) $studentId),
        (int) $session->getKey(),
        (int) $session->course_id,
        (int) $session->workspace_id,
    )->granted ? 'granted' : 'refused',
    'charge' => 'entries:'.count(app(ChargeSessionSeats::class)->handle($session, 1)),
};
