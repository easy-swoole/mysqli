<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\{Client, Config, QueryBuilder};
use EasySwoole\Mysqli\Exception\{Exception, TransactionLostException};
use PHPUnit\Framework\TestCase;

final class StreamingIntegrationTest extends TestCase
{
    private ?Client $client = null;

    protected function setUp(): void
    {
        if (MYSQL_CONFIG['host'] === '') {
            self::markTestSkipped('Set MYSQLI_TEST_* for live checks');
        }
        $this->client = new Client(new Config(MYSQL_CONFIG));
        $this->client->connect();
    }

    protected function tearDown(): void
    {
        $this->client?->close();
    }

    private function createRows(): void
    {
        $this->client->rawQuery('CREATE TEMPORARY TABLE stream_rows (id INT PRIMARY KEY, score INT) ENGINE=InnoDB');
        $this->client->rawQuery('INSERT INTO stream_rows VALUES (1,10),(2,20),(3,30),(4,40)');
    }

    public function testClosingACompletedWriteStreamKeepsTheTransaction(): void
    {
        $this->createRows();
        $connection = $this->client->mysqlClient();
        $connection->begin_transaction();
        $streams = [
            fn() => $this->client->rawIterate('UPDATE stream_rows SET score = score + 1 WHERE id = 1'),
            fn() => $this->client->iterate((new QueryBuilder())->where('id', 2)->update('stream_rows', ['score' => 22])),
        ];
        foreach ($streams as $create) {
            $stream = $create();
            self::assertTrue($stream->isComplete());
            self::assertFalse($connection->isBusy());
            self::assertSame(1, $this->client->getLastAffectRows());
            self::assertSame([], iterator_to_array($stream));
            $stream->close();
            self::assertTrue($connection->inTransaction());
            self::assertFalse($connection->isTransactionLost());
        }
        self::assertTrue($connection->rollback());
        self::assertSame([['score' => 10]], $this->client->rawQuery('SELECT score FROM stream_rows WHERE id = 1'));
    }

    public function testTextAndPreparedStreamsPreserveConnectionAndStatementReuse(): void
    {
        $this->createRows();
        $notifications = [];
        $this->client->onQuery(static function ($result) use (&$notifications): void {
            $notifications[] = $result;
        });
        $builder = (new QueryBuilder())->orderByAsc('id')->get('stream_rows', null, 'id,score');
        $stream = $this->client->iterate($builder);
        self::assertTrue($this->client->mysqlClient()->isBusy());
        self::assertSame([1, 2, 3, 4], array_column(iterator_to_array($stream), 'id'));
        self::assertTrue($stream->isComplete());
        self::assertFalse($this->client->mysqlClient()->isBusy());
        self::assertSame(4, $this->client->getLastAffectRows());
        self::assertSame([true], $notifications);

        $statement = $this->client->prepare('SELECT id FROM stream_rows WHERE id > ? ORDER BY id');
        try {
            self::assertSame([3, 4], array_column(iterator_to_array($statement->iterate([2])), 'id'));
            self::assertSame([['id' => 4]], $statement->execute([3]));
        } finally {
            $statement->close();
        }
        self::assertSame([['value' => 1]], iterator_to_array($this->client->rawIterate('SELECT 1 AS value')));
    }

    public function testCompleteServerErrorInAStreamKeepsTheTransactionUsable(): void
    {
        $connection = $this->client->mysqlClient();
        $calls = 0;
        $this->client->onQuery(static function () use (&$calls): void { $calls++; });
        $sql = "SELECT IF(id=1, 'ok', JSON_EXTRACT(CONCAT('bad', id), '$')) AS value"
            . ' FROM (SELECT 1 AS id UNION ALL SELECT 2) s';
        self::assertTrue($connection->begin_transaction());
        try {
            foreach ([fn() => $this->client->rawIterate($sql),
                fn() => $this->client->iterate((new QueryBuilder())->raw($sql))] as $start) {
                $stream = $start();
                $rows = [];
                try {
                    foreach ($stream as $row) { $rows[] = $row; }
                    self::fail('Expected MySQL JSON error');
                } catch (Exception $error) {
                    self::assertSame(3141, $error->getCode());
                }
                self::assertSame([['value' => 'ok']], $rows);
                self::assertTrue($stream->isClosed());
                self::assertFalse($stream->isComplete());
                self::assertFalse($connection->isBusy());
                self::assertTrue($connection->inTransaction());
                self::assertFalse($connection->isTransactionLost());
                self::assertTrue($this->client->ping());
                self::assertNull($this->client->getLastAffectRows());
            }
            self::assertSame(0, $calls);
        } finally {
            $connection->rollback();
        }
    }

    public function testEarlyStreamExitPreservesTransactionLostProtection(): void
    {
        $connection = $this->client->mysqlClient();
        $connection->begin_transaction();
        $stream = $this->client->rawIterate('SELECT 1 AS id UNION ALL SELECT 2');
        foreach ($stream as $row) {
            self::assertSame(1, $row['id']);
            break;
        }
        self::assertTrue($stream->isClosed());
        self::assertFalse($stream->isComplete());
        self::assertTrue($connection->isTransactionLost());
        try {
            $this->client->rawQuery('SELECT 1');
            self::fail('Lost transaction must block reuse');
        } catch (TransactionLostException $error) {
            self::assertNotEmpty($error->getMessage());
        }

        $this->client->close();
        $this->client->connect();
        self::assertSame([['value' => 1]], $this->client->rawQuery('SELECT 1 AS value'));
    }
}
