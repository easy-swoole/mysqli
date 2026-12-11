<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Exception;

/**
 * 事务因连接丢失而失效，禁止透明重连后继续执行。
 */
class TransactionLostException extends Exception
{
    /** 保存首次失效的标量诊断信息，不持有原异常对象以避免引用环和堆栈内存滞留。 */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly ?float $lostAt = null,
        private readonly ?string $causeClass = null,
        private readonly int|string|null $causeCode = null,
        private readonly ?string $causeMessage = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** 首次记录事务失效的 Unix 时间戳，单位为秒，包含小数。 */
    public function getLostAt(): ?float
    {
        return $this->lostAt;
    }

    /** 导致事务首次失效的异常类名；未知原因时返回 null。 */
    public function getCauseClass(): ?string
    {
        return $this->causeClass;
    }

    /** 导致事务首次失效的异常错误码；未知原因时返回 null。 */
    public function getCauseCode(): int|string|null
    {
        return $this->causeCode;
    }

    /** 导致事务首次失效的异常消息摘要；未知原因时返回 null。 */
    public function getCauseMessage(): ?string
    {
        return $this->causeMessage;
    }
}
