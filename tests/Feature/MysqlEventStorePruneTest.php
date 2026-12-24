<?php

namespace Test\Vesper\Tool\Event\Feature;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Vesper\Tool\Event\Infrastructure\Schema\MysqlEventStoreSchema;
use Vesper\Tool\Event\Infrastructure\Schema\MysqlRedeliverySchema;
use Vesper\Tool\Event\Infrastructure\SqlEventStore;
use Vesper\Tool\Event\RawEvent;
use Vesper\Tool\Event\RawEventStatus;

/**
 * On a small table MySQL scans every row for `DELETE ... WHERE id IN (...)` and locks all of them,
 * which deadlocks with a publisher that still has its transaction open. SQLite can't show this.
 *
 * Requires a MySQL DSN in the EVENTS_MYSQL_DSN env var (with optional EVENTS_MYSQL_USER /
 * EVENTS_MYSQL_PASSWORD). Skipped when unavailable.
 */
class MysqlEventStorePruneTest extends TestCase
{
    private const TABLES = ['event_outbox', 'event_outbox_status', 'event_outbox_redelivery'];

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = self::connect();

        $this->dropTables();
        MysqlEventStoreSchema::create($this->pdo);
        MysqlRedeliverySchema::create($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->dropTables();
        }
    }

    public function test_pruning_does_not_wait_for_a_publisher_with_an_open_transaction(): void
    {
        $store = new SqlEventStore($this->pdo);
        for ($i = 0; $i < 200; $i++) {
            $store->add(self::createEvent(RawEventStatus::processed, CarbonImmutable::now()->subDays(31)));
        }

        $publisher = self::connect();
        $publisher->beginTransaction();
        new SqlEventStore($publisher)->add(self::createEvent(RawEventStatus::pending, CarbonImmutable::now()));

        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $pruned = $store->pruneProcessedEvents(CarbonInterval::days(30));

        $publisher->commit();

        self::assertSame(200, $pruned);
    }

    private static function createEvent(RawEventStatus $status, CarbonImmutable $publishAt): RawEvent
    {
        return RawEvent::retrieve(
            id: RawEvent::create('order.placed', [])->id,
            name: 'order.placed',
            status: $status,
            payload: [],
            createdAt: $publishAt,
            publishAt: $publishAt,
        );
    }

    private static function connect(): PDO
    {
        $dsn = getenv('EVENTS_MYSQL_DSN');

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set EVENTS_MYSQL_DSN to a MySQL DSN to exercise this test.');
        }

        try {
            return new PDO(
                $dsn,
                getenv('EVENTS_MYSQL_USER') ?: null,
                getenv('EVENTS_MYSQL_PASSWORD') ?: null,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
        } catch (PDOException $e) {
            self::markTestSkipped('MySQL unavailable: ' . $e->getMessage());
        }
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
    }
}
