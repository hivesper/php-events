<?php

namespace Vesper\Tool\Event;

use Carbon\CarbonInterval;

interface EventStore
{
    /** Call inside the caller's business transaction so event + business change commit together. */
    public function add(RawEvent $event): void;

    /**
     * Claim the next pending event, transitioning it from `pending` to `processing`. Returns null
     * when nothing is due. A worker that dies before calling markProcessed() leaves the row in
     * `processing` — call EventStore::recoverStuckEvents() from a separate cron to recover it.
     */
    public function next(): ?RawEvent;

    public function markProcessed(RawEvent $event): void;

    /** Resets events wedged in `processing` back to `pending`; returns the count recovered. */
    public function recoverStuckEvents(CarbonInterval $olderThan): int;

    /**
     * Deletes `processed` events older than $olderThan together with their audit and redelivery
     * rows; returns the count of events deleted. An event with a redelivery that has not succeeded
     * is kept.
     */
    public function pruneProcessedEvents(
        CarbonInterval $olderThan = new CarbonInterval(days: 30),
        int $batchSize = 1000,
    ): int;
}
