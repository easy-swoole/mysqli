<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Tests;

use EasySwoole\Mysqli\Exception\TransactionLostException;
use EasySwoole\Mysqli\Protocol\SessionState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionStateTest extends TestCase
{
    public function testTransactionLossSurvivesRepeatedDisconnectsUntilExplicitClose(): void
    {
        $state = new SessionState();
        self::assertFalse($state->isConnected());
        self::assertSame(0, $state->generation());
        $state->established();
        $state->applyServerStatus(3);
        self::assertTrue($state->inTransaction());
        $state->disconnected();
        $state->disconnected();
        self::assertFalse($state->isConnected());
        self::assertFalse($state->inTransaction());
        self::assertTrue($state->isTransactionLost());
        try {
            $state->established();
            self::fail('Lost transaction must not silently reconnect');
        } catch (TransactionLostException) {
            self::assertSame(1, $state->generation());
        }
        $state->disconnected(true);
        self::assertFalse($state->isTransactionLost());
        $state->established();
        self::assertSame(2, $state->generation());
        self::assertTrue($state->isConnected());
    }

    public function testIdleDisconnectCanStartAnotherSession(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(2);
        $state->disconnected();
        self::assertFalse($state->isTransactionLost());
        $state->established();
        self::assertSame(2, $state->generation());
    }

    public function testFirstFailureAndTimestampSurviveRepeatedFailuresUntilExplicitClose(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        $first = new \RuntimeException('first disconnect', 32);
        $weak = \WeakReference::create($first);
        $before = microtime(true);
        $state->disconnected(cause: $first);
        $after = microtime(true);
        unset($first);
        // SessionState 仅保留标量摘要，不持有原异常对象，释放后立即回收。
        self::assertNull($weak->get());
        $lostAt = null;
        foreach ([null, new \RuntimeException('cleanup failed')] as $later) {
            $state->disconnected(cause: $later);
            try { $state->assertUsable(); self::fail('Expected transaction loss'); }
            catch (TransactionLostException $error) {
                self::assertNull($error->getPrevious());
                self::assertSame(\RuntimeException::class, $error->getCauseClass());
                self::assertSame(32, $error->getCauseCode());
                self::assertSame('first disconnect', $error->getCauseMessage());
                self::assertStringContainsString('(caused by RuntimeException#32: first disconnect)', $error->getMessage());
                self::assertGreaterThanOrEqual($before, $error->getLostAt());
                self::assertLessThanOrEqual($after, $error->getLostAt());
                $lostAt ??= $error->getLostAt();
                self::assertSame($lostAt, $error->getLostAt());
            }
        }
        $state->disconnected(true);
        $state->established();
        $state->applyServerStatus(3);
        $state->disconnected();
        try { $state->assertUsable(); self::fail('Expected another transaction loss'); }
        catch (TransactionLostException $error) {
            self::assertNull($error->getPrevious());
            self::assertNull($error->getCauseClass(), 'An unknown cause must not inherit the previous session failure');
            self::assertNull($error->getCauseCode());
            self::assertNull($error->getCauseMessage());
            self::assertStringNotContainsString('caused by', $error->getMessage());
            self::assertNotNull($error->getLostAt());
        }
    }

    public function testUnknownFailureDoesNotAcquireAnUnrelatedLaterCause(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        $state->disconnected();
        $state->disconnected(cause: new \RuntimeException('later failure'));
        try { $state->assertUsable(); self::fail('Expected transaction loss'); }
        catch (TransactionLostException $error) {
            self::assertNull($error->getPrevious());
            self::assertNull($error->getCauseClass());
            self::assertNull($error->getCauseCode());
            self::assertNull($error->getCauseMessage());
            self::assertStringNotContainsString('caused by', $error->getMessage());
        }
    }

    public function testCauseSummaryNormalizesWhitespaceAndTruncatesLongMessage(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        $longDetail = "line1\n\tline2 " . str_repeat('x', 250);
        $state->disconnected(cause: new \RuntimeException($longDetail));
        try { $state->assertUsable(); self::fail('Expected transaction loss'); }
        catch (TransactionLostException $error) {
            self::assertSame(\RuntimeException::class, $error->getCauseClass());
            self::assertSame(0, $error->getCauseCode());
            self::assertSame(200, strlen((string) $error->getCauseMessage()));
            self::assertStringEndsWith('...', (string) $error->getCauseMessage());
            self::assertStringContainsString('(caused by RuntimeException: line1 line2 ', $error->getMessage());
            self::assertStringEndsWith('...)', $error->getMessage());
            self::assertStringNotContainsString("\n", $error->getMessage());
            self::assertStringNotContainsString("\t", $error->getMessage());
        }
    }

    public function testCauseSummaryPreservesValidUtf8WhenTruncatingChineseMessage(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        $chineseDetail = '连接断开原因：' . str_repeat('中文异常消息测试', 40);
        $state->disconnected(cause: new \RuntimeException($chineseDetail, 2006));
        try { $state->assertUsable(); self::fail('Expected transaction loss'); }
        catch (TransactionLostException $error) {
            $causeMessage = (string) $error->getCauseMessage();
            self::assertSame(1, preg_match('//u', $causeMessage));
            self::assertSame(200, preg_match_all('/./u', $causeMessage));
            self::assertStringEndsWith('...', $causeMessage);
            self::assertNotEmpty(json_encode($causeMessage, JSON_THROW_ON_ERROR));
            self::assertNotEmpty(json_encode($error->getMessage(), JSON_THROW_ON_ERROR));
        }
    }

    public function testConfirmedChainedTransactionIsLostWithoutAnotherResponse(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        self::assertTrue($state->inTransaction());
        $state->disconnected();
        self::assertTrue($state->isTransactionLost());
    }

    #[DataProvider('serverErrors')]
    public function testServerErrorTransitionPreservesUsableSession(int $code, bool $inTransaction): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        $state->applyServerError($code);
        self::assertSame($inTransaction, $state->inTransaction());
        self::assertTrue($state->isConnected());
        self::assertFalse($state->isTransactionLost());
    }

    public static function serverErrors(): array
    {
        return ['deadlock' => [1213, false], 'lock wait timeout' => [1205, true], 'duplicate key' => [1062, true]];
    }

    public function testCompletedTransactionDoesNotBecomeLostOnRelease(): void
    {
        $state = new SessionState();
        $state->established();
        $state->applyServerStatus(3);
        $state->applyServerStatus(2);
        $state->disconnected();
        self::assertFalse($state->isTransactionLost());
        self::assertFalse($state->inTransaction());
    }
}
