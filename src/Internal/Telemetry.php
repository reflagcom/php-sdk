<?php

declare(strict_types=1);

namespace Reflag\Internal;

use Closure;
use Psr\Clock\ClockInterface;
use Reflag\Contracts\SharedStore;
use Throwable;

/**
 * Buffers events for the current request or job, removes duplicates, and delivers them either
 * directly (per-request driver) or through the shared store's batch buffer (cache driver).
 *
 * Delivery is at-least-once for the cache driver and best-effort for the per-request driver;
 * neither replays a failed per-request POST. Without a delivery function (offline), events are
 * discarded.
 *
 * @internal
 */
final class Telemetry
{
    private const SLOT_TTL = 86400;

    /** A slot that is still missing after this long is treated as lost. */
    private const GAP_GRACE = 30.0;

    private const MAX_SLOTS_PER_DRAIN = 1000;

    /** @var list<array{array, string}> */
    private array $queue = [];

    /** @var array<string, float> In-process dedupe, by canonical hash. */
    private array $seen = [];

    private int $dropped = 0;

    private readonly bool $buffered;

    /**
     * @param (Closure(list<array>): void)|null $deliver Sends one batch; throws FetchError on failure.
     * @param bool                              $buffered Whether to use the shared batch buffer.
     */
    public function __construct(
        private readonly ?Closure $deliver,
        private readonly SharedStore $store,
        private readonly string $prefix,
        bool $buffered,
        private readonly int $batchSize,
        private readonly float $flushInterval,
        private readonly int $maxPendingEvents,
        private readonly int $maxPendingBatches,
        private readonly float $dedupeWindow,
        private readonly ClockInterface $clock,
        private readonly Warnings $warnings,
    ) {
        $this->buffered = $buffered && $deliver !== null;
    }

    /** Whether events are delivered at all (false when offline). */
    public function isEnabled(): bool
    {
        return $this->deliver !== null;
    }

    public function droppedEvents(): int
    {
        return $this->dropped;
    }

    /** Queues an event. Identical events within the dedupe window are sent once. */
    public function enqueue(array $event): void
    {
        if ($this->deliver === null) {
            return;
        }

        $hash = Json::canonicalHash($event);
        $now = $this->now();
        if (isset($this->seen[$hash]) && $now - $this->seen[$hash] < $this->dedupeWindow) {
            return;
        }

        if (count($this->queue) >= $this->maxPendingEvents) {
            $this->dropped++;
            $this->warnings->warn('queue-full', 'Reflag telemetry queue is full; dropping newest event');

            return;
        }

        $this->seen[$hash] = $now;
        if (count($this->seen) > $this->maxPendingEvents) {
            $this->seen = array_slice($this->seen, (int) ($this->maxPendingEvents / 2), null, true);
        }

        $this->queue[] = [$event, $hash];
    }

    /**
     * Delivers the queued events. Runs cross-request dedupe through the shared store first, so
     * the request path never pays for it. Never throws.
     */
    public function flush(bool $drain = true): void
    {
        try {
            $this->deliverQueue($drain);
        } catch (Throwable $error) {
            $this->warnings->warn('flush', 'Reflag telemetry flush failed: {error}', ['error' => $error::class]);
        }
    }

    private function deliverQueue(bool $drain): void
    {
        if ($this->queue === []) {
            if ($this->buffered && $drain) {
                $this->maybeDrain();
            }

            return;
        }

        $queue = $this->queue;
        $this->queue = [];
        $events = [];
        foreach ($queue as [$event, $hash]) {
            if ($this->store->isShared()) {
                try {
                    if (!$this->store->add($this->prefix . 'seen:' . $hash, 1, (int) ceil($this->dedupeWindow))) {
                        continue;
                    }
                } catch (Throwable $error) {
                    $this->warnings->warn('dedupe-store', 'Reflag telemetry dedupe store failed: {error}', ['error' => $error::class]);
                }
            }

            $events[] = $event;
        }

        if ($events === []) {
            return;
        }

        if ($this->buffered) {
            $this->append($events);
            if ($drain) {
                $this->maybeDrain();
            }

            return;
        }

        $this->send($events);
    }

    /**
     * Sends buffered batches from the shared store to Reflag. Returns the number of events sent.
     * Only one process drains at a time; others return immediately. Never throws.
     */
    public function drain(): int
    {
        if (!$this->buffered) {
            return 0;
        }

        $sent = 0;
        $release = null;
        try {
            $release = $this->store->lock($this->prefix . 'events:drain', 120);
            if ($release === null) {
                return 0;
            }

            $cursor = (int) $this->store->get($this->prefix . 'events:cursor');
            $sequence = (int) $this->store->get($this->prefix . 'events:seq');
            $buffer = [];
            $slots = [];
            $last = min($sequence, $cursor + self::MAX_SLOTS_PER_DRAIN);
            for ($slot = $cursor + 1; $slot <= $last; $slot++) {
                $events = $this->store->get($this->prefix . 'events:slot:' . $slot);
                if (!is_array($events)) {
                    if (!$this->gapExpired($slot)) {
                        // A writer may have reserved this slot but not stored it yet.
                        break;
                    }

                    $events = [];
                }

                array_push($buffer, ...$events);
                $slots[] = $slot;
                if (count($buffer) >= $this->batchSize) {
                    if (!$this->sendSlots($buffer, $slots)) {
                        return $sent; // Unsent slots stay in the buffer for the next drain.
                    }

                    $sent += count($buffer);
                    $buffer = [];
                    $slots = [];
                }
            }

            if ($slots !== []) {
                if (!$this->sendSlots($buffer, $slots)) {
                    return $sent;
                }

                $sent += count($buffer);
            }

            $this->store->put($this->prefix . 'events:last-drain', $this->now());
        } catch (Throwable $error) {
            $this->warnings->warn('drain', 'Reflag telemetry drain failed: {error}', ['error' => $error::class]);
        } finally {
            if ($release !== null) {
                $release();
            }
        }

        return $sent;
    }

    /** @param list<array> $events */
    private function append(array $events): void
    {
        try {
            $slot = $this->store->increment($this->prefix . 'events:seq');
            $cursor = (int) $this->store->get($this->prefix . 'events:cursor');
            if ($slot <= $cursor) {
                // The sequence counter was evicted and restarted; move the cursor back so the
                // drainer reads the new slots instead of waiting for the counter to catch up.
                $cursor = $slot - 1;
                $this->store->put($this->prefix . 'events:cursor', $cursor);
            }
            if ($slot - $cursor > $this->maxPendingBatches) {
                $this->dropped += count($events);
                $this->warnings->warn('buffer-full', 'Reflag telemetry buffer is full; dropping newest events. Is `reflag:flush` scheduled?');
                $this->store->put($this->prefix . 'events:slot:' . $slot, [], self::SLOT_TTL);

                return;
            }

            $this->store->put($this->prefix . 'events:slot:' . $slot, $events, self::SLOT_TTL);
        } catch (Throwable $error) {
            $this->warnings->warn('buffer-store', 'Reflag telemetry buffer failed ({error}); sending directly', ['error' => $error::class]);
            $this->send($events);
        }
    }

    private function maybeDrain(): void
    {
        $last = $this->store->get($this->prefix . 'events:last-drain');
        if (!is_numeric($last) || $this->now() - (float) $last >= $this->flushInterval) {
            $this->drain();
        }
    }

    /**
     * @param list<array> $events
     * @param list<int>   $slots
     */
    private function sendSlots(array $events, array $slots): bool
    {
        if ($events !== [] && !$this->post($events)) {
            return false;
        }

        foreach ($slots as $slot) {
            $this->store->delete($this->prefix . 'events:slot:' . $slot);
            $this->store->delete($this->prefix . 'events:gap:' . $slot);
        }

        $this->store->put($this->prefix . 'events:cursor', $slots[count($slots) - 1]);

        return true;
    }

    private function gapExpired(int $slot): bool
    {
        $key = $this->prefix . 'events:gap:' . $slot;
        $now = $this->now();
        $this->store->add($key, $now, self::SLOT_TTL);
        $first = $this->store->get($key);

        return is_numeric($first) && $now - (float) $first >= self::GAP_GRACE;
    }

    /** @param list<array> $events */
    private function send(array $events): void
    {
        foreach (array_chunk($events, $this->batchSize) as $chunk) {
            if (!$this->post($chunk)) {
                $this->dropped += count($chunk);
            }
        }
    }

    /** @param list<array> $events */
    private function post(array $events): bool
    {
        try {
            ($this->deliver)($events);

            return true;
        } catch (FetchError $error) {
            $this->warnings->warn('bulk:' . ($error->status ?? 'network'), 'Failed to send Reflag telemetry: {error}', ['error' => $error->getMessage()]);

            return false;
        } catch (Throwable $error) {
            $this->warnings->warn('bulk:error', 'Failed to send Reflag telemetry: {error}', ['error' => $error::class]);

            return false;
        }
    }

    private function now(): float
    {
        return SystemClock::seconds($this->clock);
    }
}
