<?php

declare(strict_types=1);

namespace TimeFrontiers\Tests\Support;

use TimeFrontiers\Contracts\TransactionalConnectionInterface;
use TimeFrontiers\Internal\ManagesTransactions;

final class FakeTransactionalConnection implements TransactionalConnectionInterface
{
  use ManagesTransactions;

  /** @var list<string> */
  public array $operations = [];

  /** @var array<string, int> */
  private array $failures = [];
  /** @var array<string, array{int|string, string}> */
  private array $failureIdentity = [];
  private bool $connectionAvailable = true;
  private ?bool $nativeState = false;
  private array $errors = [];
  /** @var int|string|null|false false derives @@in_transaction from the native state */
  private int|string|null|false $serverInTransaction = false;
  private int|string|null $rollbackOnTimeout = '0';
  private bool $abandonFails = false;

  public function failNext(
    string $operation,
    int $count = 1,
    int|string $driverCode = 9999,
    string $sqlState = 'HY000'
  ): void {
    $this->failures[$operation] = $count;
    $this->failureIdentity[$operation] = [$driverCode, $sqlState];
  }

  public function failStatement(
    int|string|null $driverCode = 1062,
    ?string $sqlState = '23000'
  ): void {
    $this->_setLastDriverFailure($driverCode, $sqlState);
    $this->_addError('execute', 256, 'Prepared statement execution failed.', __FILE__, __LINE__);
    $this->_markTransactionStatementFailure();
  }

  public function succeedStatement(): void
  {
    $this->_clearLastDriverFailure();
  }

  /** Model InnoDB ending the whole native transaction while reporting a statement error. */
  public function serverEndsTransaction(
    int|string|null $driverCode = 1213,
    ?string $sqlState = '40001'
  ): void {
    $this->nativeState = false;
    $this->failStatement($driverCode, $sqlState);
  }

  /** Model a statement API call: refused in a server-ended stack, otherwise sent. */
  public function statement(): bool
  {
    if ($this->_rejectServerEndedOperation('execute')) {
      return false;
    }
    $this->operations[] = 'statement';
    $this->_clearLastDriverFailure();
    return true;
  }

  /** Model the server ending the transaction out of band, with no error reported. */
  public function endServerTransactionSilently(): void
  {
    $this->nativeState = false;
  }

  /** Override the server's @@in_transaction answer; null models an unknown state. */
  public function forceServerInTransaction(int|string|null $value): void
  {
    $this->serverInTransaction = $value;
  }

  public function setRollbackOnTimeout(int|string|null $value): void
  {
    $this->rollbackOnTimeout = $value;
  }

  public function failAbandon(): void
  {
    $this->abandonFails = true;
  }

  public function connectionAvailable(): bool
  {
    return $this->connectionAvailable;
  }

  public function disconnect(): void
  {
    $this->_closeManagedTransaction();
    $this->connectionAvailable = false;
    $this->nativeState = false;
  }

  public function forceNativeState(?bool $state): void
  {
    $this->nativeState = $state;
  }

  public function getErrors(): array
  {
    return $this->errors;
  }

  protected function _transactionConnectionAvailable(): bool
  {
    return $this->connectionAvailable;
  }

  protected function _nativeBeginTransaction(): bool
  {
    if (!$this->perform('begin')) {
      return false;
    }
    $this->nativeState = true;
    return true;
  }

  protected function _nativeCommitTransaction(): bool
  {
    if (!$this->perform('commit')) {
      return false;
    }
    $this->nativeState = false;
    return true;
  }

  protected function _nativeRollbackTransaction(): bool
  {
    if (!$this->perform('rollback')) {
      return false;
    }
    $this->nativeState = false;
    return true;
  }

  protected function _nativeCreateSavepoint(string $savepoint): bool
  {
    return $this->perform("savepoint:{$savepoint}", 'savepoint');
  }

  protected function _nativeReleaseSavepoint(string $savepoint): bool
  {
    return $this->perform("release:{$savepoint}", 'release');
  }

  protected function _nativeRollbackToSavepoint(string $savepoint): bool
  {
    return $this->perform("rollback-to:{$savepoint}", 'rollback-to');
  }

  protected function _nativeTransactionState(): ?bool
  {
    return $this->connectionAvailable ? $this->nativeState : false;
  }

  protected function _mysqlTransactionScalar(string $sql): int|string|bool|null
  {
    $this->operations[] = "probe:{$sql}";
    if (!$this->connectionAvailable) {
      return null;
    }

    return match ($sql) {
      'SELECT @@in_transaction' => $this->serverInTransaction === false
        ? ($this->nativeState ? '1' : '0')
        : $this->serverInTransaction,
      'SELECT @@GLOBAL.innodb_rollback_on_timeout' => $this->rollbackOnTimeout,
      default => null,
    };
  }

  protected function _discardTransactionConnection(): void
  {
    $this->operations[] = 'discard';
    $this->connectionAvailable = false;
    $this->nativeState = false;
  }

  protected function _nativeAbandonEndedTransaction(): bool
  {
    $this->operations[] = 'abandon';
    return $this->connectionAvailable && !$this->abandonFails;
  }

  protected function _addError(
    string $context,
    int $code,
    string $message,
    string $file,
    int $line,
    int $min_rank = 0
  ): void {
    $this->errors[$context][] = [
      $min_rank,
      $code,
      $message,
      $file,
      $line,
    ];
  }

  private function perform(string $logEntry, ?string $failureKey = null): bool
  {
    $this->operations[] = $logEntry;
    $failureKey ??= $logEntry;

    if (($this->failures[$failureKey] ?? 0) < 1) {
      return true;
    }

    --$this->failures[$failureKey];
    [$driverCode, $sqlState] = $this->failureIdentity[$failureKey] ?? [9999, 'HY000'];
    $this->_setLastDriverFailure($driverCode, $sqlState);
    return false;
  }
}
