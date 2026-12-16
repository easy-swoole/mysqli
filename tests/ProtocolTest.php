<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\Client;
use EasySwoole\Mysqli\Transaction\TransactionStartFlags;
use EasySwoole\Mysqli\Transaction\TransactionCompletionFlags;
use EasySwoole\Mysqli\Config;
use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\Mysqli\Protocol\{Connection, PacketStream};
use EasySwoole\Mysqli\Exception\{Exception, ProtocolException, TimeoutException};
use EasySwoole\Mysqli\Tests\Support\FakeMysqlServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;

final class ProtocolTest extends TestCase
{
    use FakeMysqlServer;

    #[DataProvider('ownedStatementModes')]
    public function testBuilderTransactionCommandsUseTheTextProtocol(bool $streamed): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach (['commit', 'rollback'] as $completion) {
                self::assertSame("\x03start transaction", self::receivePacket($peer)[1]);
                self::sendPacket($peer, self::ok(3), 1);
                self::assertSame("\x03" . $completion, self::receivePacket($peer)[1]);
                self::sendPacket($peer, self::ok(), 1);
            }
            self::assertSame("\x01", self::receivePacket($peer)[1]);
            $peer->close();
        });
        $client->connect();
        $states = [];
        $client->onQuery(static function ($result, Client $client) use (&$states): void {
            self::assertTrue($result);
            self::assertSame(0, $client->getLastInsertId());
            self::assertSame(0, $client->getLastAffectRows());
            $states[] = $client->mysqlClient()->inTransaction();
        });
        $builder = new QueryBuilder();
        try {
            foreach (['startTransaction', 'commit', 'startTransaction', 'rollback'] as $operation) {
                $builder->{$operation}();
                if ($streamed) {
                    $stream = $client->iterate($builder);
                    self::assertTrue($stream->isComplete());
                    self::assertSame([], iterator_to_array($stream));
                    $stream->close();
                } else {
                    self::assertTrue($client->query($builder));
                }
                self::assertFalse($client->mysqlClient()->isBusy());
            }
            self::assertSame([true, false, true, false], $states);
        } finally { $client->close(); }
        $this->assertServerCompleted($completed);
    }

    public function testEmptyAuthenticationSwitchScrambleStopsBeforeResponse(): void
    {
        [$client, $done, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::sendPacket($peer, self::handshake(), 0);
            self::receivePacket($peer);
            self::sendPacket($peer, "\xfecaching_sha2_password\0\0", 2);
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $config->setPassword('test-password');
        try {
            $client->connect();
            self::fail('Expected an invalid authentication switch');
        } catch (ProtocolException $error) {
            self::assertNull($client->mysqlClient());
        }
        $this->assertServerCompleted($done);
    }

    #[TestWith([1, 0, 'bad'])]
    #[TestWith([0, 1, "\xfe\0"])]
    public function testInvalidPrepareTerminatorsInvalidateSession(int $params, int $columns, string $end): void
    {
        [$client, $done] = $this->fakeServer(static function (Socket $listener) use ($params, $columns, $end): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, "\0" . pack('VvvCv', 7, $columns, $params, 0, 0), 1);
            self::sendPacket($peer, self::column('n', 8), 2);
            self::sendPacket($peer, $end, 3);
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $client->connect();
        try {
            $client->prepare($params ? 'DO ?' : 'SELECT 1 AS n');
            self::fail('Invalid metadata must not return a statement');
        } catch (ProtocolException) {
            self::assertFalse($client->mysqlClient()->isConnected());
            self::assertFalse($client->mysqlClient()->isBusy());
        }
        $this->assertServerCompleted($done);
    }

    #[DataProvider('queryEntrances')]
    public function testMoreResultsClosesSessionBeforeReportingSuccess(string $entrance): void
    {
        $prepared = $entrance === 'query' || $entrance === 'iterate';
        [$client, $done] = $this->fakeServer(static function (Socket $listener) use ($prepared): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            if ($prepared) {
                self::receivePacket($peer);
                self::sendPreparedMetadata($peer, 7, 0, 'id', 8);
            }
            self::receivePacket($peer);
            if ($prepared) {
                self::sendResultHeader($peer, 'id', 8, true);
                self::sendPacket($peer, self::eof(0x000b), 4);
            } else {
                self::sendPacket($peer, self::ok(0x000b), 1);
            }
            // 第一个结果尚有后续响应，不能再发送语句关闭命令或新查询。
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $client->connect();
        $client->onQuery(static function (): void { self::fail('Unexpected success callback'); });
        try {
            $result = $client->{$entrance}($prepared ? (new QueryBuilder())->raw('SELECT 1 AS id') : 'DO 1');
            if ($result instanceof \Traversable) { iterator_to_array($result); }
            self::fail('Expected a protocol error for multiple results');
        } catch (ProtocolException $error) {
            self::assertStringContainsString('Multiple results', $error->getMessage());
            self::assertFalse($client->mysqlClient()->isConnected());
            self::assertTrue($client->mysqlClient()->isTransactionLost());
            self::assertFalse($client->mysqlClient()->isBusy());
            self::assertNull($client->getLastAffectRows());
        }
        $this->assertServerCompleted($done);
    }

    public function testPublicKeyErrorsKeepTheServerCodeAndMessage(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::sendPacket($peer, str_replace('mysql_native_password', 'caching_sha2_password', self::handshake()), 0);
            self::receivePacket($peer);
            self::sendPacket($peer, "\x01\x04", 2);
            self::assertSame("\x02", self::receivePacket($peer)[1]);
            self::sendPacket($peer, "\xff" . pack('v', 1045) . '#28000RSA key request rejected', 4);
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $config->setPassword('test-password');
        try {
            $client->connect();
            self::fail('Expected the server public-key error');
        } catch (Exception $error) {
            self::assertSame(1045, $error->getCode());
            self::assertSame('public key: RSA key request rejected', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertNull($client->mysqlClient());
        } finally { $client->close(); }
        $this->assertServerCompleted($completed);
    }

    #[DataProvider('queryEntrances')]
    public function testEmptyColumnTerminatorsFailWithoutPublishingMetadata(string $entrance): void
    {
        $prepared = $entrance === 'query' || $entrance === 'iterate';
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($prepared): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            if ($prepared) {
                self::receivePacket($peer);
                self::sendPreparedMetadata($peer, 7, 0, 'id', 8);
            }
            self::receivePacket($peer);
            self::sendPacket($peer, "\x01", 1);
            self::sendPacket($peer, self::column('id', 8), 2);
            self::sendPacket($peer, '', 3);
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $client->connect();
        $client->onQuery(static function (): void { self::fail('Malformed responses must not notify success'); });
        try {
            $argument = $prepared ? (new QueryBuilder())->raw('SELECT 1 AS id') : 'SELECT 1 AS id';
            $client->{$entrance}($argument);
            self::fail('Expected the malformed column terminator');
        } catch (ProtocolException $error) {
            self::assertSame('Malformed result-set column terminator', $error->getMessage());
            self::assertFalse($client->mysqlClient()->isConnected());
            self::assertFalse($client->mysqlClient()->isBusy());
            self::assertNull($client->getLastInsertId());
            self::assertNull($client->getLastAffectRows());
        } finally { $client->close(); }
        $this->assertServerCompleted($completed);
    }

    public static function queryEntrances(): array
    {
        return ['text' => ['rawQuery'], 'prepared' => ['query'],
            'text stream' => ['rawIterate'], 'prepared stream' => ['iterate']];
    }

    #[DataProvider('ownedStatementModes')]
    public function testStatementCleanupFailureDoesNotPublishSuccessfulMetadata(bool $streamed): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($streamed): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            if ($streamed) {
                self::sendPreparedMetadata($peer, 7, 0, 'id', 8);
            } else {
                self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
            }
            self::receivePacket($peer);
            $response = $streamed
                ? self::classicPacket("\x01", 1) . self::classicPacket(self::column('id', 8), 2)
                    . self::classicPacket(self::eof(), 3) . self::classicPacket("\0\0" . pack('P', 17), 4)
                    . self::classicPacket(self::eof(), 5)
                : self::classicPacket("\0\x01\x11\x02\0\0\0", 1);
            self::assertSame(strlen($response), $peer->sendAll($response, 1.0));
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $stream = (new \ReflectionProperty(Connection::class, 'stream'))->getValue($connection);
        $socketProperty = new \ReflectionProperty(PacketStream::class, 'socket');
        $transport = $socketProperty->getValue($stream);
        $socket = $this->createMock(Socket::class);
        $socket->method('recvAll')->willReturnCallback($transport->recvAll(...));
        $socket->method('isClosed')->willReturnCallback($transport->isClosed(...));
        $socket->method('close')->willReturnCallback($transport->close(...));
        $cleanupAttempted = false;
        $socket->method('sendAll')->willReturnCallback(static function (string $data, float $timeout) use ($transport, $socket, $connection, $client, &$cleanupAttempted): int|false {
            if (substr($data, 4, 1) === "\x19") {
                self::assertSame(self::classicPacket("\x19" . pack('V', 7), 0), $data);
                self::assertSame(1, $connection->affected_rows);
                self::assertNull($client->getLastAffectRows());
                // 响应已完整读取；仅在释放语句时关闭写方向，消除远端 RST 的时序竞争。
                self::assertTrue($transport->shutdown(STREAM_SHUT_WR));
                $cleanupAttempted = true;
            }
            $written = $transport->sendAll($data, $timeout);
            $socket->errCode = $transport->errCode;
            $socket->errMsg = $transport->errMsg;
            return $written;
        });
        $socketProperty->setValue($stream, $socket);
        $client->onQuery(static function (): void { self::fail('Failed statement cleanup must not notify success'); });
        try {
            if ($streamed) {
                iterator_to_array($client->iterate((new QueryBuilder())->raw('SELECT 17 AS id')));
            } else {
                $client->query((new QueryBuilder())->raw('INSERT INTO records (value) VALUES (1)'));
            }
            self::fail('Expected statement cleanup failure');
        } catch (Exception $error) {
            self::assertStringContainsString('close statement failed', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertTrue($cleanupAttempted);
            self::assertTrue($transport->isClosed());
            self::assertFalse($client->mysqlClient()->isConnected());
            self::assertNull($client->getLastInsertId());
            self::assertNull($client->getLastAffectRows());
        } finally { $client->close(); }
        $this->assertServerCompleted($completed);
    }

    public static function ownedStatementModes(): array
    {
        return ['buffered' => [false], 'streamed' => [true]];
    }

    public function testObserverFailureKeepsPublishedMetadataAndClosedStatement(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
            self::receivePacket($peer);
            self::sendPacket($peer, "\0\x01\x11\x02\0\0\0", 1);
            self::assertSame("\x19" . pack('V', 7), self::receivePacket($peer)[1]);
            self::assertSame("\x0e", self::receivePacket($peer)[1]);
            self::sendPacket($peer, self::ok(), 1);
            self::assertSame("\x01", self::receivePacket($peer)[1]);
            $peer->close();
        });
        $client->connect();
        $original = new \RuntimeException('observer failed');
        $client->onQuery(static function ($result, Client $client) use ($original): void {
            self::assertTrue($result);
            self::assertSame(17, $client->getLastInsertId());
            self::assertSame(1, $client->getLastAffectRows());
            throw $original;
        });
        try {
            try {
                $client->query((new QueryBuilder())->raw('INSERT INTO records (value) VALUES (1)'));
                self::fail('Expected the observer error');
            } catch (\RuntimeException $error) { self::assertSame($original, $error); }
            self::assertSame(17, $client->getLastInsertId());
            self::assertSame(1, $client->getLastAffectRows());
            self::assertTrue($client->ping());
        } finally { $client->close(); }
        $this->assertServerCompleted($completed);
    }

    public function testExecuteUsesTheDeadlineAlreadySpentOnPrepare(): void
    {
        $builder = (new QueryBuilder())->raw('SELECT ? AS id', [42]);
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($builder): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $prepare] = self::receivePacket($peer);
            self::assertSame("\x16SELECT ? AS id", $prepare);
            $builder->raw('SELECT ? AS id, ? AS other', [2, 3]);
            Coroutine::sleep(0.25);
            self::sendPreparedMetadata($peer, 7, 1, 'id', 8);
            [, $execute] = self::receivePacket($peer);
            self::assertSame("\x17" . pack('V', 7), substr($execute, 0, 5));
            self::assertSame(42, unpack('P', $execute, strlen($execute) - 8)[1]);
            // Execute 应在剩余约 0.15 秒内超时并断开。
            self::assertSame('', $peer->recv(1, 0.3));
            $peer->close();
        });
        $client->connect();
        try {
            $client->query($builder, 0.4);
            self::fail('Expected the original deadline to expire while reading');
        } catch (TimeoutException) {
            self::assertFalse($client->mysqlClient()->isConnected());
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testInternalQueryAndStreamCloseTheirStatementWhenExecutionCannotStart(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach ([7, 8] as $id) {
                [, $prepare] = self::receivePacket($peer);
                self::assertSame("\x16SELECT ? AS id", $prepare);
                self::sendPreparedMetadata($peer, $id, 1, 'id', 8);
                [, $close] = self::receivePacket($peer);
                self::assertSame("\x19" . pack('V', $id), $close);
            }
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        $client->connect();
        $client->onQuery(static fn() => self::fail('Failed queries must not notify success'));
        $builder = (new QueryBuilder())->raw('SELECT ? AS id');
        try {
            foreach (['query', 'iterate'] as $method) {
                try {
                    $client->{$method}($builder, 0.5);
                    self::fail('Expected the prepared parameter count check');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('Statement expects 1 parameters, 0 given', $error->getMessage());
                }
                self::assertNull($client->getLastAffectRows());
                self::assertTrue($client->mysqlClient()->isConnected());
            }
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testPerQueryTimeoutClosesProtocolStream(): void
    {
        $listener = new Socket(AF_INET, SOCK_STREAM, IPPROTO_IP);
        self::assertTrue($listener->bind('127.0.0.1', 0));
        self::assertTrue($listener->listen());
        $port = $listener->getsockname()['port'];

        Coroutine::create(static function () use ($listener): void {
            $peer = $listener->accept(1.0);
            if (!$peer instanceof Socket) {
                $listener->close();
                return;
            }
            self::sendPacket($peer, self::handshake(), 0);
            self::receivePacket($peer);
            self::sendPacket($peer, self::ok(), 2);
            self::receivePacket($peer); // 设置字符集（SET NAMES）。
            self::sendPacket($peer, self::ok(), 1);
            self::receivePacket($peer); // 故意不返回响应的查询。
            Coroutine::sleep(0.15);
            $peer->close();
            $listener->close();
        });

        $client = new Client(new Config([
            'host' => '127.0.0.1',
            'port' => $port,
            'user' => 'test',
            'timeout' => 0.5,
            'maxConnectTime' => 0.5,
        ]));
        $client->connect();
        $startedAt = microtime(true);
        try {
            $client->rawQuery('SELECT SLEEP(1)', 0.03);
            self::fail('Expected query timeout');
        } catch (TimeoutException $error) {
            self::assertStringContainsString('query timed out', $error->getMessage());
            self::assertLessThan(0.15, microtime(true) - $startedAt);
            self::assertFalse($client->mysqlClient()?->isConnected() ?? false);
        }
    }

    public function testDeadlineExhaustedBeforeSendingPreservesTheTransaction(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $command] = self::receivePacket($peer);
            self::assertSame("\x03START TRANSACTION", $command);
            self::sendPacket($peer, self::ok(3), 1);
            [, $command] = self::receivePacket($peer);
            self::assertSame("\x03ROLLBACK", $command);
            self::sendPacket($peer, self::ok(), 1);
            self::receivePacket($peer);
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $connection->begin_transaction();
        $deadline = \EasySwoole\Mysqli\Protocol\Deadline::after(0.001);
        Coroutine::sleep(0.01);
        foreach ([
            fn() => $connection->queryWithDeadline('SELECT 1', $deadline),
            fn() => $connection->iterateWithDeadline('SELECT 1', $deadline),
            fn() => $connection->prepareWithDeadline('SELECT 1', $deadline),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected pre-send timeout');
            } catch (TimeoutException) {
                self::assertTrue($connection->inTransaction());
                self::assertFalse($connection->isTransactionLost());
            }
        }
        self::assertTrue($connection->rollback());
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testTextAndPreparedBinaryProtocol(): void
    {
        $listener = new Socket(AF_INET, SOCK_STREAM, IPPROTO_IP);
        self::assertTrue($listener->bind('127.0.0.1', 0));
        self::assertTrue($listener->listen());
        $port = $listener->getsockname()['port'];
        $completed = new Channel(1);

        Coroutine::create(static function () use ($listener, $completed): void {
            try {
                $peer = $listener->accept(1.0);
                if (!$peer instanceof Socket) {
                    throw new \RuntimeException('Fake MySQL server did not accept a client');
                }

                self::sendPacket($peer, self::handshake(), 0);
                self::receivePacket($peer);
                self::sendPacket($peer, self::ok(), 2);

                [$sequence, $setNames] = self::receivePacket($peer);
                self::assertSame(0, $sequence);
                self::assertSame("\x03SET NAMES utf8mb4", $setNames);
                self::sendPacket($peer, self::ok(), 1);

                [, $query] = self::receivePacket($peer);
                self::assertSame("\x03SELECT 42 AS answer", $query);
                self::sendResultHeader($peer, 'answer', 3, false);
                self::sendPacket($peer, "\x02" . '42', 4);
                self::sendPacket($peer, self::eof(), 5);

                [, $prepare] = self::receivePacket($peer);
                self::assertSame("\x16SELECT ? AS answer", $prepare);
                self::sendPacket($peer, "\0" . pack('VvvCv', 7, 1, 1, 0, 2), 1);
                self::sendPacket($peer, self::column('parameter', 3), 2);
                self::sendPacket($peer, self::eof(), 3);
                self::sendPacket($peer, self::column('answer', 8), 4);
                self::sendPacket($peer, self::eof(), 5);

                foreach ([42, 43, 44] as $value) {
                    [, $execute] = self::receivePacket($peer);
                    self::assertSame(0x17, ord($execute[0]));
                    self::assertSame(7, unpack('V', substr($execute, 1, 4))[1]);
                    self::assertSame($value, unpack('P', substr($execute, -8))[1]);
                    self::sendResultHeader($peer, 'answer', 8, true);
                    self::sendPacket($peer, "\0\0" . pack('P', $value), 4);
                    self::sendPacket($peer, self::eof(), 5);
                }

                [, $close] = self::receivePacket($peer);
                self::assertSame(0x19, ord($close[0]));
                $peer->close();
                $listener->close();
                $completed->push(true);
            } catch (\Throwable $error) {
                $listener->close();
                $completed->push($error);
            }
        });

        $client = new Client(new Config([
            'host' => '127.0.0.1',
            'port' => $port,
            'user' => 'test',
            'charset' => 'utf8mb4',
            'timeout' => 0.5,
            'maxConnectTime' => 0.5,
        ]));
        $client->connect();
        self::assertSame([['answer' => 42]], $client->rawQuery('SELECT 42 AS answer'));
        $statement = $client->prepare('SELECT ? AS answer');
        self::assertSame(2, $statement->getWarningCount());
        self::assertSame([['answer' => 42]], $statement->execute([42]));
        self::assertSame([['answer' => 43]], $statement->execute([43]));
        self::assertSame([['answer' => 44]], iterator_to_array($statement->iterate([44])));
        $statement->close();

        $serverResult = $completed->pop(1.0);
        if ($serverResult instanceof \Throwable) {
            throw $serverResult;
        }
        self::assertTrue($serverResult);
        $client->close();
    }

    public function testBundledCompressedRowsRespectTheStreamDeadline(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer, true);
            self::receiveCompressed($peer);
            // 将两行和 EOF 放入同一帧，读第二行时不会再访问 Socket。
            $response = self::classicPacket("\x01", 1)
                . self::classicPacket(self::column('id', 3), 2)
                . self::classicPacket(self::eof(), 3)
                . self::classicPacket("\x011", 4)
                . self::classicPacket("\x012", 5)
                . self::classicPacket(self::eof(), 6);
            self::sendCompressed($peer, $response, 1);
            self::assertSame('', $peer->recvAll(1, 2.0));
            $peer->close();
        });
        $config->setCompress(true);
        $client->connect();
        $stream = $client->rawIterate('SELECT 1 AS id UNION ALL SELECT 2', 0.2);
        $iterator = $stream->getIterator();
        self::assertSame(['id' => 1], $iterator->current());
        Coroutine::sleep(0.25);
        try {
            $iterator->next();
            self::fail('Expected the shared deadline to expire before the second row');
        } catch (TimeoutException) {
            self::assertSame(1, $stream->getRowsRead());
        }
        self::assertFalse($stream->isComplete());
        self::assertFalse($client->mysqlClient()->isConnected());
        self::assertNull($client->getLastAffectRows());
        $this->assertServerCompleted($completed);
    }

    public function testSmallPacketsUseUncompressedPayloadInCompressedFrames(): void
    {
        [$client, $done, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer, true);
            foreach ([49, 50] as $size) {
                [$sequence, $packet, $originalLength] = self::receiveCompressed($peer);
                self::assertSame(0, $sequence);
                self::assertSame($size, strlen($packet));
                self::assertSame($size < 50 ? 0 : $size, $originalLength);
                self::sendCompressed($peer, self::classicPacket(self::ok(), 1), 1);
            }
            $peer->close();
        });
        $config->setCompress(true);
        $client->connect();
        try {
            foreach ([49, 50] as $size) {
                // 四字节包头和一字节命令也计入压缩前的长度。
                self::assertTrue($client->rawQuery(str_pad('DO 1', $size - 5)));
            }
        } finally { $client->close(); }
        $this->assertServerCompleted($done);
    }

    public function testCompressedResponseSurvivesFlushAndSequenceWrap(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer, true);
            self::receiveCompressed($peer);
            self::sendCompressed($peer, self::classicPacket("\x01", 1)
                . self::classicPacket(self::column('id', 3), 2), 1);

            // 服务端 flush 后内层包号与下一帧同步，从 2 而非 3 继续。
            $response = self::classicPacket(self::eof(), 2);
            for ($id = 1; $id <= 300; $id++) {
                $value = (string) $id;
                $response .= self::classicPacket(chr(strlen($value)) . $value, ($id + 2) & 0xff);
            }
            $response .= self::classicPacket(self::eof(), 303 & 0xff);
            // 刻意切开内层包头和包体，并让外层帧序号回绕。
            foreach (str_split($response, 7) as $index => $chunk) {
                self::sendCompressed($peer, $chunk, ($index + 2) & 0xff);
            }
            $peer->close();
        });
        $config->setCompress(true);
        $client->connect();
        try {
            $rows = $client->rawQuery('SELECT id FROM items ORDER BY id', 2.0);
            self::assertSame(range(1, 300), array_column($rows, 'id'));
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testCompressedProtocolNegotiationAndBundledResponse(): void
    {
        $listener = new Socket(AF_INET, SOCK_STREAM, IPPROTO_IP);
        self::assertTrue($listener->bind('127.0.0.1', 0));
        self::assertTrue($listener->listen());
        $port = $listener->getsockname()['port'];
        $completed = new Channel(1);

        Coroutine::create(static function () use ($listener, $completed): void {
            try {
                $peer = $listener->accept(1.0);
                if (!$peer instanceof Socket) {
                    throw new \RuntimeException('Fake MySQL server did not accept a client');
                }
                self::sendPacket($peer, self::handshake(true), 0);
                [, $authentication] = self::receivePacket($peer);
                self::assertNotSame(0, unpack('V', substr($authentication, 0, 4))[1] & 0x20);
                self::sendPacket($peer, self::ok(), 2);

                [$compressedSequence, $setNames] = self::receiveCompressed($peer);
                self::assertSame(0, $compressedSequence);
                self::assertSame("\x03SET NAMES utf8mb4", self::classicPayload($setNames, 0));
                self::sendCompressed($peer, self::classicPacket(self::ok(), 1), 1);

                [$compressedSequence, $query] = self::receiveCompressed($peer);
                self::assertSame(0, $compressedSequence);
                self::assertSame("\x03SELECT REPEAT('z', 4096) AS payload", self::classicPayload($query, 0));
                $response = self::classicPacket("\x01", 1)
                    . self::classicPacket(self::column('payload', 253), 2)
                    . self::classicPacket(self::eof(), 3)
                    . self::classicPacket("\xfc\x00\x10" . str_repeat('z', 4096), 4)
                    . self::classicPacket(self::eof(), 5);
                self::sendCompressed($peer, $response, 1);
                $completed->push(true);
                $peer->close();
                $listener->close();
            } catch (\Throwable $error) {
                $completed->push($error);
                $listener->close();
            }
        });

        $client = new Client(new Config([
            'host' => '127.0.0.1',
            'port' => $port,
            'user' => 'test',
            'compress' => true,
            'timeout' => 0.5,
            'maxConnectTime' => 0.5,
        ]));
        $client->connect();
        $rows = $client->rawQuery("SELECT REPEAT('z', 4096) AS payload");
        self::assertTrue($client->mysqlClient()?->isCompressionEnabled());
        self::assertSame(str_repeat('z', 4096), $rows[0]['payload']);
        $serverResult = $completed->pop(1.0);
        if ($serverResult instanceof \Throwable) {
            throw $serverResult;
        }
        self::assertTrue($serverResult);
    }

    public function testStatementsExpireAcrossReconnectWithoutClosingReusedIds(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            for ($session = 0; $session < 2; $session++) {
                $peer = $listener->accept(1.0);
                self::acceptSession($peer);
                [, $prepare] = self::receivePacket($peer);
                self::assertSame("\x16SELECT 1", $prepare);
                self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
                [, $command] = self::receivePacket($peer);
                if ($session === 0) {
                    self::assertSame("\x01", $command);
                } else {
                    // 旧 Statement 的执行和关闭命令均不得发送到此会话。
                    self::assertSame(0x17, ord($command[0]));
                    self::sendPacket($peer, self::ok(), 1);
                    [, $command] = self::receivePacket($peer);
                    self::assertSame("\x19" . pack('V', 7), $command);
                }
                $peer->close();
            }
        });
        $connection = new \EasySwoole\Mysqli\Protocol\Connection($config);
        $connection->connect();
        $old = $connection->prepare('SELECT 1');
        $connection->close();
        try {
            $old->execute();
            self::fail('Disconnected statements must expire without reconnecting');
        } catch (\LogicException $error) {
            self::assertStringContainsString('expired', $error->getMessage());
        }
        $this->assertConnectRequired(fn() => $connection->prepare('SELECT 1'));
        $connection->connect();
        $new = $connection->prepare('SELECT 1');
        try {
            $old->execute();
            self::fail('Statements from the old generation must expire');
        } catch (\LogicException $error) {
            self::assertStringContainsString('expired', $error->getMessage());
        }
        $old->close();
        self::assertTrue($new->execute());
        $new->close();
        $this->assertServerCompleted($completed);
        $connection->close();
    }

    public function testConcurrentCloseAndConnectCannotInterruptPendingQuery(): void
    {
        $received = new Channel(1);
        $release = new Channel(1);
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($received, $release): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
            [, $query] = self::receivePacket($peer);
            self::assertSame("\x03SELECT 1", $query);
            $received->push(true);
            $release->pop(1.0);
            self::sendPacket($peer, self::ok(), 1);
            [, $close] = self::receivePacket($peer);
            self::assertSame("\x19" . pack('V', 7), $close);
            $peer->close();
        });
        $client->connect();
        $statement = $client->prepare('SELECT 1');
        $result = new Channel(1);
        Coroutine::create(static function () use ($client, $result): void {
            try { $result->push($client->rawQuery('SELECT 1')); }
            catch (\Throwable $error) { $result->push($error); }
        });
        self::assertTrue($received->pop(1.0));
        $connection = $client->mysqlClient();
        foreach ([fn() => $statement->close(), fn() => $client->close(),
            fn() => $client->connect(), fn() => $connection->connect(),
            fn() => $connection->prepare('SELECT 2'), fn() => $connection->query('SELECT 2')] as $operation) {
            try { $operation(); self::fail('Concurrent command should be rejected'); }
            catch (\EasySwoole\Mysqli\Exception\Exception $error) {
                self::assertStringContainsString('Concurrent', $error->getMessage());
            }
        }
        self::assertSame($connection, $client->mysqlClient());
        self::assertTrue($connection->isConnected());
        $release->push(true);
        self::assertTrue($result->pop(1.0));
        $statement->close(); // 关闭被拒绝后再次尝试，仍须发送 COM_STMT_CLOSE。
        $this->assertServerCompleted($completed);
        $client->close();
    }

    public function testConnectionTimeoutIsSharedAcrossHandshakeAndAuthentication(): void
    {
        $this->assertConnectionTimeout(false);
    }

    public function testClientAndConnectionCommandsRequireExplicitConnect(): void
    {
        $config = new Config();
        $client = new Client($config);
        $connection = new \EasySwoole\Mysqli\Protocol\Connection($config);
        $builder = (new \EasySwoole\Mysqli\QueryBuilder())->raw('SELECT 1');
        foreach ([
            fn() => $client->rawQuery('SELECT 1'),
            fn() => $client->query($builder),
            fn() => $client->rawIterate('SELECT 1'),
            fn() => $client->iterate($builder),
            fn() => $client->prepare('SELECT 1'),
            fn() => $client->paginate(new \EasySwoole\Mysqli\QueryBuilder(), 'users'),
            fn() => $connection->query('SELECT 1'),
            fn() => $connection->iterate('SELECT 1'),
            fn() => $connection->prepare('SELECT 1'),
            fn() => $connection->select_db('test'),
            fn() => $connection->begin_transaction(),
        ] as $command) {
            $this->assertConnectRequired($command);
        }
        self::assertFalse($client->ping());
        self::assertNull($client->mysqlClient());
        self::assertFalse($connection->isBusy());
        self::assertFalse($connection->isConnected());
    }

    private function assertConnectRequired(callable $command): void
    {
        try {
            $command();
            self::fail('Expected the disconnected operation to fail');
        } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
            self::assertStringContainsString('call connect() first', $error->getMessage());
        }
    }

    public function testRawQueryTimeoutAppliesAfterExplicitConnect(): void
    {
        $this->assertQueryTimeout('raw');
    }

    public function testBuilderSharesBudgetBetweenPrepareAndExecute(): void
    {
        $this->assertQueryTimeout('builder');
    }

    public function testPrepareTimeoutAppliesAfterExplicitConnect(): void
    {
        $this->assertQueryTimeout('prepare');
    }

    public function testPreparedExecutionReadsCurrentDefaultTimeout(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $prepare] = self::receivePacket($peer);
            self::assertSame("\x16SELECT 1 AS id", $prepare);
            self::sendPreparedMetadata($peer, 7, 0, 'id', 8);

            [, $execute] = self::receivePacket($peer);
            self::assertSame("\x17" . pack('V', 7), substr($execute, 0, 5));
            Coroutine::sleep(0.15);
            self::sendResultHeader($peer, 'id', 8, true);
            self::sendPacket($peer, "\0\0" . pack('P', 1), 4);
            self::sendPacket($peer, self::eof(), 5);

            [, $execute] = self::receivePacket($peer);
            self::assertSame("\x17" . pack('V', 7), substr($execute, 0, 5));
            self::assertSame('', $peer->recvAll(1, 0.35));
            $peer->close();
        });
        $client->connect();
        $statement = $client->prepare('SELECT 1 AS id');
        $config->setTimeout(0.05);
        try {
            self::assertSame([['id' => 1]], $statement->execute(timeout: 0.5));
            $statement->execute();
            self::fail('Expected the configured default timeout');
        } catch (TimeoutException) {
            self::assertFalse($client->mysqlClient()->isConnected());
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    private function assertQueryTimeout(string $operation): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($operation): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $command] = self::receivePacket($peer);
            self::assertSame(($operation === 'raw' ? "\x03" : "\x16") . 'SELECT 1', $command);
            if ($operation === 'builder') {
                Coroutine::sleep(0.05);
                self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
                [, $execute] = self::receivePacket($peer);
                self::assertSame(0x17, ord($execute[0]));
            }
            Coroutine::sleep($operation === 'builder' ? 0.08 : 0.13);
            $peer->close();
        });
        $client->connect();
        $started = microtime(true);
        try {
            match ($operation) {
                'raw' => $client->rawQuery(query: 'SELECT 1', timeout: 0.1),
                'builder' => $client->query(builder: (new \EasySwoole\Mysqli\QueryBuilder())->raw('SELECT 1'), timeout: 0.1),
                'prepare' => $client->prepare('SELECT 1', 0.1),
            };
            self::fail('Expected query timeout');
        } catch (TimeoutException $error) {
            self::assertGreaterThan(0.08, microtime(true) - $started);
            self::assertFalse($client->mysqlClient()->isConnected());
        }
        $this->assertServerCompleted($completed);
    }

    public function testConcurrentClientConnectDoesNotReplacePendingHandshake(): void
    {
        $received = new Channel(1);
        $release = new Channel(1);
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($received, $release): void {
            $peer = $listener->accept(1.0);
            $received->push(true);
            $release->pop(1.0);
            self::acceptSession($peer);
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        $result = new Channel(1);
        Coroutine::create(static function () use ($client, $result): void {
            try { $result->push($client->connect()); }
            catch (\Throwable $error) { $result->push($error); }
        });
        self::assertTrue($received->pop(1.0));
        $connection = $client->mysqlClient();
        try { $client->connect(); self::fail('Concurrent connection must be rejected'); }
        catch (\EasySwoole\Mysqli\Exception\Exception $error) {
            self::assertStringContainsString('Concurrent', $error->getMessage());
        }
        self::assertSame($connection, $client->mysqlClient());
        $release->push(true);
        self::assertTrue($result->pop(1.0));
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testExpiredStatementCleanupBudgetDiscardsConnection(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
            // 清理预算耗尽时必须关闭数据流，不能再发送命令。
            self::assertSame('', $peer->recvAll(4, 1.0));
            $peer->close();
        });
        $client->connect();
        $statement = $client->prepare('SELECT 1');
        $statement->close(0.0);
        self::assertFalse($client->mysqlClient()->isConnected());
        $this->assertServerCompleted($completed);
        $client->close();
    }

    public function testExplicitConnectTimeoutSharesHandshakeAndAuthenticationBudget(): void
    {
        $this->assertConnectionTimeout(true);
    }

    public function testExplicitConnectTimeoutDoesNotChangeConfigurationAndRetryUsesDefaults(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
            $peer = $listener->accept(1.0);
            // 等待时间超过首次显式超时，但仍处于配置的 maxConnectTime 上限内。
            Coroutine::sleep(0.06);
            self::acceptSession($peer);
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        try {
            $client->connect(0.03);
            self::fail('Expected the first connection to time out');
        } catch (TimeoutException $error) {
            self::assertNull($client->mysqlClient());
        }
        self::assertTrue($client->connect());
        self::assertTrue($client->mysqlClient()->isConnected());
        self::assertSame(0.5, $config->getMaxConnectTime());
        self::assertSame(0.5, $config->getTimeout());
        $connection = $client->mysqlClient();
        self::assertTrue($client->connect(0.1));
        self::assertSame($connection, $client->mysqlClient());
        foreach ([0.0, NAN, INF] as $timeout) {
            try {
                $client->connect($timeout);
                self::fail('Expected invalid timeout even on an open connection');
            } catch (\InvalidArgumentException) {
                self::assertSame($connection, $client->mysqlClient());
                self::assertTrue($connection->isConnected());
            }
        }
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testMysqlClientReturnsProtocolConnectionOnlyWhileClientOwnsIt(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        self::assertNull($client->mysqlClient());
        self::assertTrue($client->connect());
        self::assertInstanceOf(\EasySwoole\Mysqli\Protocol\Connection::class, $client->mysqlClient());
        self::assertTrue($client->close());
        self::assertNull($client->mysqlClient());
        $this->assertServerCompleted($completed);
    }

    public function testOkPacketPreservesFullUnsignedMetadataRange(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $query] = self::receivePacket($peer);
            self::assertSame("\x03UPDATE huge_table SET value = 1", $query);
            $maximum = "\xfe" . str_repeat("\xff", 8);
            self::sendPacket($peer, "\0" . $maximum . $maximum . "\x02\0\0\0", 1);
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        $client->connect();
        self::assertTrue($client->rawQuery('UPDATE huge_table SET value = 1'));
        self::assertSame('18446744073709551615', $client->getLastInsertId());
        self::assertSame('18446744073709551615', $client->getLastAffectRows());
        self::assertSame('18446744073709551615', $client->mysqlClient()->insert_id);
        self::assertSame('18446744073709551615', $client->mysqlClient()->affected_rows);
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testOkPacketRejectsNullMetadataAndClosesConnection(): void
    {
        foreach (["\xfb\x01", "\x01\xfb"] as $metadata) {
            [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($metadata): void {
                $peer = $listener->accept(1.0);
                self::acceptSession($peer);
                self::receivePacket($peer);
                self::sendPacket($peer, "\0" . $metadata . "\x02\0\0\0", 1);
                $peer->close();
            });
            $client->connect();
            try {
                $client->rawQuery('DO 1');
                self::fail('Expected malformed metadata to be rejected');
            } catch (ProtocolException $error) {
                self::assertStringContainsString('Malformed MySQL OK packet metadata', $error->getMessage());
                self::assertNull($client->getLastAffectRows());
                self::assertNull($client->getLastInsertId());
                self::assertFalse($client->mysqlClient()->isConnected());
            } finally {
                $client->close();
            }
            $this->assertServerCompleted($completed);
        }
    }

    public function testTransactionStatusFromOkAndResultEofPreventsReconnectAfterTimeout(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, self::ok(0), 1); // SET autocommit=0 尚未开始事务。
            self::receivePacket($peer);
            self::sendResultHeader($peer, 'value', 3, false);
            self::sendPacket($peer, "\x01" . '1', 4);
            self::sendPacket($peer, self::eof(1), 5); // SELECT 在手动提交模式下开始事务。
            self::receivePacket($peer);
            Coroutine::sleep(0.1);
            $peer->close();
            // 显式关闭后才允许建立第二个会话。
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, self::ok(), 1);
            self::receivePacket($peer);
            $peer->close();
        });
        $client->connect();
        $client->rawQuery('SET autocommit = 0');
        $connection = $client->mysqlClient();
        self::assertFalse($connection->inTransaction());
        self::assertSame([['value' => 1]], $client->rawQuery('SELECT value FROM t'));
        self::assertTrue($connection->inTransaction());
        try {
            $client->rawQuery('SELECT SLEEP(1)', 0.02);
            self::fail('Expected timeout');
        } catch (TimeoutException) {
            self::assertTrue($connection->isTransactionLost());
        }
        foreach ([fn() => $client->connect(), fn() => $client->rawQuery('UPDATE t SET value = 2'),
            fn() => $client->prepare('UPDATE t SET value = ?'), fn() => $connection->connect(),
            fn() => $connection->commit(), fn() => $connection->rollback()] as $operation) {
            try {
                $operation();
                self::fail('Lost transaction must prevent reconnect');
            } catch (\EasySwoole\Mysqli\Exception\TransactionLostException) {
                self::assertSame($connection, $client->mysqlClient());
            }
        }
        $client->close();
        self::assertFalse($connection->isTransactionLost());
        $client->connect();
        self::assertTrue($client->rawQuery('UPDATE t SET value = 3'));
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testTransactionStatusTracksBeginErrorsSavepointsAndCommit(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach ([self::ok(3), "\xff" . pack('v', 1064) . '#42000bad SQL', self::ok(3)] as $response) {
                self::receivePacket($peer);
                self::sendPacket($peer, $response, 1);
            }
            [, $commit] = self::receivePacket($peer);
            self::assertSame("\x03COMMIT", $commit);
            self::sendPacket($peer, self::ok(), 1);
            self::receivePacket($peer);
            $peer->close();
        });
        $client->connect();
        $client->rawQuery('BEGIN');
        $connection = $client->mysqlClient();
        self::assertTrue($connection->inTransaction());
        try {
            $client->rawQuery('bad SQL');
            self::fail('Expected SQL error');
        } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
            self::assertSame(1064, $error->getCode());
        }
        self::assertTrue($connection->inTransaction());
        self::assertFalse($connection->isTransactionLost());
        $client->rawQuery('ROLLBACK TO SAVEPOINT s');
        self::assertTrue($connection->inTransaction());
        $connection->commit();
        self::assertFalse($connection->inTransaction());
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testTransactionFlagsGenerateExpectedCommandsAndRejectConflicts(): void
    {
        $commands = [
            ['begin_transaction', TransactionStartFlags::None, 'START TRANSACTION'],
            ['begin_transaction', TransactionStartFlags::ConsistentSnapshot, 'START TRANSACTION WITH CONSISTENT SNAPSHOT'],
            ['begin_transaction', TransactionStartFlags::ReadWrite, 'START TRANSACTION READ WRITE'],
            ['begin_transaction', TransactionStartFlags::ReadOnly, 'START TRANSACTION READ ONLY'],
            ['begin_transaction', TransactionStartFlags::ConsistentSnapshotReadWrite, 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ WRITE'],
            ['begin_transaction', TransactionStartFlags::ConsistentSnapshotReadOnly, 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY'],
        ];
        foreach (['commit' => 'COMMIT', 'rollback' => 'ROLLBACK'] as $method => $sql) {
            foreach ([
                [TransactionCompletionFlags::None, ''],
                [TransactionCompletionFlags::Chain, ' AND CHAIN'],
                [TransactionCompletionFlags::NoChain, ' AND NO CHAIN'],
                [TransactionCompletionFlags::Release, ' RELEASE'],
                [TransactionCompletionFlags::NoRelease, ' NO RELEASE'],
                [TransactionCompletionFlags::ChainNoRelease, ' AND CHAIN NO RELEASE'],
                [TransactionCompletionFlags::NoChainRelease, ' AND NO CHAIN RELEASE'],
                [TransactionCompletionFlags::NoChainNoRelease, ' AND NO CHAIN NO RELEASE'],
            ] as [$flags, $suffix]) {
                $commands[] = [$method, $flags, $sql . $suffix];
            }
        }
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($commands): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach ($commands as [$method, $flags, $sql]) {
                [, $packet] = self::receivePacket($peer);
                self::assertSame("\x03" . $sql, $packet);
                self::sendPacket($peer, self::ok(), 1);
                if ($flags instanceof TransactionCompletionFlags && $flags->releasesConnection()) {
                    $peer->close();
                    $peer = $listener->accept(1.0);
                    self::acceptSession($peer);
                }
            }
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        $client->connect();
        foreach ($commands as [$method, $flags]) {
            $client->connect();
            self::assertTrue($client->mysqlClient()->{$method}($flags));
        }
        $client->connect();
        foreach (['begin_transaction' => [0, 1, 2, 3, 4, 5, 6, 7, 8, -1, TransactionCompletionFlags::None],
            'commit' => [0, 1, 2, 3, 4, 5, 6, 8, 9, 10, 12, 16, -1, TransactionStartFlags::None],
            'rollback' => [0, 1, 2, 3, 4, 5, 6, 8, 9, 10, 12, 16, -1, TransactionStartFlags::None]] as $method => $invalidFlags) {
            foreach ($invalidFlags as $flags) {
                try {
                    $client->mysqlClient()->{$method}($flags);
                    self::fail('Invalid transaction flags must not be sent');
                } catch (\TypeError $error) {
                    self::assertInstanceOf(\TypeError::class, $error);
                    self::assertTrue($client->mysqlClient()->isConnected());
                }
            }
        }
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testDefaultCompletionSendsOnlyCommitAndDetectsDisconnectOnIo(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $command] = self::receivePacket($peer);
            self::assertSame("\x03COMMIT", $command);
            self::sendPacket($peer, self::ok(), 1);
            $peer->close();

            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $command] = self::receivePacket($peer);
            self::assertSame("\x03SELECT 1", $command);
            self::sendPacket($peer, self::ok(), 1);
            self::receivePacket($peer);
            $peer->close();
        });
        $client->connect();
        $old = $client->mysqlClient();
        self::assertTrue($old->commit());
        try {
            $client->rawQuery('SELECT 1');
            self::fail('Expected I/O to detect the closed session');
        } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
            self::assertStringContainsString('MySQL query failed', $error->getMessage());
        }
        self::assertFalse($old->isConnected());
        self::assertFalse($old->isTransactionLost());
        $this->assertConnectRequired(fn() => $client->rawQuery('SELECT 1'));
        self::assertTrue($client->connect());
        self::assertSame($old, $client->mysqlClient());
        self::assertTrue($client->rawQuery('SELECT 1'));
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testBuilderTableLocksUseTextProtocolAndKeepSuccessCallback(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach (['LOCK TABLES `users` READ', 'UNLOCK TABLES'] as $sql) {
                [, $packet] = self::receivePacket($peer);
                self::assertSame("\x03" . $sql, $packet);
                self::sendPacket($peer, self::ok(), 1);
            }
            self::receivePacket($peer);
            $peer->close();
        });
        $client->connect();
        $notified = [];
        $client->onQuery(static function (bool $result) use (&$notified): void { $notified[] = $result; });
        foreach ([(new QueryBuilder())->lockTable('users'), (new QueryBuilder())->unlockTable()] as $builder) {
            try {
                $client->iterate($builder);
                self::fail('Table locks must use the buffered API');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('query()', $error->getMessage());
            }
            self::assertTrue($client->query($builder));
        }
        self::assertSame([true, true], $notified);
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testBinaryTemporalLengthsAndPrecisionPreserveValueAndOffset(): void
    {
        $connection = new \EasySwoole\Mysqli\Protocol\ResultDecoder();
        $decode = new \ReflectionMethod($connection, 'decodeBinaryValue');
        for ($precision = 0; $precision <= 6; $precision++) {
            $zero = $precision ? '.' . str_repeat('0', $precision) : '';
            $fraction = $precision ? '.' . substr('123456', 0, $precision) : '';
            $date = pack('vCC', 2024, 2, 29);
            foreach ([7, 12] as $type) { // TIMESTAMP 和 DATETIME。
                foreach (["\0" => '0000-00-00 00:00:00' . $zero,
                    "\x04" . $date => '2024-02-29 00:00:00' . $zero,
                    "\x07" . $date . "\x17\x3b\x3a" => '2024-02-29 23:59:58' . $zero,
                    "\x0b" . $date . "\x17\x3b\x3a" . pack('V', 123456) => '2024-02-29 23:59:58' . $fraction] as $value => $expected) {
                    $offset = 1;
                    $column = new \EasySwoole\Mysqli\Protocol\Column('v', $type, 0, $precision);
                    self::assertSame($expected, $decode->invokeArgs($connection, ['x' . $value . 'tail', &$offset, $column]));
                    self::assertSame(strlen($value) + 1, $offset);
                }
            }
            foreach (["\0" => '00:00:00' . $zero,
                "\x08\x01" . pack('V', 2) . "\x01\x02\x03" => '-49:02:03' . $zero,
                "\x0c\x01" . pack('V', 2) . "\x01\x02\x03" . pack('V', 123456) => '-49:02:03' . $fraction] as $value => $expected) {
                $offset = 1;
                $column = new \EasySwoole\Mysqli\Protocol\Column('v', 11, 0, $precision);
                self::assertSame($expected, $decode->invokeArgs($connection, ['x' . $value . 'tail', &$offset, $column]));
                self::assertSame(strlen($value) + 1, $offset);
            }
        }
    }

    public function testCallIsRejectedLocallyAcrossAllQueryEntrypoints(): void
    {
        $allowed = ["SELECT 'CALL p()' AS value",
            'SELECT callable_column FROM t', 'SELECT stored_function()',
            'CREATE PROCEDURE p() BEGIN CALL q(); END', 'DROP PROCEDURE p'];
        [$client, $completed] = $this->fakeServer(static function (Socket $listener) use ($allowed): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach ($allowed as $sql) {
                [, $packet] = self::receivePacket($peer);
                self::assertSame("\x03" . $sql, $packet); // CALL 拒绝期间不应收到任何命令。
                self::sendPacket($peer, self::ok(), 1);
            }
            [, $quit] = self::receivePacket($peer);
            self::assertSame("\x01", $quit);
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $calls = ['CALL p()', " \t\r\n cAlL p()", 'CALL`p`()'];
        foreach ($calls as $sql) {
            foreach ([fn() => $client->rawQuery($sql), fn() => $client->prepare($sql),
                fn() => $client->query((new \EasySwoole\Mysqli\QueryBuilder())->raw($sql)),
                fn() => $connection->query($sql), fn() => $connection->prepare($sql),
                fn() => $client->rawIterate($sql), fn() => $client->iterate((new \EasySwoole\Mysqli\QueryBuilder())->raw($sql)),
                fn() => $connection->iterate($sql)] as $operation) {
                try {
                    $operation();
                    self::fail('CALL must be rejected before sending SQL');
                } catch (\EasySwoole\Mysqli\Exception\UnsupportedOperationException $error) {
                    self::assertStringContainsString('CALL', $error->getMessage());
                    self::assertSame(0, $error->getCode());
                    self::assertTrue($connection->isConnected());
                }
            }
        }
        foreach ($allowed as $sql) { self::assertTrue($client->rawQuery($sql)); }
        $client->close();
        $this->assertServerCompleted($completed);
    }

    public function testDeadlockClearsTransactionStateWithoutClearingOrdinaryErrors(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            foreach ([1062, 1205, 1213] as $code) {
                self::receivePacket($peer);
                self::sendPacket($peer, self::ok(3), 1); // 开始事务（BEGIN）。
                self::receivePacket($peer);
                self::sendPacket($peer, "\xff" . pack('v', $code) . '#HY000simulated error', 1);
            }
            self::receivePacket($peer); // 退出连接（QUIT）。
            $peer->close();
        });
        $client->connect();
        try {
            foreach ([1062, 1205, 1213] as $code) {
                $client->rawQuery('BEGIN');
                try {
                    $client->rawQuery('UPDATE t SET value = 1');
                    self::fail('Expected server error');
                } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
                    self::assertSame($code, $error->getCode());
                    self::assertSame($code !== 1213, $client->mysqlClient()->inTransaction());
                    self::assertTrue($client->mysqlClient()->isConnected());
                    self::assertFalse($client->mysqlClient()->isTransactionLost());
                }
            }
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testMalformedResultRequiresExplicitReconnect(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendResultHeader($peer, 'v', 3, false);
            self::sendPacket($peer, "\xfc\x05\0x", 4); // 声明有 5 个字节，实际只有 1 个。
            self::sendPacket($peer, self::eof(), 5); // 绝不能泄漏到下一条命令。
            $peer->recvAll(1, 1.0);
            $peer->close();
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendResultHeader($peer, 'v', 3, false);
            self::sendPacket($peer, "\x012", 4);
            self::sendPacket($peer, self::eof(), 5);
            self::receivePacket($peer);
            $peer->close();
        });
        $client->connect();
        try {
            try {
                $client->rawQuery('SELECT 1 AS v');
                self::fail('Expected malformed result');
            } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
                self::assertStringContainsString('Malformed', $error->getMessage());
                self::assertFalse($client->mysqlClient()->isConnected());
            }
            $this->assertConnectRequired(fn() => $client->rawQuery('SELECT 2 AS v'));
            $this->assertConnectRequired(fn() => $client->mysqlClient()->query('SELECT 2 AS v'));
            $client->connect();
            self::assertSame([['v' => 2]], $client->rawQuery('SELECT 2 AS v'));
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testHandshakeRejectionClosesTheTransportAndAllowsRetry(): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::sendPacket($peer, self::handshake(), 0);
            self::receivePacket($peer);
            self::sendPacket($peer, "\xff" . pack('v', 1045) . '#28000Access denied', 2);
            self::assertSame('', $peer->recv(1, 1.0));
            $peer->close();

            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $command] = self::receivePacket($peer);
            self::assertSame("\x01", $command);
            $peer->close();
        });
        $connection = new \EasySwoole\Mysqli\Protocol\Connection($config);
        try {
            try {
                $connection->connect();
                self::fail('Expected access denial during handshake');
            } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
                self::assertSame(1045, $connection->connect_errno);
                self::assertSame($error->getMessage(), $connection->connect_error);
                self::assertFalse($connection->isConnected());
                self::assertFalse($connection->isBusy());
            }

            self::assertTrue($connection->connect());
            self::assertSame(0, $connection->connect_errno);
            self::assertSame('', $connection->connect_error);
        } finally {
            $connection->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testExplicitReconnectClearsThePreviousSessionsQueryError(): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, "\xff" . pack('v', 4031) . '#HY000The client was disconnected by the server because of inactivity.', 0);
            $peer->close();

            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            [, $command] = self::receivePacket($peer);
            self::assertSame("\x01", $command);
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        try {
            try {
                $client->rawQuery('SELECT 1');
                self::fail('Expected idle disconnect');
            } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
                self::assertSame(4031, $error->getCode());
                self::assertSame(4031, $connection->errno);
                self::assertStringContainsString('inactivity', $connection->error);
            }

            self::assertTrue($client->connect());
            self::assertSame($connection, $client->mysqlClient());
            self::assertTrue($connection->isConnected());
            self::assertSame(0, $connection->errno);
            self::assertSame('', $connection->error);
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    public function testIdleDisconnectReportsServerErrorAndPreservesTransactionLost(): void
    {
        foreach ([false, true] as $compress) {
            [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener) use ($compress): void {
                $peer = $listener->accept(1.0);
                self::acceptSession($peer, $compress);
                $receive = $compress ? self::receiveCompressed(...) : self::receivePacket(...);
                $send = $compress
                    ? static fn(string $payload, int $sequence) => self::sendCompressed($peer, self::classicPacket($payload, $sequence), $sequence)
                    : static fn(string $payload, int $sequence) => self::sendPacket($peer, $payload, $sequence);
                $receive($peer);
                $send(self::ok(3), 1);
                $receive($peer);
                $send("\xff" . pack('v', 4031) . '#HY000The client was disconnected by the server because of inactivity.', 0);
                $peer->close();
            });
            $config->setCompress($compress);
            $client->connect();
            $connection = $client->mysqlClient();
            self::assertTrue($connection->begin_transaction());
            $sql = 'SELECT id FROM items WHERE id IN (' . implode(',', range(1, 100)) . ')';
            try {
                $client->rawQuery($sql);
                self::fail('Expected idle disconnect');
            } catch (\EasySwoole\Mysqli\Exception\Exception $error) {
                self::assertSame(4031, $error->getCode());
                self::assertStringContainsString('inactivity', $error->getMessage());
                self::assertStringContainsString($sql, $error->getMessage());
                self::assertSame(4031, $connection->errno);
                self::assertFalse($connection->isConnected());
                self::assertTrue($connection->isTransactionLost());
                try {
                    $connection->rollback();
                    self::fail('Expected the lost transaction to reject rollback');
                } catch (\EasySwoole\Mysqli\Exception\TransactionLostException $lost) {
                    self::assertSame($connection->error, $lost->getCauseMessage());
                }
            } finally {
                $client->close();
            }
            $this->assertServerCompleted($completed);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPacketSequenceErrorPreservesExpectedNumberAfterClosingStream(bool $compress): void
    {
        [$client, $completed, $config] = $this->fakeServer(static function (Socket $listener) use ($compress): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer, $compress);
            if ($compress) {
                self::receiveCompressed($peer);
                self::sendCompressed($peer, self::classicPacket(self::ok(), 1), 9);
            } else {
                self::receivePacket($peer);
                self::sendPacket($peer, self::ok(), 9);
            }
            $peer->close();
        });
        $config->setCompress($compress);
        $client->connect();
        try {
            try {
                $client->rawQuery('SELECT 1');
                self::fail('Expected packet sequence error');
            } catch (\EasySwoole\Mysqli\Exception\ProtocolException $error) {
                $prefix = $compress ? 'MySQL compressed' : 'MySQL';
                self::assertStringContainsString("$prefix packet sequence mismatch: expected 1, got 9", $error->getMessage());
                self::assertFalse($client->mysqlClient()->isConnected());
            }
        } finally {
            $client->close();
        }
        $this->assertServerCompleted($completed);
    }

    private function assertConnectionTimeout(bool $explicit): void
    {
        [$client, $completed] = $this->fakeServer(static function (Socket $listener): void {
            $peer = $listener->accept(1.0);
            Coroutine::sleep(0.06);
            self::sendPacket($peer, self::handshake(), 0);
            self::receivePacket($peer);
            // 每次等待都未超过 0.1 秒，但累计时长会超过该预算。
            Coroutine::sleep(0.07);
            $peer->close();
        }, $explicit ? 0.5 : 0.1);
        $started = microtime(true);
        try {
            $client->connect($explicit ? 0.1 : null);
            self::fail('Expected a total operation timeout');
        } catch (TimeoutException $error) {
            self::assertGreaterThan(0.08, microtime(true) - $started);
            self::assertLessThan(0.2, microtime(true) - $started);
            self::assertNull($client->mysqlClient());
        }
        $this->assertServerCompleted($completed);
    }
}
