<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Exception;

/**
 * 事务因连接丢失而失效，禁止透明重连后继续执行。
 */
class TransactionLostException extends Exception
{
    /** 保留原异常及驱动首次记录事务失效的时间，不改变原异常的类型和内容。 */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly ?float $lostAt = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** 首次记录事务失效的 Unix 时间戳，单位为秒，包含小数。 */
    public function getLostAt(): ?float
    {
        return $this->lostAt;
    }
}
