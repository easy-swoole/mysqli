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
        $before = microtime(true);
        $state->disconnected(cause: $first);
        $after = microtime(true);
        $lostAt = null;
        foreach ([null, new \RuntimeException('cleanup failed')] as $later) {
            $state->disconnected(cause: $later);
            try { $state->assertUsable(); self::fail('Expected transaction loss'); }
            catch (TransactionLostException $error) {
                self::assertSame($first, $error->getPrevious());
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
            self::assertNull($error->getPrevious(), 'An unknown cause must not inherit the previous session failure');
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
        catch (TransactionLostException $error) { self::assertNull($error->getPrevious()); }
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
