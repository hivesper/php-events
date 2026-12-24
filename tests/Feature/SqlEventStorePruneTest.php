<?php

namespace Test\Vesper\Tool\Event\Feature;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vesper\Tool\Event\Infrastructure\Redelivery\SqlRedeliveryStore;
use Vesper\Tool\Event\Infrastructure\Schema\SqliteEventStoreSchema;
use Vesper\Tool\Event\Infrastructure\Schema\SqliteRedeliverySchema;
use Vesper\Tool\Event\Infrastructure\SqlEventStore;
use Vesper\Tool\Event\RawEvent;
use Vesper\Tool\Event\RawEventStatus;
use Vesper\Tool\Event\Redelivery\Redelivery;
use Vesper\Tool\Event\Redelivery\RedeliveryStatus;

class SqlEventStorePruneTest extends TestCase
{
    private PDO $pdo;
    private SqlEventStore $store;

    protected function setUp(): void
    {
        CarbonImmutable::setTestNow('2026-12-24 12:00:00');

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        SqliteEventStoreSchema::create($this->pdo);
        SqliteRedeliverySchema::create($this->pdo);

        $this->store = new SqlEventStore($this->pdo);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
    }

    public function test_deletes_an_old_processed_event_with_its_status_and_redelivery_rows(): void
    {
        $old = $this->givenEvent(RawEventStatus::processed, daysOld: 31);
        $this->givenRedelivery($old, RedeliveryStatus::Succeeded);
        $recent = $this->givenEvent(RawEventStatus::processed, daysOld: 29);
        $this->givenRedelivery($recent, RedeliveryStatus::Succeeded);

        $pruned = $this->store->pruneProcessedEvents(CarbonInterval::days(30));

        self::assertSame(1, $pruned);
        self::assertSame(
            ['event_outbox' => [$recent->id], 'event_outbox_status' => [$recent->id], 'event_outbox_redelivery' => [$recent->id]],
            $this->eventIdsPerTable(),
        );
    }

    public function test_keeps_an_event_that_is_exactly_as_old_as_the_given_age(): void
    {
        $event = $this->givenEvent(RawEventStatus::processed, daysOld: 30);

        self::assertSame(0, $this->store->pruneProcessedEvents(CarbonInterval::days(30)));
        self::assertSame([$event->id], $this->eventIdsPerTable()['event_outbox']);
    }

    public function test_counts_the_age_of_a_scheduled_event_from_the_moment_it_was_due(): void
    {
        $event = $this->givenEvent(RawEventStatus::processed, daysOld: 29, createdDaysAgo: 60);

        self::assertSame(0, $this->store->pruneProcessedEvents(CarbonInterval::days(30)));
        self::assertSame([$event->id], $this->eventIdsPerTable()['event_outbox']);
    }

    public function test_deletes_events_older_than_30_days_by_default(): void
    {
        $this->givenEvent(RawEventStatus::processed, daysOld: 31);
        $recent = $this->givenEvent(RawEventStatus::processed, daysOld: 29);

        self::assertSame(1, $this->store->pruneProcessedEvents());
        self::assertSame([$recent->id], $this->eventIdsPerTable()['event_outbox']);
    }

    #[DataProvider('unfinishedEventStatuses')]
    public function test_keeps_an_old_event_that_is_not_processed(RawEventStatus $status): void
    {
        $event = $this->givenEvent($status, daysOld: 365);

        self::assertSame(0, $this->store->pruneProcessedEvents(CarbonInterval::days(30)));
        self::assertSame([$event->id], $this->eventIdsPerTable()['event_outbox']);
    }

    /** @return array<string, array{RawEventStatus}> */
    public static function unfinishedEventStatuses(): array
    {
        return [
            'pending' => [RawEventStatus::pending],
            'processing' => [RawEventStatus::processing],
        ];
    }

    #[DataProvider('unsuccessfulRedeliveryStatuses')]
    public function test_keeps_all_rows_of_an_event_with_a_listener_that_has_not_succeeded(RedeliveryStatus $status): void
    {
        $event = $this->givenEvent(RawEventStatus::processed, daysOld: 365);
        $this->givenRedelivery($event, RedeliveryStatus::Succeeded, listener: 'App\\Succeeded');
        $this->givenRedelivery($event, $status, listener: 'App\\Unsuccessful');

        self::assertSame(0, $this->store->pruneProcessedEvents(CarbonInterval::days(30)));
        self::assertSame(
            [
                'event_outbox' => [$event->id],
                'event_outbox_status' => [$event->id],
                'event_outbox_redelivery' => [$event->id, $event->id],
            ],
            $this->eventIdsPerTable(),
        );
    }

    /** @return array<string, array{RedeliveryStatus}> */
    public static function unsuccessfulRedeliveryStatuses(): array
    {
        return [
            'still to be retried' => [RedeliveryStatus::PendingRetry],
            'being retried' => [RedeliveryStatus::Dispatching],
            'failed for good' => [RedeliveryStatus::Failed],
        ];
    }

    #[DataProvider('eventCounts')]
    public function test_deletes_everything_when_there_is_more_than_one_batch(int $events): void
    {
        for ($i = 0; $i < $events; $i++) {
            $this->givenEvent(RawEventStatus::processed, daysOld: 31 + $i);
        }

        self::assertSame($events, $this->store->pruneProcessedEvents(CarbonInterval::days(30), batchSize: 2));
        self::assertSame(
            ['event_outbox' => [], 'event_outbox_status' => [], 'event_outbox_redelivery' => []],
            $this->eventIdsPerTable(),
        );
    }

    /** @return array<string, array{int}> */
    public static function eventCounts(): array
    {
        return [
            'last batch is full' => [4],
            'last batch is not full' => [5],
        ];
    }

    public function test_a_failing_batch_is_rolled_back_and_earlier_batches_stay_deleted(): void
    {
        $this->givenEvent(RawEventStatus::processed, daysOld: 33);
        $failing = $this->givenEvent(RawEventStatus::processed, daysOld: 32);
        $this->pdo->exec(
            <<<SQL
                CREATE TRIGGER refuse_delete BEFORE DELETE ON event_outbox WHEN OLD.id = '{$failing->id}'
                BEGIN SELECT RAISE(ABORT, 'refused'); END
                SQL,
        );

        try {
            $this->store->pruneProcessedEvents(CarbonInterval::days(30), batchSize: 1);
            self::fail('Expected the delete to fail.');
        } catch (PDOException $e) {
            self::assertStringContainsString('refused', $e->getMessage());
        }

        self::assertFalse($this->pdo->inTransaction());
        self::assertSame(
            ['event_outbox' => [$failing->id], 'event_outbox_status' => [$failing->id], 'event_outbox_redelivery' => []],
            $this->eventIdsPerTable(),
        );
    }

    public function test_deletes_from_the_schema_qualified_tables(): void
    {
        $this->pdo->exec("ATTACH DATABASE ':memory:' AS platform");
        foreach (['event_outbox', 'event_outbox_status', 'event_outbox_redelivery'] as $table) {
            $this->pdo->exec("CREATE TABLE platform.{$table} AS SELECT * FROM main.{$table}");
            $this->pdo->exec("DROP TABLE main.{$table}");
        }
        $this->store = new SqlEventStore($this->pdo, schema: 'platform');
        $this->givenEvent(RawEventStatus::processed, daysOld: 31);

        self::assertSame(1, $this->store->pruneProcessedEvents(CarbonInterval::days(30)));
        self::assertSame([], $this->eventIdsPerTable()['event_outbox']);
    }

    public function test_refuses_a_batch_size_below_one(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('batchSize must be at least 1, got 0'));

        $this->store->pruneProcessedEvents(CarbonInterval::days(30), batchSize: 0);
    }

    private function givenEvent(RawEventStatus $status, int $daysOld, ?int $createdDaysAgo = null): RawEvent
    {
        $event = RawEvent::retrieve(
            id: uniqid(),
            name: 'order.placed',
            status: $status,
            payload: [],
            createdAt: CarbonImmutable::now()->subDays($createdDaysAgo ?? $daysOld),
            publishAt: CarbonImmutable::now()->subDays($daysOld),
        );
        $this->store->add($event);

        return $event;
    }

    private function givenRedelivery(RawEvent $event, RedeliveryStatus $status, string $listener = 'App\\Listener'): void
    {
        new SqlRedeliveryStore($this->pdo)->schedule(Redelivery::retrieve(
            event: $event,
            listener: $listener,
            status: $status,
            attemptNumber: 1,
            nextRetryAt: CarbonImmutable::now(),
            lastError: RuntimeException::class . ': boom',
            createdAt: CarbonImmutable::now(),
            updatedAt: CarbonImmutable::now(),
        ));
    }

    /** @return array<string, list<string>> */
    private function eventIdsPerTable(): array
    {
        $ids = [];

        foreach (['event_outbox' => 'id', 'event_outbox_status' => 'event_id', 'event_outbox_redelivery' => 'event_id'] as $table => $column) {
            $stmt = $this->pdo->query("SELECT {$column} FROM {$table} ORDER BY {$column}");
            self::assertNotFalse($stmt);
            /** @var list<string> $found */
            $found = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $ids[$table] = $found;
        }

        return $ids;
    }
}
