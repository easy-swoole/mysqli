<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\{QueryBuilder, TlsMode};
use EasySwoole\Mysqli\Exception\{Exception, TransactionLostException};
use EasySwoole\Mysqli\Protocol\{Connection, PacketStream};
use EasySwoole\Mysqli\Tests\Support\FakeMysqlServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\{CanceledException, Channel, Socket};
use Swoole\Coroutine\TimeoutException as CoroutineTimeoutException;

final class CancellationTest extends TestCase
{
    use FakeMysqlServer;

    #[DataProvider('interruptedResponses')]
    public function testCancellationClosesIncompleteResponse(bool $prepared, bool $compressed, int $fragmentLength, string $mode): void
    {
        $ready = new Channel(1);
        [$client, $done, $config] = $this->fakeServer(static function (Socket $listener) use ($ready, $prepared, $compressed, $fragmentLength): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer, $compressed);
            if ($prepared) {
                $prepare = $compressed ? self::receiveCompressed($peer)[1] : self::receivePacket($peer)[1];
                if ($compressed) { $prepare = self::classicPayload($prepare, 0); }
                self::assertSame(0x16, ord($prepare[0]));
                if ($compressed) {
                    $metadata = self::classicPacket("\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
                    self::sendCompressed($peer, $metadata, 1);
                } else {
                    self::sendPacket($peer, "\0" . pack('VvvCv', 7, 0, 0, 0, 0), 1);
                }
            }
            $command = $compressed ? self::receiveCompressed($peer)[1] : self::receivePacket($peer)[1];
            if ($compressed) { $command = self::classicPayload($command, 0); }
            self::assertSame($prepared ? 0x17 : 0x03, ord($command[0]));
            $response = self::classicPacket(self::ok(), 1);
            if ($compressed) {
                $response = substr(pack('V', strlen($response)), 0, 3) . "\x01\0\0\0" . $response;
            }
            if ($fragmentLength > 0) {
                self::assertSame($fragmentLength, $peer->sendAll(substr($response, 0, $fragmentLength), 1.0));
            }
            $ready->push(true);
            // 会话失效后应直接收到 EOF，不能收到语句关闭或下一条命令。
            self::assertPeerClosed($peer, 3.0);
            $peer->close();
        });
        $config->setCompress($compressed);
        $config->setTimeout(5.0);
        $notifications = 0;
        $client->onQuery(static function () use (&$notifications): void { $notifications++; });
        $client->connect();
        $connection = $client->mysqlClient();
        $socket = $this->socket($connection);
        try {
            $error = $this->interruptWhenReady($ready, static function () use ($client, $prepared): void {
                if ($prepared) { $client->query((new QueryBuilder())->raw('SELECT 99 AS value')); }
                else { $client->rawQuery('SELECT 99 AS value'); }
            }, $mode);
            self::assertInstanceOf(match ($mode) {
                'default' => Exception::class,
                'exception' => CanceledException::class,
                'time_limit' => CoroutineTimeoutException::class,
            }, $error);
            self::assertNull($error->getPrevious());
            self::assertTrue($socket->isClosed());
            self::assertFalse($connection->isConnected());
            self::assertFalse($connection->isBusy());
            self::assertFalse($connection->isCompressionEnabled());
            self::assertSame(0, $notifications);
            try {
                $client->rawQuery('SELECT 1');
                self::fail('Cancelled sessions must require an explicit connection');
            } catch (Exception $failure) {
                self::assertStringContainsString('call connect() first', $failure->getMessage());
            }
        } finally { $client->close(); }
        $this->assertServerCompleted($done);
    }

    public static function interruptedResponses(): array
    {
        $cases = ['default cancellation' => [false, false, 0, 'default']];
        if (class_exists(CanceledException::class)) {
            $cases += [
                'text waiting' => [false, false, 0, 'exception'],
                'text partial header' => [false, false, 2, 'exception'],
                'text partial body' => [false, false, 6, 'exception'],
                'prepared waiting' => [true, false, 0, 'exception'],
                'prepared partial header' => [true, false, 2, 'exception'],
                'prepared partial body' => [true, false, 6, 'exception'],
                'compressed text partial header' => [false, true, 3, 'exception'],
                'compressed text partial body' => [false, true, 9, 'exception'],
                'compressed prepared partial header' => [true, true, 3, 'exception'],
                'compressed prepared partial body' => [true, true, 9, 'exception'],
            ];
        }
        if (class_exists(CoroutineTimeoutException::class)) {
            $cases += [
                'text time limit partial header' => [false, false, 2, 'time_limit'],
                'prepared time limit partial body' => [true, false, 6, 'time_limit'],
                'compressed text time limit partial body' => [false, true, 9, 'time_limit'],
                'compressed prepared time limit partial header' => [true, true, 3, 'time_limit'],
            ];
        }
        return $cases;
    }

    #[DataProvider('cancellationModes')]
    public function testCancellationPreservesConfirmedTransactionLoss(bool $throw): void
    {
        $ready = new Channel(1);
        [$client, $done] = $this->fakeServer(static function (Socket $listener) use ($ready): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::assertSame("\x03BEGIN", self::receivePacket($peer)[1]);
            self::sendPacket($peer, self::ok(3), 1);
            self::receivePacket($peer);
            $ready->push(true);
            self::assertSame('', $peer->recvAll(1, 1.0));
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $client->rawQuery('BEGIN');
        self::assertTrue($connection->inTransaction());
        $error = $this->interruptWhenReady($ready, static fn() => $client->rawQuery('SELECT 99'), $throw ? 'exception' : 'default');
        self::assertInstanceOf($throw ? CanceledException::class : Exception::class, $error);
        self::assertFalse($connection->isConnected());
        self::assertTrue($connection->isTransactionLost());
        foreach ([fn() => $client->rawQuery('SELECT 1'), fn() => $client->connect()] as $operation) {
            try { $operation(); self::fail('A lost transaction must prevent further commands'); }
            catch (TransactionLostException) { self::addToAssertionCount(1); }
        }
        $client->close();
        self::assertFalse($connection->isTransactionLost());
        $this->assertServerCompleted($done);
    }

    #[DataProvider('handshakePhases')]
    public function testCancellationDuringConnectionClosesTransport(string $phase, bool $throw): void
    {
        $ready = new Channel(1);
        [, $done, $config] = $this->fakeServer(static function (Socket $listener) use ($phase, $ready): void {
            $peer = $listener->accept(1.0);
            if ($phase === 'handshake') {
                self::assertSame(2, $peer->sendAll(substr(self::classicPacket(self::handshake(), 0), 0, 2), 1.0));
            } else {
                $handshake = self::handshake();
                if ($phase === 'tls') {
                    $capabilityOffset = 1 + strlen('8.0.0-test') + 1 + 4 + 8 + 1;
                    $handshake[$capabilityOffset + 1] = chr(ord($handshake[$capabilityOffset + 1]) | 0x08);
                }
                self::sendPacket($peer, $handshake, 0);
                $response = self::receivePacket($peer)[1];
                if ($phase === 'tls') {
                    self::assertSame(32, strlen($response));
                    self::assertNotEmpty($peer->recv(65536, 1.0));
                }
            }
            $ready->push(true);
            self::assertPeerClosed($peer);
            $peer->close();
        });
        if ($phase === 'tls') { $config->setTlsMode(TlsMode::Required); }
        $connection = new Connection($config);
        $finished = new Channel(1);
        $target = Coroutine::create(static function () use ($connection, $finished): void {
            try { $connection->connect(); $finished->push(null); }
            catch (\Throwable $error) { $finished->push($error); }
        });
        self::assertTrue($ready->pop(1.0));
        $socket = $this->socket($connection);
        $cancelled = new Channel(1);
        // 让建连协程进入握手读取后再取消，避免取消到 TCP 建连阶段。
        \Swoole\Event::defer(static function () use ($cancelled, $target, $throw): void {
            $cancelled->push($throw ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
        });
        self::assertTrue($cancelled->pop(1.0));
        $error = $finished->pop(1.0);
        self::assertInstanceOf($throw ? CanceledException::class : Exception::class, $error);
        if (!$throw) {
            self::assertStringContainsString($phase === 'tls' ? 'TLS handshake' : $phase, $error->getMessage());
        }
        self::assertNull($error->getPrevious());
        self::assertTrue($socket->isClosed());
        self::assertFalse($connection->isConnected());
        self::assertFalse($connection->isBusy());
        self::assertFalse($connection->isTlsEnabled());
        $connection->close();
        $this->assertServerCompleted($done);
    }

    public static function handshakePhases(): array
    {
        $cases = [];
        foreach (self::cancellationModes() as $name => [$throw]) {
            foreach (['handshake', 'authentication', 'tls'] as $phase) {
                $cases["{$phase} {$name}"] = [$phase, $throw];
            }
        }
        return $cases;
    }

    #[DataProvider('cancellationModes')]
    public function testCancellationDuringSendClosesTransport(bool $throw): void
    {
        $release = new Channel(1);
        [$client, $done] = $this->fakeServer(static function (Socket $listener) use ($release): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::assertTrue($release->pop(1.0));
            $received = 0;
            while (($bytes = $peer->recv(65536, 1.0)) !== '') {
                if ($bytes === false) {
                    self::assertSame(SOCKET_ECONNRESET, $peer->errCode);
                    break;
                }
                $received += strlen($bytes);
            }
            self::assertGreaterThan(0, $received);
            self::assertLessThan(4 * 1024 * 1024, $received);
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $socket = $this->socket($connection);
        self::assertTrue($socket->setOption(SOL_SOCKET, SO_SNDBUF, 4096));
        $error = $this->runUntilException(static function () use ($client, $throw): void {
            $target = Coroutine::getCid();
            \Swoole\Event::defer(static fn() => $throw ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
            $client->rawQuery("SELECT '" . str_repeat('x', 4 * 1024 * 1024) . "' AS value");
        });
        self::assertInstanceOf($throw ? CanceledException::class : Exception::class, $error);
        self::assertTrue($socket->isClosed());
        self::assertFalse($connection->isConnected());
        $release->push(true);
        $client->close();
        $this->assertServerCompleted($done);
    }

    #[DataProvider('streamPhases')]
    public function testStreamingCancellationClosesTransport(bool $prepared, bool $readingRows, string $mode): void
    {
        $ready = new Channel(1);
        [$client, $done, $config] = $this->fakeServer(static function (Socket $listener) use ($prepared, $readingRows, $ready): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            if ($prepared) {
                self::receivePacket($peer);
                self::sendPreparedMetadata($peer, 7, 0, 'value', 8);
            }
            self::receivePacket($peer);
            if ($readingRows) {
                self::sendResultHeader($peer, 'value', 8, $prepared);
                self::sendPacket($peer, $prepared ? "\0\0" . pack('P', 1) : "\x011", 4);
            } else {
                $ready->push(true);
            }
            self::assertPeerClosed($peer, 3.0);
            $peer->close();
        });
        $config->setTimeout(5.0);
        $client->connect();
        $connection = $client->mysqlClient();
        $socket = $this->socket($connection);
        $result = null;
        $operation = static function () use ($client, $prepared, $readingRows, $mode, &$result): void {
            $result = $prepared
                ? $client->iterate((new QueryBuilder())->raw('SELECT 1 AS value'))
                : $client->rawIterate('SELECT 1 AS value');
            $iterator = $result->getIterator();
            $iterator->rewind();
            if ($readingRows) {
                self::assertSame(['value' => 1], $iterator->current());
                if ($mode === 'time_limit') {
                    Coroutine::setTimeLimit(1);
                } else {
                    $target = Coroutine::getCid();
                    // 下一次调度发生在读取第二行时，避免依赖固定睡眠制造取消时序。
                    \Swoole\Event::defer(static fn() => $mode === 'exception' ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
                }
                $iterator->next();
            }
        };
        $error = $readingRows ? $this->runUntilException($operation) : $this->interruptWhenReady($ready, $operation, $mode);
        self::assertInstanceOf(match ($mode) {
            'default' => Exception::class,
            'exception' => CanceledException::class,
            'time_limit' => CoroutineTimeoutException::class,
        }, $error);
        self::assertNull($error->getPrevious());
        self::assertTrue($socket->isClosed());
        self::assertFalse($connection->isConnected());
        self::assertFalse($connection->isBusy());
        if ($readingRows) {
            self::assertTrue($result->isClosed());
            self::assertFalse($result->isComplete());
            self::assertSame(1, $result->getRowsRead());
        }
        $client->close();
        $this->assertServerCompleted($done);
    }

    public static function streamPhases(): array
    {
        $cases = [];
        foreach (self::businessWaitModes() as $name => [$mode]) {
            foreach (['text header' => [false, false], 'prepared header' => [true, false],
                'text row' => [false, true], 'prepared row' => [true, true]] as $phase => $arguments) {
                $cases["{$phase} {$name}"] = [...$arguments, $mode];
            }
        }
        return $cases;
    }

    #[DataProvider('businessWaitModes')]
    public function testCancellationDuringBusinessWaitKeepsCompletedSessionUsable(string $mode): void
    {
        $ready = new Channel(1);
        $resume = new Channel(1);
        [$client, $done] = $this->fakeServer(static function (Socket $listener) use ($resume): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::receivePacket($peer);
            self::sendPacket($peer, self::ok(), 1);
            self::assertTrue($resume->pop(3.0));
            self::assertSame("\x03SELECT 99 AS value", self::receivePacket($peer)[1]);
            self::sendResultHeader($peer, 'value', 8, false);
            self::sendPacket($peer, "\x0299", 4);
            self::sendPacket($peer, self::eof(), 5);
            self::assertSame("\x01", self::receivePacket($peer)[1]);
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $socket = $this->socket($connection);
        $error = $this->interruptWhenReady($ready, static function () use ($client, $ready): void {
            self::assertTrue($client->rawQuery('SET @cancellation_probe = 1'));
            $ready->push(true);
            // 使用独立的业务通道等待，取消不涉及 MySQL Socket。
            (new Channel(1))->pop(10.0);
        }, $mode);
        if ($mode === 'default') { self::assertNull($error); }
        else {
            self::assertInstanceOf($mode === 'time_limit' ? CoroutineTimeoutException::class : CanceledException::class, $error);
            self::assertNull($error->getPrevious());
        }
        self::assertFalse($socket->isClosed());
        self::assertTrue($connection->isConnected());
        $resume->push(true);
        self::assertSame([['value' => 99]], $client->rawQuery('SELECT 99 AS value'));
        $client->close();
        $this->assertServerCompleted($done);
    }

    #[DataProvider('businessWaitModes')]
    public function testPingPreservesCoroutineInterruptions(string $mode): void
    {
        $ready = new Channel(1);
        [$client, $done, $config] = $this->fakeServer(static function (Socket $listener) use ($ready): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::assertSame("\x0e", self::receivePacket($peer)[1]);
            $ready->push(true);
            self::assertPeerClosed($peer, 3.0);
            $peer->close();
        });
        $config->setTimeout(5.0);
        $client->connect();
        $connection = $client->mysqlClient();
        $error = $this->interruptWhenReady($ready, static function () use ($client): void {
            self::assertFalse($client->ping());
        }, $mode);
        $this->assertServerCompleted($done);
        self::assertFalse($connection->isConnected());
        self::assertFalse($connection->isBusy());
        if ($mode === 'default') {
            self::assertNull($error);
        } else {
            self::assertInstanceOf($mode === 'time_limit' ? CoroutineTimeoutException::class : CanceledException::class, $error);
        }
    }

    public static function cancellationModes(): array
    {
        $modes = ['default cancellation' => [false]];
        if (class_exists(CanceledException::class)) { $modes['exception cancellation'] = [true]; }
        return $modes;
    }

    public static function businessWaitModes(): array
    {
        $cases = ['default cancellation' => ['default']];
        if (class_exists(CanceledException::class)) { $cases['exception cancellation'] = ['exception']; }
        if (class_exists(CoroutineTimeoutException::class)) { $cases['execution time limit'] = ['time_limit']; }
        return $cases;
    }

    private function socket(Connection $connection): Socket
    {
        $stream = (new \ReflectionProperty(Connection::class, 'stream'))->getValue($connection);
        return (new \ReflectionProperty(PacketStream::class, 'socket'))->getValue($stream);
    }

    private static function assertPeerClosed(Socket $peer, float $timeout = 1.0): void
    {
        $data = $peer->recvAll(1, $timeout);
        if ($data === false) {
            // 关闭时若还有未读数据，TCP 对端可能收到 RST。
            self::assertSame(SOCKET_ECONNRESET, $peer->errCode);
        } else {
            self::assertSame('', $data);
        }
    }

    private function interruptWhenReady(Channel $ready, callable $operation, string $mode = 'exception'): ?\Throwable
    {
        $finished = new Channel(1);
        $target = Coroutine::create(static function () use ($operation, $finished, $mode): void {
            try {
                if ($mode === 'time_limit') { Coroutine::setTimeLimit(1); }
                $operation();
                $finished->push(null);
            } catch (\Throwable $error) { $finished->push($error); }
        });
        self::assertTrue($ready->pop(1.0));
        if ($mode !== 'time_limit') {
            $cancelled = new Channel(1);
            \Swoole\Event::defer(static function () use ($cancelled, $target, $mode): void {
                $cancelled->push($mode === 'exception' ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
            });
            self::assertTrue($cancelled->pop(1.0));
        }
        $error = $finished->pop(3.0);
        if ($error !== null) { self::assertInstanceOf(\Throwable::class, $error); }
        return $error;
    }

    private function runUntilException(callable $operation): \Throwable
    {
        $finished = new Channel(1);
        Coroutine::create(static function () use ($operation, $finished): void {
            try { $operation(); $finished->push(null); }
            catch (\Throwable $error) { $finished->push($error); }
        });
        $error = $finished->pop(3.0);
        self::assertInstanceOf(\Throwable::class, $error);
        return $error;
    }
}
