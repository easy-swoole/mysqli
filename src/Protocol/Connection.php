<?php

declare(strict_types=1);

namespace EasySwoole\Mysqli\Protocol;

use EasySwoole\Mysqli\Config;
use EasySwoole\Mysqli\Transaction\TransactionStartFlags;
use EasySwoole\Mysqli\Transaction\TransactionCompletionFlags;
use EasySwoole\Mysqli\Exception\Exception;
use EasySwoole\Mysqli\Exception\ProtocolException;
use EasySwoole\Mysqli\Exception\TimeoutException;
use EasySwoole\Mysqli\Exception\UnsupportedOperationException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\TimeoutException as CoroutineTimeoutException;

final class Connection
{
    private const COM_QUIT = 0x01;
    private const COM_QUERY = 0x03;
    private const COM_PING = 0x0e;
    private const COM_STMT_PREPARE = 0x16;
    private const COM_STMT_EXECUTE = 0x17;
    private const COM_STMT_CLOSE = 0x19;

    private const SERVER_MORE_RESULTS_EXISTS = 0x0008;

    private PacketStream $stream;
    private SessionState $state;
    private bool $busy = false;

    public string $connect_error = '';
    public int $connect_errno = 0;
    public string $error = '';
    public int $errno = 0;
    public int|string $insert_id = 0;
    public int|string $affected_rows = 0;

    /**
     * 保存连接配置并初始化传输及会话状态。
     */
    public function __construct(private readonly Config $config)
    {
        $this->stream = new PacketStream();
        $this->state = new SessionState();
    }

    /**
     * 在并发保护下建立连接。
     */
    public function connect(?float $timeout = null): bool
    {
        return $this->guard(fn(): bool => $this->connectInternal($timeout));
    }

    /**
     * 在截止时间内完成建连、认证和字符集设置。
     */
    private function connectInternal(?float $timeout): bool
    {
        $maxConnectTime = $this->config->getMaxConnectTime();
        $deadline = Deadline::after($timeout ?? $maxConnectTime);
        $this->assertTransactionUsable();
        if ($this->isConnected()) {
            return true;
        }
        $this->invalidateConnection();
        $this->resetMetadata();
        $this->connect_error = '';
        $this->connect_errno = 0;
        if ($timeout !== null) {
            $deadline = $deadline->cappedBy($maxConnectTime);
        }
        try {
            [$tlsOptions, $expectedName] = TlsOptions::handshakeConfiguration($this->config);
            $this->stream->connect($this->config->getHost(), $this->config->getPort(), $deadline, $tlsOptions !== null);
            $handshake = $this->stream->readPacket($deadline, 'handshake');
            $authenticator = new Authenticator(
                $this->config,
                $this->stream,
                function (string $packet, string $context): void { $this->throwIfError($packet, $context); },
                function (string $packet): void { $this->applyOk($packet); },
            );
            $authenticator->authenticateWithOptions($handshake, $deadline, $tlsOptions, $expectedName);
            $charsetSql = self::charsetSql($this->config->getCharset());
            $this->stream->beginCommand();
            $this->stream->writePacket(chr(self::COM_QUERY) . $charsetSql, $deadline, 'charset');
            $this->readResponse($deadline, false, 'SET NAMES');
            $this->state->established();
            return true;
        } catch (\Throwable $error) {
            $this->connect_errno = $error->getCode();
            $this->connect_error = $error->getMessage();
            throw $error;
        }
    }

    /**
     * 判断连接和底层 Socket 是否仍然有效。
     */
    public function isConnected(): bool
    {
        return $this->state->isConnected() && $this->stream->isOpen();
    }

    /**
     * 判断当前连接是否正在执行操作。
     */
    public function isBusy(): bool
    {
        return $this->busy;
    }

    /** 当前有效连接是否已完成 TLS 握手和所配置的证书校验。 */
    public function isTlsEnabled(): bool { return $this->stream->isTlsEnabled(); }

    /** 获取实际协商后的协议压缩状态。 */
    public function isCompressionEnabled(): bool
    {
        return $this->stream->isCompressionEnabled();
    }

    /**
     * 通过文本协议发送 SQL 并读取结果。
     */
    public function query(string $sql, ?float $timeout = null): array|bool
    {
        return $this->command(self::COM_QUERY, $sql, $timeout);
    }

    /** @internal 使用调用方的查询截止时间。 */
    public function queryWithDeadline(string $sql, Deadline $deadline): array|bool
    {
        return $this->command(self::COM_QUERY, $sql, $deadline);
    }

    /** 按行读取文本协议结果；结果流关闭前独占连接。 */
    public function iterate(string $sql, ?float $timeout = null): ResultStream
    {
        return $this->iterateWithDeadline($sql, $this->resolveDeadline($timeout));
    }

    /** @internal 使用调用方的查询截止时间。 */
    public function iterateWithDeadline(string $sql, Deadline $deadline): ResultStream
    {
        return $this->startStream(function () use ($sql, $deadline): void {
            $this->writeTextCommand(self::COM_QUERY, $sql, $deadline);
        }, $deadline, false, $sql);
    }

    /**
     * 在服务端创建预处理语句并读取语句信息。
     */
    public function prepare(string $sql, ?float $timeout = null): Statement
    {
        return $this->prepareWithDeadline($sql, $timeout);
    }

    /** @internal 沿用当前操作的绝对截止时间。 */
    public function prepareWithDeadline(string $sql, Deadline|float|null $timeout): Statement
    {
        return $this->guard(function () use ($sql, $timeout): Statement {
            $this->assertSupportedSql($sql);
            $deadline = $this->resolveDeadline($timeout);
            $this->requireConnected();
            $this->resetError();
            $this->stream->beginCommand();
            $this->stream->writePacket(chr(self::COM_STMT_PREPARE) . $sql, $deadline, 'prepare');
            $packet = $this->stream->readPacket($deadline, 'prepare');
            $this->throwIfError($packet, $sql);
            [$statementId, $columnCount, $parameterCount, $warningCount] = ResultDecoder::parsePrepareOk($packet);

            $this->consumeDefinitions($parameterCount, $deadline);
            $this->consumeDefinitions($columnCount, $deadline);
            return new Statement($this, $statementId, $sql, $parameterCount, $columnCount, $warningCount, $this->state->generation());
        });
    }

    /**
     * 验证语句会话、编码参数并读取执行结果。
     */
    public function executeStatement(Statement $statement, array $parameters, ?float $timeout): array|bool
    {
        return $this->executeWithDeadline($statement, $parameters, $timeout);
    }

    /** @internal 沿用当前操作的绝对截止时间。 */
    public function executeWithDeadline(Statement $statement, array $parameters, Deadline|float|null $timeout): array|bool
    {
        $this->assertParameterCount($statement, $parameters);

        return $this->guard(function () use ($statement, $parameters, $timeout): array|bool {
            $deadline = $this->resolveDeadline($timeout);
            $this->writeStatementCommand($statement, $parameters, $deadline);
            return $this->readResponse($deadline, true, $statement->getSql());
        });
    }

    /** 按行读取预处理结果，沿用语句会话校验及单次操作超时预算。 */
    public function iterateStatement(Statement $statement, array $parameters, ?float $timeout): ResultStream
    {
        return $this->iterateStatementWithDeadline($statement, $parameters, $timeout);
    }

    /** @internal 沿用当前操作的绝对截止时间。 */
    public function iterateStatementWithDeadline(Statement $statement, array $parameters, Deadline|float|null $timeout): ResultStream
    {
        $this->assertParameterCount($statement, $parameters);
        $deadline = $this->resolveDeadline($timeout);
        return $this->startStream(function () use ($statement, $parameters, $deadline): void {
            $this->writeStatementCommand($statement, $parameters, $deadline);
        }, $deadline, true, $statement->getSql(), $statement);
    }

    /** 参数校验保持在命令并发保护与 I/O 之前，缓冲和流式入口共用。 */
    private function assertParameterCount(Statement $statement, array $parameters): void
    {
        if (count($parameters) !== $statement->getParameterCount()) {
            throw new \InvalidArgumentException(sprintf(
                'Statement expects %d parameters, %d given',
                $statement->getParameterCount(),
                count($parameters),
            ));
        }
    }

    /** 共享预处理会话检查和分段参数编码，缓冲与流式读取使用同一命令格式。 */
    private function writeStatementCommand(Statement $statement, array $parameters, Deadline $deadline): void
    {
        if (!$statement->belongsTo($this)) {
            throw new \LogicException('The prepared statement belongs to a different MySQL connection');
        }
        $this->assertStatementGeneration($statement->getGeneration());
        [$nullBitmap, $types, $values] = ParameterEncoder::encode($parameters);
        $payload = chr(self::COM_STMT_EXECUTE) . pack('V', $statement->getId())
            . "\0" . pack('V', 1) . $nullBitmap
            . ($parameters === [] ? '' : "\1" . $types);
        $this->resetMetadata();
        $this->stream->beginCommand();
        $this->stream->writePacketParts([$payload, ...$values], $deadline, 'execute');
    }

    /** 开始流式响应，并把并发保护延长至 EOF 或显式关闭。 */
    private function startStream(callable $send, Deadline $deadline, bool $binary, string $sql, ?Statement $owner = null): ResultStream
    {
        return $this->guard(function () use ($send, $deadline, $binary, $sql, $owner): ResultStream {
            $send();
            $columns = $this->readResultHeader($deadline, $sql);
            if ($columns === null) {
                return ResultStream::completedEmpty();
            }
            // ERR 报文结束当前响应，即使流没有成功读到 EOF。
            $serverError = false;
            // 关闭回调持有预处理语句，避免读取期间因语句销毁而发送关闭命令。
            return new ResultStream(
                function () use ($deadline, $binary, $sql, $columns, &$serverError): ?array {
                    try {
                        return $this->readResultRow($deadline, $binary, $sql, $columns, $serverError);
                    } catch (\Throwable $error) {
                        // 逐行读取已离开 guard()，在结果流释放占用前保存首次失效原因。
                        if (!$serverError) { $this->invalidateConnection(cause: $error); }
                        throw $error;
                    }
                },
                function (bool $complete, int $rows) use ($owner, &$serverError): void {
                    try {
                        if ($complete) {
                            $this->affected_rows = $rows;
                        } elseif (!$serverError && $this->state->isConnected()) {
                            $this->invalidateConnection();
                        }
                    } finally {
                        $this->busy = false;
                    }
                },
            );
        }, streaming: true);
    }

    /**
     * 检查语句是否仍属于当前有效会话。
     */
    private function assertStatementGeneration(int $generation): void
    {
        $this->assertTransactionUsable();
        if (!$this->isConnected() || $generation !== $this->state->generation()) {
            throw new \LogicException('The prepared statement belongs to an expired MySQL session');
        }
    }

    /**
     * 关闭当前会话中的语句，预算耗尽时丢弃连接。
     */
    public function closeStatement(int $statementId, ?int $generation = null, ?float $timeout = null): void
    {
        $this->closeStatementWithDeadline($statementId, $generation, $timeout);
    }

    /** @internal 截止时间耗尽时断开会话，以释放服务端语句。 */
    public function closeStatementWithDeadline(int $statementId, ?int $generation, Deadline|float|null $timeout): void
    {
        // 已失效的语句不得将自身 ID 发送到其他服务端会话。
        if (!$this->isConnected() || ($generation !== null && $generation !== $this->state->generation())) {
            return;
        }
        $this->guard(function () use ($statementId, $timeout): void {
            $remaining = $timeout instanceof Deadline ? $timeout->remainingOrZero() : $timeout;
            if ($remaining !== null && $remaining <= 0) {
                $this->invalidateConnection();
                return;
            }
            $this->stream->beginCommand();
            $this->stream->writePacket(chr(self::COM_STMT_CLOSE) . pack('V', $statementId), $this->resolveDeadline($timeout), 'close statement');
        });
    }

    /**
     * 向服务端发送探测命令以检查连接。
     */
    public function ping(): bool
    {
        return $this->command(self::COM_PING, '', null) === true;
    }

    /**
     * 开始数据库事务，flags 支持一致性快照、只读或读写模式。
     */
    public function begin_transaction(TransactionStartFlags $flags = TransactionStartFlags::None): bool
    {
        return $this->query($flags->toSql()) === true;
    }

    /**
     * 提交当前事务，flags 支持 CHAIN、NO CHAIN、RELEASE 和 NO RELEASE。
     */
    public function commit(TransactionCompletionFlags $flags = TransactionCompletionFlags::None): bool
    {
        return $this->finishTransaction('COMMIT', $flags);
    }

    /**
     * 回滚当前事务，flags 支持 CHAIN、NO CHAIN、RELEASE 和 NO RELEASE。
     */
    public function rollback(TransactionCompletionFlags $flags = TransactionCompletionFlags::None): bool
    {
        return $this->finishTransaction('ROLLBACK', $flags);
    }

    private function finishTransaction(string $sql, TransactionCompletionFlags $flags): bool
    {
        return $this->command(self::COM_QUERY, $sql . $flags->toSqlSuffix(), null, $flags) === true;
    }

    /**
     * 切换当前数据库。
     */
    public function select_db(string $database): bool
    {
        $escaped = str_replace('`', '``', $database);
        return $this->query("USE `{$escaped}`") === true;
    }

    /**
     * 验证并设置连接字符集。
     */
    public function set_charset(string $charset): bool
    {
        return $this->query(self::charsetSql($charset)) === true;
    }

    private static function charsetSql(string $charset): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            throw new \InvalidArgumentException('Invalid MySQL charset');
        }
        return "SET NAMES {$charset}";
    }

    /**
     * 在并发保护下关闭连接。
     */
    public function close(): bool
    {
        return $this->guard(fn(): bool => $this->closeInternal());
    }

    /**
     * 尝试发送退出命令并关闭 Socket。
     */
    private function closeInternal(): bool
    {
        if ($this->isConnected()) {
            try {
                $this->stream->beginCommand();
                $this->stream->writePacket(chr(self::COM_QUIT), Deadline::after(min(0.1, $this->config->getTimeout())), 'quit');
            } catch (\Throwable) {
            }
        }
        $this->invalidateConnection(true);
        return true;
    }

    /**
     * 在共享超时预算内发送命令并读取响应。
     */
    private function command(int $command, string $payload, Deadline|float|null $timeout, ?TransactionCompletionFlags $completion = null): array|bool
    {
        return $this->guard(function () use ($command, $payload, $timeout, $completion): array|bool {
            $deadline = $this->writeTextCommand($command, $payload, $timeout);
            $result = $this->readResponse($deadline, false, $payload);
            if ($completion?->releasesConnection()) {
                $this->invalidateConnection(true);
            }
            return $result;
        });
    }

    private function resolveDeadline(Deadline|float|null $timeout): Deadline
    {
        return $timeout instanceof Deadline ? $timeout : Deadline::after($timeout ?? $this->config->getTimeout());
    }

    /** 缓冲和流式查询共用文本命令的检查和发包顺序。 */
    private function writeTextCommand(int $command, string $payload, Deadline|float|null $timeout): Deadline
    {
        if ($command === self::COM_QUERY) {
            $this->assertSupportedSql($payload);
        }
        $deadline = $this->resolveDeadline($timeout);
        $this->requireConnected();
        $this->resetMetadata();
        $this->stream->beginCommand();
        $this->stream->writePacket(chr($command) . $payload, $deadline, 'query');
        return $deadline;
    }

    /** 拒绝以 CALL 开头的语句。 */
    private function assertSupportedSql(string $sql): void
    {
        if (preg_match('/\A[\x09-\x0d ]*CALL(?![a-zA-Z0-9_$\x80-\xff])/i', $sql)) {
            throw new UnsupportedOperationException('Stored procedure calls (CALL) are not supported by this client');
        }
    }

    /**
     * 解析服务端响应，返回结果行或执行成功标志。
     */
    private function readResponse(Deadline $deadline, bool $binary, string $sql): array|bool
    {
        $columns = $this->readResultHeader($deadline, $sql);
        if ($columns === null) { return true; }
        $rows = [];
        while (($row = $this->readResultRow($deadline, $binary, $sql, $columns)) !== null) {
            $rows[] = $row;
        }
        $this->affected_rows = count($rows);
        return $rows;
    }

    /** 读取结果元数据；普通 OK 响应返回 null。 */
    private function readResultHeader(Deadline $deadline, string $sql): ?array
    {
        $packet = $this->stream->readPacket($deadline, 'query');
        $this->throwIfError($packet, $sql);
        $headerOffset = 0;
        $header = Codec::int1($packet, $headerOffset);
        if ($header === 0x00) {
            $this->applyOk($packet);
            return null;
        }
        if ($header === 0xfb) {
            throw new ProtocolException('LOCAL INFILE is not supported');
        }

        $offset = 0;
        $columnCount = Codec::lenencInt($packet, $offset);
        if (!is_int($columnCount)) {
            throw new ProtocolException('Malformed result-set header');
        }
        $columns = [];
        for ($i = 0; $i < $columnCount; $i++) {
            $columns[] = ResultDecoder::parseColumn($this->stream->readPacket($deadline, 'column metadata'));
        }
        $terminator = $this->stream->readPacket($deadline, 'column terminator');
        $this->throwIfError($terminator, $sql);
        if ($this->isEof($terminator)) {
            $this->state->applyServerStatus(ResultDecoder::parseEofStatus($terminator));
        } elseif (str_starts_with($terminator, "\0")) {
            $this->applyOk($terminator);
        } else {
            throw new ProtocolException('Malformed result-set column terminator');
        }

        return $columns;
    }

    /** 只读取当前行，不缓存其他行；EOF 时同步事务状态。 */
    private function readResultRow(Deadline $deadline, bool $binary, string $sql, array $columns, ?bool &$serverError = null): ?array
    {
        $row = $this->stream->readPacket($deadline, 'result row');
        $this->throwIfError($row, $sql, $serverError);
        if ($this->isEof($row)) {
            $this->applyResultStatus(ResultDecoder::parseEofStatus($row));
            return null;
        }
        return $binary ? ResultDecoder::parseBinaryRow($row, $columns) : ResultDecoder::parseTextRow($row, $columns);
    }

    /**
     * 读取预处理语句的参数或字段定义。
     */
    private function consumeDefinitions(int $count, Deadline $deadline): void
    {
        for ($i = 0; $i < $count; $i++) {
            $packet = $this->stream->readPacket($deadline, 'prepare metadata');
            $this->throwIfError($packet, 'prepare');
        }
        if ($count > 0) {
            $terminator = $this->stream->readPacket($deadline, 'prepare metadata terminator');
            $this->throwIfError($terminator, 'prepare');
            // 此处只校验定义列表结束包，语句尚未执行。
            ResultDecoder::parseEofStatus($terminator);
        }
    }

    /**
     * 使用成功响应更新会话元数据和事务状态。
     */
    private function applyOk(string $packet): void
    {
        [$affectedRows, $insertId, $status] = ResultDecoder::parseOk($packet);
        $this->applyResultStatus($status);
        $this->affected_rows = $affectedRows;
        $this->insert_id = $insertId;
    }

    private function applyResultStatus(int $status): void
    {
        // 先记录已确认的事务状态，再由现有协议异常路径关闭仍有未读结果的会话。
        $this->state->applyServerStatus($status);
        if (($status & self::SERVER_MORE_RESULTS_EXISTS) !== 0) {
            throw new ProtocolException('Multiple results are not supported');
        }
    }

    /**
     * 返回服务端最近确认的事务是否仍在当前连接中。
     */
    public function inTransaction(): bool
    {
        return $this->state->inTransaction() && $this->stream->isOpen();
    }

    /**
     * 判断事务是否因连接丢失而失效，显式关闭前保持失效状态。
     */
    public function isTransactionLost(): bool
    {
        $this->syncClosedTransport();
        return $this->state->isTransactionLost();
    }

    /**
     * 阻止丢失事务后自动建立新会话继续执行，需先显式关闭连接。
     */
    public function assertTransactionUsable(): void
    {
        $this->syncClosedTransport();
        $this->state->assertUsable();
    }

    /**
     * 识别服务端错误响应并抛出异常。
     */
    private function throwIfError(string $packet, string $context, ?bool &$serverError = null): void
    {
        $error = ResultDecoder::parseError($packet);
        if ($error === null) {
            return;
        }
        [$code, $message] = $error;
        $serverError = true;
        $this->errno = $code;
        $this->error = $message;
        $failure = new Exception("{$context}: {$message}", $code);
        if ($code === PacketStream::ER_CLIENT_INTERACTION_TIMEOUT) {
            $this->invalidateConnection(cause: $failure, serverMessage: $message);
        } else {
            $this->state->applyServerError($code);
        }
        throw $failure;
    }

    /**
     * 判断数据包是否为结果集结束标记。
     */
    private function isEof(string $packet): bool
    {
        return ($packet[0] ?? '') === "\xfe" && strlen($packet) < 9;
    }

    /**
     * 阻止同一个连接同时执行多个操作。
     */
    private function guard(callable $callback, bool $streaming = false): mixed
    {
        if ($this->busy) {
            throw new Exception('Concurrent operations on active MySQL connection are not allowed');
        }
        $this->busy = true;
        $writeAttempts = $this->stream->writeAttempts();
        $streamOwnsConnection = false;
        try {
            $result = $callback();
            // 结果流有待读取的行时，由其关闭回调释放连接占用。
            $streamOwnsConnection = $streaming && !$result->isClosed();
            return $result;
        } catch (\Throwable $error) {
            $this->handleOperationFailure($error, $writeAttempts);
            throw $error;
        } finally {
            if (!$streamOwnsConnection) {
                $this->busy = false;
            }
        }
    }

    /** 传输已关闭时同步会话状态；服务端 4031 已在读取 ERR 报文时登记首次原因。 */
    private function syncClosedTransport(?\Throwable $cause = null): bool
    {
        if ($this->stream->isOpen()) {
            return false;
        }
        if ($this->state->isConnected()) {
            $this->state->disconnected(cause: $cause);
        }
        return true;
    }

    private function handleOperationFailure(\Throwable $error, int $writeAttempts): void
    {
        if ($this->syncClosedTransport($error)) {
            return;
        }
        // 握手完成前的失败也要关闭传输，包括服务端拒绝认证且尚未断开时。
        // 协程取消或执行时限中断收发时，必须先使会话失效，再向外传播原异常。
        if (!$this->state->isConnected() || $error instanceof ProtocolException
            || $error instanceof CanceledException || $error instanceof CoroutineTimeoutException
            || ($error instanceof TimeoutException && $this->stream->writeAttempts() !== $writeAttempts)) {
            $this->invalidateConnection(cause: $error);
        }
    }

    /**
     * 命令只使用已显式建立的会话；事务丢失优先于普通未连接错误。
     */
    private function requireConnected(): void
    {
        $this->assertTransactionUsable();
        if (!$this->isConnected()) {
            throw new Exception('MySQL connection is not open; call connect() first');
        }
    }

    /**
     * 清空协议层错误信息及查询元数据。
     */
    private function resetMetadata(): void
    {
        $this->resetError();
        $this->insert_id = 0;
        $this->affected_rows = 0;
    }

    private function resetError(): void
    {
        $this->error = '';
        $this->errno = 0;
    }

    /**
     * 关闭底层连接、重置压缩状态，并保留事务丢失标记。
     */
    private function invalidateConnection(bool $intentional = false, ?\Throwable $cause = null, ?string $serverMessage = null): void
    {
        $this->state->endSession($intentional, $cause, $serverMessage);
        $this->stream->close();
    }
}
