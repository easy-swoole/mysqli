<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\Mysqli\Exception\{Exception, TimeoutException, TransactionLostException};
use EasySwoole\Mysqli\Tests\Support\FakeMysqlServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\{CanceledException, Channel, Socket};
use Swoole\Coroutine\TimeoutException as CoroutineTimeoutException;

final class TransactionLossTest extends TestCase
{
    use FakeMysqlServer;

    #[DataProvider('failures')]
    public function testFirstFailureSurvivesAllRejectedOperationsAndExplicitReconnect(string $mode, bool $prepared, bool $streamed): void
    {
        $ready = new Channel(1);
        [$client, $done] = $this->fakeServer(static function (Socket $listener) use ($ready, $mode, $prepared, $streamed): void {
            $peer = $listener->accept(1.0);
            self::acceptSession($peer);
            self::assertSame("\x16SELECT 7 AS value", self::receivePacket($peer)[1]);
            self::sendPreparedMetadata($peer, 7, 0, 'value', 8);
            self::assertSame("\x03BEGIN", self::receivePacket($peer)[1]);
            self::sendPacket($peer, self::ok(3), 1);
            if ($prepared) {
                self::assertSame("\x16SELECT 1 AS value", self::receivePacket($peer)[1]);
                self::sendPreparedMetadata($peer, 8, 0, 'value', 8);
            }
            self::receivePacket($peer);
            if ($streamed) {
                self::sendPacket($peer, "\x01", 1);
                self::sendPacket($peer, self::column('value', 8), 2);
                self::sendPacket($peer, self::eof(3), 3);
                self::sendPacket($peer, $prepared ? "\0\0" . pack('P', 1) : "\x011", 4);
            }
            if ($mode === 'server idle timeout') {
                self::sendPacket($peer, "\xff" . pack('v', 4031) . '#HY000The client was disconnected by the server', $streamed ? 5 : 1);
            }
            if ($mode !== 'disconnect') {
                if (!$streamed) { $ready->push(true); }
                // 失效会话不能收到任何后续 SQL、提交、回滚或语句关闭命令。
                self::assertSame('', $peer->recvAll(1, 3.0));
            }
            $peer->close();

            $peer = $listener->accept(3.0);
            self::acceptSession($peer);
            self::assertSame("\x03SELECT 99 AS value", self::receivePacket($peer)[1]);
            self::sendResultHeader($peer, 'value', 8, false);
            self::sendPacket($peer, "\x0299", 4);
            self::sendPacket($peer, self::eof(), 5);
            self::assertSame("\x03BEGIN", self::receivePacket($peer)[1]);
            self::sendPacket($peer, self::ok(3), 1);
            self::assertSame("\x03SELECT 2 AS value", self::receivePacket($peer)[1]);
            $peer->close();
        });
        $client->connect();
        $connection = $client->mysqlClient();
        $oldStatement = $client->prepare('SELECT 7 AS value');
        $client->rawQuery('BEGIN');
        $before = microtime(true);
        $finished = new Channel(1);
        $target = Coroutine::create(static function () use ($client, $mode, $prepared, $streamed, $ready, $finished): void {
            try {
                if ($mode === 'time limit') { Coroutine::setTimeLimit(1); }
                $timeout = $mode === 'timeout' ? 0.05 : 2.5;
                $argument = $prepared ? (new QueryBuilder())->raw('SELECT 1 AS value') : 'SELECT 1 AS value';
                if ($streamed) {
                    $stream = $prepared ? $client->iterate($argument, $timeout) : $client->rawIterate($argument, $timeout);
                    $iterator = $stream->getIterator();
                    $iterator->rewind();
                    self::assertSame(['value' => 1], $iterator->current());
                    $ready->push(true);
                    $iterator->next();
                } else {
                    $prepared ? $client->query($argument, $timeout) : $client->rawQuery($argument, $timeout);
                }
                $finished->push(null);
            } catch (\Throwable $error) { $finished->push($error); }
        });
        if ($mode === 'cancel' || $mode === 'default cancel') {
            self::assertTrue($ready->pop(1.0));
            $cancelled = new Channel(1);
            // 在当前读取挂起后取消，确保不是在业务等待中取消。
            \Swoole\Event::defer(static function () use ($target, $mode, $cancelled): void {
                $cancelled->push($mode === 'cancel' ? Coroutine::cancel($target, true) : Coroutine::cancel($target));
            });
            self::assertTrue($cancelled->pop(1.0));
        }
        $first = $finished->pop(3.0);
        $after = microtime(true);
        self::assertInstanceOf(match ($mode) {
            'cancel' => CanceledException::class,
            'time limit' => CoroutineTimeoutException::class,
            'timeout' => TimeoutException::class,
            default => Exception::class,
        }, $first);
        self::assertNotInstanceOf(TransactionLostException::class, $first);
        self::assertNull($first->getPrevious());
        if ($mode === 'server idle timeout') { self::assertSame(4031, $first->getCode()); }
        self::assertFalse($connection->isConnected());
        self::assertFalse($connection->isBusy());
        self::assertTrue($connection->isTransactionLost());
        $builder = (new QueryBuilder())->raw('SELECT 99 AS value');
        $lostAt = null;
        $expectedMessage = $mode === 'server idle timeout' ? 'The client was disconnected by the server' : $first->getMessage();
        foreach ([fn() => $client->rawQuery('SELECT 99 AS value'), fn() => $client->query($builder),
            fn() => $client->prepare('SELECT 99 AS value'), fn() => $client->rawIterate('SELECT 99 AS value'),
            fn() => $client->iterate($builder), fn() => $client->connect(),
            fn() => $connection->query('SELECT 99 AS value'), fn() => $connection->iterate('SELECT 99 AS value'),
            fn() => $connection->prepare('SELECT 99 AS value'), fn() => $connection->connect(),
            fn() => $connection->begin_transaction(), fn() => $connection->commit(), fn() => $connection->rollback(),
            fn() => $oldStatement->execute(), fn() => $oldStatement->iterate()] as $operation) {
            try { $operation(); self::fail('A lost transaction must reject every execution path'); }
            catch (TransactionLostException $error) {
                self::assertNull($error->getPrevious());
                self::assertSame($first::class, $error->getCauseClass());
                self::assertSame($first->getCode(), $error->getCauseCode());
                self::assertSame($expectedMessage, $error->getCauseMessage());
                self::assertStringContainsString('(caused by ', $error->getMessage());
                self::assertGreaterThanOrEqual($before, $error->getLostAt());
                self::assertLessThanOrEqual($after, $error->getLostAt());
                $lostAt ??= $error->getLostAt();
                self::assertSame($lostAt, $error->getLostAt());
            }
        }

        // 保留 Connection 对象重新建连，验证清理的是状态本身，而非只丢弃 Client 引用。
        $connection->close();
        self::assertFalse($connection->isTransactionLost());
        $client->connect();
        self::assertSame($connection, $client->mysqlClient());
        try { $oldStatement->execute(); self::fail('Old statements must not run in the new session'); }
        catch (\LogicException $error) { self::assertStringContainsString('expired MySQL session', $error->getMessage()); }
        $oldStatement->close();
        self::assertSame([['value' => 99]], $client->rawQuery('SELECT 99 AS value'));
        $client->rawQuery('BEGIN');
        try { $client->rawQuery('SELECT 2 AS value'); self::fail('Expected a new disconnect'); }
        catch (Exception $second) { self::assertNotInstanceOf(TransactionLostException::class, $second); }
        try { $connection->rollback(); self::fail('Expected a new transaction loss'); }
        catch (TransactionLostException $error) {
            self::assertNull($error->getPrevious());
            self::assertSame($second::class, $error->getCauseClass());
            self::assertSame($second->getCode(), $error->getCauseCode());
            self::assertSame($second->getMessage(), $error->getCauseMessage());
            self::assertGreaterThanOrEqual($lostAt, $error->getLostAt());
        }
        $client->close();
        self::assertFalse($connection->isTransactionLost());
        $this->assertServerCompleted($done);
    }

    public static function failures(): array
    {
        $modes = ['timeout', 'disconnect', 'server idle timeout', 'default cancel'];
        if (class_exists(CanceledException::class)) { $modes[] = 'cancel'; }
        if (class_exists(CoroutineTimeoutException::class)) { $modes[] = 'time limit'; }
        $cases = [];
        foreach ($modes as $mode) {
            $combinations = $mode === 'time limit'
                ? [[false, false], [true, true]]
                : [[false, false], [false, true], [true, false], [true, true]];
            foreach ($combinations as [$prepared, $streamed]) {
                $cases[$mode . ($prepared ? ' prepared' : ' text') . ($streamed ? ' stream' : ' buffered')]
                    = [$mode, $prepared, $streamed];
            }
        }
        return $cases;
    }
}
