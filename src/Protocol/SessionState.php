<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Protocol;

use EasySwoole\Mysqli\Exception\TransactionLostException;

/** @internal 服务端已确认的会话状态；传输细节由 PacketStream 负责。 */
final class SessionState
{
    private const SERVER_STATUS_IN_TRANS = 0x0001;

    private bool $connected = false;
    private bool $inTransaction = false;
    private bool $transactionLost = false;
    private ?string $transactionFailureClass = null;
    private int|string|null $transactionFailureCode = null;
    private ?string $transactionFailureMessage = null;
    private ?float $transactionLostAt = null;
    private int $generation = 0;

    public function established(): void
    {
        $this->assertUsable();
        $this->connected = true;
        $this->generation++;
    }

    public function disconnected(bool $intentional = false, ?\Throwable $cause = null): void
    {
        $this->endSession($intentional, $cause, null);
    }

    /** 服务端 ERR 的诊断摘要使用报文原文，其余失败沿用首次异常消息。 */
    public function endSession(bool $intentional, ?\Throwable $cause, ?string $serverMessage): void
    {
        if ($intentional) {
            $this->transactionFailureClass = null;
            $this->transactionFailureCode = null;
            $this->transactionFailureMessage = null;
            $this->transactionLostAt = null;
        } elseif (!$this->transactionLost && $this->inTransaction) {
            // 仅记录首次失效的标量摘要，不持有原异常对象，避免与连接形成引用环。
            $this->transactionLostAt = microtime(true);
            if ($cause !== null) {
                $this->transactionFailureClass = $cause::class;
                $code = $cause->getCode();
                $this->transactionFailureCode = is_int($code) || is_string($code) ? $code : null;
                $this->transactionFailureMessage = self::normalizeCauseMessage($serverMessage ?? $cause->getMessage());
            }
        }
        $this->transactionLost = !$intentional
            && ($this->transactionLost || $this->inTransaction);
        $this->connected = false;
        $this->inTransaction = false;
    }

    public function applyServerStatus(int $status): void
    {
        $this->inTransaction = ($status & self::SERVER_STATUS_IN_TRANS) !== 0;
    }

    public function applyServerError(int $code): void
    {
        // InnoDB 在错误 1213 时回滚整个事务；错误 1205 通常仅影响当前语句。
        if ($code === 1213) {
            $this->inTransaction = false;
        }
    }

    public function isConnected(): bool { return $this->connected; }
    public function inTransaction(): bool { return $this->connected && $this->inTransaction; }
    public function isTransactionLost(): bool { return $this->transactionLost; }
    public function generation(): int { return $this->generation; }

    public function assertUsable(): void
    {
        if ($this->transactionLost) {
            $message = 'MySQL transaction was lost; explicitly close the connection before starting a new session';
            if ($this->transactionFailureClass !== null) {
                $message .= ' (caused by ' . self::formatCauseSummary(
                    $this->transactionFailureClass,
                    $this->transactionFailureCode,
                    $this->transactionFailureMessage ?? '',
                ) . ')';
            }
            throw new TransactionLostException(
                $message,
                lostAt: $this->transactionLostAt,
                causeClass: $this->transactionFailureClass,
                causeCode: $this->transactionFailureCode,
                causeMessage: $this->transactionFailureMessage,
            );
        }
    }

    private static function normalizeCauseMessage(string $message): string
    {
        $detail = trim((string) preg_replace('/\s+/', ' ', $message));
        if (preg_match('//u', $detail) === 1) {
            if (preg_match('/\A(.{197}).{4,}\z/su', $detail, $matches) === 1) {
                return $matches[1] . '...';
            }
            return $detail;
        }
        if (strlen($detail) > 200) {
            return substr($detail, 0, 197) . '...';
        }
        return $detail;
    }

    private static function formatCauseSummary(string $class, int|string|null $code, string $detail): string
    {
        $shortClass = ($pos = strrpos($class, '\\')) !== false ? substr($class, $pos + 1) : $class;
        $label = $code !== null && $code !== 0 && $code !== '' ? "{$shortClass}#{$code}" : $shortClass;
        return $detail === '' ? $label : "{$label}: {$detail}";
    }
}
