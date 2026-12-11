<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\{Client, Config, QueryBuilder};
use EasySwoole\Mysqli\Exception\{Exception, TransactionLostException};
use EasySwoole\Mysqli\Protocol\{Connection, PacketStream};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\{CanceledException, Channel, Socket};
use Swoole\Coroutine\TimeoutException as CoroutineTimeoutException;

final class CancellationIntegrationTest extends TestCase
{
    private ?Client $client = null;
    private ?Client $observer = null;

    protected function setUp(): void
    {
        if (MYSQL_CONFIG['host'] === '') {
            self::markTestSkipped('Set MYSQLI_TEST_* for live cancellation checks');
        }
    }

    protected function tearDown(): void
    {
        $this->client?->close();
        $this->observer?->close();
    }

    #[DataProvider('cancelledQueries')]
    public function testCancelledQueryInvalidatesSession(string $mode, bool $compressed, bool $transaction, string $interruption): void
    {
        $this->connect($compressed);
        $connection = $this->client->mysqlClient();
        $socket = $this->socket($connection);
        $connectionId = $this->client->rawQuery('SELECT CONNECTION_ID() AS id')[0]['id'];
        $oldStatement = $connection->prepare('SELECT ? AS value');
        $waitingStatement = $mode === 'statement' ? $this->client->prepare('SELECT SLEEP(?) AS pause, ? AS value') : null;
        if ($transaction) {
            $connection->begin_transaction();
            self::assertTrue($connection->inTransaction());
        }
        $notifications = 0;
        $this->client->onQuery(static function () use (&$notifications): void { $notifications++; });
        $finished = new Channel(1);
        $target = Coroutine::create(function () use ($mode, $waitingStatement, $finished, $interruption): void {
            try {
                if ($interruption === 'time_limit') { Coroutine::setTimeLimit(1); }
                match ($mode) {
                    'text' => $this->client->rawQuery('SELECT SLEEP(4) AS pause, 99 AS value'),
                    'connection' => $this->client->mysqlClient()->query('SELECT SLEEP(4) AS pause, 99 AS value'),
                    'builder' => $this->client->query((new QueryBuilder())->raw('SELECT SLEEP(?) AS pause, ? AS value', [4, 99])),
                    'statement' => $waitingStatement->execute([4, 99]),
                    'text stream' => iterator_to_array($this->client->rawIterate('SELECT SLEEP(4) AS pause, 99 AS value')),
                    'prepared stream' => iterator_to_array($this->client->iterate((new QueryBuilder())->raw('SELECT SLEEP(?) AS pause, ? AS value', [4, 99]))),
                };
                $finished->push(null);
            } catch (\Throwable $error) { $finished->push($error); }
        });
        try {
            // 从服务端确认目标 SQL 已在执行，避免固定睡眠取消到 prepare 或业务代码。
            $this->waitUntilSleeping($connectionId);
        } finally {
            if ($interruption !== 'time_limit') {
                self::assertTrue($interruption === 'exception' ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
            }
        }
        $error = $finished->pop(3.0);
        self::assertInstanceOf(match ($interruption) {
            'default' => Exception::class,
            'exception' => CanceledException::class,
            'time_limit' => CoroutineTimeoutException::class,
        }, $error);
        self::assertNull($error->getPrevious());
        self::assertTrue($socket->isClosed());
        self::assertFalse($connection->isConnected());
        self::assertFalse($connection->isBusy());
        self::assertFalse($connection->isCompressionEnabled());
        self::assertFalse($connection->isTlsEnabled());
        self::assertSame($transaction, $connection->isTransactionLost());
        self::assertSame(0, $notifications);
        try {
            $this->client->rawQuery('SELECT 1');
            self::fail('The cancelled session must reject queries');
        } catch (Exception $failure) {
            if ($transaction) {
                self::assertInstanceOf(TransactionLostException::class, $failure);
                self::assertNull($failure->getPrevious());
                self::assertSame($error::class, $failure->getCauseClass());
                self::assertSame($error->getCode(), $failure->getCauseCode());
                self::assertSame($error->getMessage(), $failure->getCauseMessage());
                self::assertNotNull($failure->getLostAt());
            }
            else { self::assertStringContainsString('call connect() first', $failure->getMessage()); }
        }
        if ($transaction) {
            foreach ([fn() => $connection->connect(), fn() => $connection->commit(), fn() => $connection->rollback()] as $operation) {
                try { $operation(); self::fail('A lost transaction requires explicit close'); }
                catch (TransactionLostException $failure) {
                    self::assertNull($failure->getPrevious());
                    self::assertSame($error::class, $failure->getCauseClass());
                    self::assertSame($error->getCode(), $failure->getCauseCode());
                    self::assertSame($error->getMessage(), $failure->getCauseMessage());
                    self::assertNotNull($failure->getLostAt());
                }
            }
        }

        // 复用同一个 Connection 对象建立新会话，验证旧语句的代次检查。
        $connection->close();
        self::assertFalse($connection->isTransactionLost());
        $connection->connect();
        self::assertSame($connection, $this->client->mysqlClient());
        self::assertNotSame($connectionId, $this->client->rawQuery('SELECT CONNECTION_ID() AS id')[0]['id']);
        try {
            $oldStatement->execute([7]);
            self::fail('The old statement must not execute in the new session');
        } catch (\LogicException $failure) {
            self::assertStringContainsString('expired MySQL session', $failure->getMessage());
        } finally {
            $oldStatement->close();
            $waitingStatement?->close();
        }
        self::assertTrue($this->client->ping());
        self::assertSame([['value' => 99]], $this->client->rawQuery('SELECT 99 AS value'));
        self::assertSame([['value' => 101]], $this->client->query((new QueryBuilder())->raw('SELECT ? AS value', [101])));
        self::assertSame($compressed, $connection->isCompressionEnabled());
    }

    public static function cancelledQueries(): array
    {
        $interruptions = [];
        if (class_exists(CanceledException::class)) { $interruptions[] = 'exception'; }
        if (class_exists(CoroutineTimeoutException::class)) { $interruptions[] = 'time_limit'; }
        $cases = [];
        foreach ([false, true] as $compressed) {
            $transport = $compressed ? 'compressed' : 'uncompressed';
            $cases["{$transport} default cancellation"] = ['text', $compressed, false, 'default'];
            foreach ($interruptions as $interruption) {
                foreach (['text', 'connection', 'builder', 'statement', 'text stream', 'prepared stream'] as $mode) {
                    $cases["{$transport} {$mode} {$interruption}"] = [$mode, $compressed, false, $interruption];
                }
                $cases["{$transport} transaction {$interruption}"] = ['text', $compressed, true, $interruption];
                $cases["{$transport} prepared transaction {$interruption}"] = ['statement', $compressed, true, $interruption];
                $cases["{$transport} text stream transaction {$interruption}"] = ['text stream', $compressed, true, $interruption];
                $cases["{$transport} prepared stream transaction {$interruption}"] = ['prepared stream', $compressed, true, $interruption];
            }
        }
        return $cases;
    }

    #[DataProvider('businessWaits')]
    public function testBusinessWaitCancellationKeepsSessionUsable(bool $compressed, bool $inCallback, string $interruption): void
    {
        $this->connect($compressed);
        $connection = $this->client->mysqlClient();
        $socket = $this->socket($connection);
        $connectionId = $this->client->rawQuery('SELECT CONNECTION_ID() AS id')[0]['id'];
        $ready = new Channel(1);
        $finished = new Channel(1);
        $wait = static function () use ($ready, $interruption): void {
            if ($interruption === 'time_limit') { Coroutine::setTimeLimit(1); }
            $ready->push(true);
            (new Channel(1))->pop(10.0);
        };
        if ($inCallback) {
            $this->client->onQuery(static function ($result) use ($wait): void {
                self::assertSame([['value' => 17]], $result);
                $wait();
            });
        }
        $target = Coroutine::create(function () use ($inCallback, $wait, $finished): void {
            try {
                self::assertSame([['value' => 17]], $this->client->query((new QueryBuilder())->raw('SELECT ? AS value', [17])));
                if (!$inCallback) { $wait(); }
                $finished->push(null);
            } catch (\Throwable $error) { $finished->push($error); }
        });
        self::assertTrue($ready->pop(2.0));
        if ($interruption !== 'time_limit') {
            $cancelled = new Channel(1);
            \Swoole\Event::defer(static function () use ($cancelled, $target, $interruption): void {
                $cancelled->push($interruption === 'exception' ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
            });
            self::assertTrue($cancelled->pop(2.0));
        }
        $error = $finished->pop(3.0);
        if ($interruption === 'default') { self::assertNull($error); }
        else {
            self::assertInstanceOf($interruption === 'time_limit' ? CoroutineTimeoutException::class : CanceledException::class, $error);
            self::assertNull($error->getPrevious());
        }
        self::assertFalse($socket->isClosed());
        self::assertTrue($connection->isConnected());
        self::assertFalse($connection->isBusy());
        self::assertFalse($connection->isTransactionLost());
        $this->client->onQuery(static function (): void {});
        self::assertSame($connectionId, $this->client->rawQuery('SELECT CONNECTION_ID() AS id')[0]['id']);
        self::assertTrue($this->client->ping());
        self::assertSame([['value' => 99]], $this->client->rawQuery('SELECT 99 AS value'));
        self::assertSame([['value' => 101]], $this->client->query((new QueryBuilder())->raw('SELECT ? AS value', [101])));
    }

    public static function businessWaits(): array
    {
        $cases = [];
        foreach ([false, true] as $compressed) {
            foreach ([false, true] as $inCallback) {
                $name = ($compressed ? 'compressed ' : 'uncompressed ') . ($inCallback ? 'callback' : 'consumer');
                $cases["{$name} default cancellation"] = [$compressed, $inCallback, 'default'];
                if (class_exists(CanceledException::class)) {
                    $cases["{$name} exception cancellation"] = [$compressed, $inCallback, 'exception'];
                }
                if (class_exists(CoroutineTimeoutException::class)) {
                    $cases["{$name} execution time limit"] = [$compressed, $inCallback, 'time_limit'];
                }
            }
        }
        return $cases;
    }

    #[DataProvider('compressionModes')]
    public function testServerSqlErrorKeepsSessionUsable(bool $compressed): void
    {
        $this->connect($compressed);
        $connection = $this->client->mysqlClient();
        $socket = $this->socket($connection);
        foreach ([fn() => $this->client->rawQuery('SELECT missing_column FROM (SELECT 1 AS value) AS source'),
            fn() => $this->client->query((new QueryBuilder())->raw('SELECT missing_column FROM (SELECT 1 AS value) AS source'))] as $operation) {
            try { $operation(); self::fail('Expected a server SQL error'); }
            catch (Exception $error) { self::assertSame(1054, $error->getCode()); }
            self::assertFalse($socket->isClosed());
            self::assertTrue($connection->isConnected());
            self::assertSame([['value' => 99]], $this->client->rawQuery('SELECT 99 AS value'));
        }
    }

    public static function compressionModes(): array
    {
        return ['uncompressed' => [false], 'compressed' => [true]];
    }

    private function connect(bool $compressed): void
    {
        $options = array_replace(MYSQL_CONFIG, ['compress' => $compressed, 'timeout' => 10.0, 'maxConnectTime' => 5.0]);
        $this->client = new Client(new Config($options));
        $this->observer = new Client(new Config(array_replace($options, ['compress' => false])));
        $this->client->connect();
        $this->observer->connect();
        self::assertSame($compressed, $this->client->mysqlClient()->isCompressionEnabled());
    }

    private function waitUntilSleeping(int $connectionId): void
    {
        $until = microtime(true) + 2.0;
        do {
            foreach ($this->observer->rawQuery('SHOW FULL PROCESSLIST') as $process) {
                if ($process['Id'] === $connectionId && $process['State'] === 'User sleep') { return; }
            }
            Coroutine::sleep(0.005);
        } while (microtime(true) < $until);
        self::fail('The server did not confirm the query was sleeping');
    }

    private function socket(Connection $connection): Socket
    {
        $stream = (new \ReflectionProperty(Connection::class, 'stream'))->getValue($connection);
        return (new \ReflectionProperty(PacketStream::class, 'socket'))->getValue($stream);
    }
}
