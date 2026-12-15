<?php

declare(strict_types=1);

use Laravel\Horizon\SupervisorOptions;

/*
| How long an IDLE worker takes to notice a job that was just pushed.
|
| A chat line, a class-chat line and a study-room board update each reach the
| other side as a queued `ShouldBroadcast` on `default` (supervisor-1). Between
| lines that queue is empty, so the latency of every realtime frame is the
| latency of waking an idle worker — not of running the job.
|
| Two settings decide it, and both have to be right:
|
|  - `block_for` on the connection. With `null`, `RedisQueue::retrieveNextJob()`
|    never calls BLPOP: an empty pop returns at once and the worker sleeps.
|    With a positive number the pop BLOCKS on `queues:{name}:notify`, which every
|    push writes to, so the worker wakes the moment a job lands. `0` blocks for
|    ever and a SIGTERM waits for the next job — never that.
|  - `sleep` on the supervisor. `Worker::daemon()` sleeps `$options->sleep` after
|    ANY empty pop, blocking or not — so a blocking pop that times out empty is
|    still followed by Horizon's default three seconds, and a frame pushed inside
|    them waits for the sleep to end. On a blocking connection it must be 0, so
|    the BLPOP is the only wait.
|
| Read from config only — no Redis, no worker.
*/

/**
 * @return array<string, array<string, mixed>>
 */
function wakeLatencySupervisors(): array
{
    /** @var array<string, array<string, mixed>> $defaults */
    $defaults = config('horizon.defaults');
    /** @var array<string, array<string, mixed>> $production */
    $production = config('horizon.environments.production', []);

    $merged = [];
    foreach ($defaults as $name => $options) {
        $merged[$name] = array_merge($options, $production[$name] ?? []);
    }

    return $merged;
}

/**
 * The worst wait, in seconds, between a push and an idle worker of this
 * supervisor picking it up (ignoring the round trip itself).
 *
 * @param  array<string, mixed>  $options
 */
function idleWakeSeconds(array $options): int
{
    // Horizon's own default when a supervisor names no `sleep`.
    $sleep = (int) ($options['sleep'] ?? (new SupervisorOptions('probe', 'redis'))->sleep);

    // Blocking or not, a pop that comes back empty is followed by `sleep`, and a
    // job pushed during it waits for the end of it.
    return $sleep;
}

it('pops the realtime connection with a bounded blocking wait', function (): void {
    $blockFor = config('queue.connections.redis.block_for');

    expect($blockFor)->toBeInt()
        // 0 is BLPOP with no timeout: a SIGTERM waits for the next job.
        ->and($blockFor)->toBeGreaterThan(0)
        // Horizon's graceful stop waits for the pop to return.
        ->and($blockFor)->toBeLessThanOrEqual(10)
        ->and($blockFor)->toBeLessThan((int) config('queue.connections.redis.retry_after'));
});

it('wakes an idle supervisor-1 worker the moment a broadcast is pushed', function (): void {
    $supervisor = wakeLatencySupervisors()['supervisor-1'];

    expect($supervisor['connection'])->toBe('redis')
        ->and((array) $supervisor['queue'])->toContain('default')
        ->and(idleWakeSeconds($supervisor))->toBe(0);
});

it('never adds a sleep on top of a blocking pop', function (): void {
    $sleeping = [];

    foreach (wakeLatencySupervisors() as $name => $options) {
        $blockFor = config("queue.connections.{$options['connection']}.block_for");

        if (is_int($blockFor) && $blockFor > 0 && idleWakeSeconds($options) !== 0) {
            $sleeping[] = "{$name}: blocks {$blockFor}s on [{$options['connection']}] and then sleeps ".idleWakeSeconds($options).'s';
        }
    }

    expect($sleeping)->toBe([]);
});

it('keeps a sleep on every supervisor whose connection does not block', function (): void {
    // `sleep => 0` on a non-blocking connection is a tight loop of empty pops
    // against Redis — the busy-wait this change must not introduce.
    $spinning = [];

    foreach (wakeLatencySupervisors() as $name => $options) {
        $blockFor = config("queue.connections.{$options['connection']}.block_for");

        if (! (is_int($blockFor) && $blockFor > 0) && idleWakeSeconds($options) === 0) {
            $spinning[] = $name;
        }
    }

    expect($spinning)->toBe([]);
});
