<?php

declare(strict_types=1);

namespace TimeFrontiers\Internal;

use TimeFrontiers\Exceptions\TransactionBeginException;
use TimeFrontiers\Exceptions\TransactionCommitException;
use TimeFrontiers\Exceptions\TransactionException;
use TimeFrontiers\Exceptions\TransactionRollbackException;

/**
 * Shared transaction state machine for the concrete database drivers.
 *
 * Native operations are supplied by each driver. Savepoint identifiers are
 * generated internally and never contain caller-controlled data.
 *
 * @internal
 */
trait ManagesTransactions
{
  /**
   * @var list<array{
   *   id: int,
   *   savepoint: string|null,
   *   rollbackOnly: bool,
   *   failureCode: int|string|null,
   *   sqlState: string|null,
   *   state: ManagedTransactionState
   * }>
   */
  private array $_transaction_scopes = [];
  private int $_transaction_scope_sequence = 0;
  private int|string|null $_last_error_code = null;
  private ?string $_last_sql_state = null;
  private ?string $_last_transaction_failure = null;

  abstract protected function _transactionConnectionAvailable(): bool;

  abstract protected function _nativeBeginTransaction(): bool;

  abstract protected function _nativeCommitTransaction(): bool;

  abstract protected function _nativeRollbackTransaction(): bool;

  abstract protected function _nativeCreateSavepoint(string $savepoint): bool;

  abstract protected function _nativeReleaseSavepoint(string $savepoint): bool;

  abstract protected function _nativeRollbackToSavepoint(string $savepoint): bool;

  /** Returns null when the native driver cannot verify transaction state. */
  abstract protected function _nativeTransactionState(): ?bool;

  /** Read fixed SQL without changing the public statement diagnostics. */
  abstract protected function _mysqlTransactionScalar(string $sql): int|string|bool|null;

  /** Dispose the native handle without clearing managed state or sending SQL. */
  abstract protected function _discardTransactionConnection(): void;

  /**
   * Clear the driver's own transaction flag after the server ended the transaction.
   *
   * Sends at most a plain ROLLBACK, which cannot change data outside a transaction.
   * Returns false when the handle cannot confirm it is usable.
   */
  abstract protected function _nativeAbandonEndedTransaction(): bool;

  abstract protected function _addError(
    string $context,
    int $code,
    string $message,
    string $file,
    int $line,
    int $min_rank = 0
  ): void;

  public function beginTransaction(): bool
  {
    $this->_last_transaction_failure = null;
    if ($this->_rejectServerEndedOperation('beginTransaction')) {
      $this->_last_transaction_failure = 'begin';
      return false;
    }
    $this->_clearLastDriverFailure();

    if (!$this->_transactionConnectionAvailable()) {
      $this->_last_transaction_failure = 'begin';
      $this->_addTransactionError('beginTransaction', 'Cannot begin a transaction without an active connection.');
      return false;
    }

    $scopeId = ++$this->_transaction_scope_sequence;
    $savepoint = null;
    $state = $this->_transaction_scopes[0]['state'] ?? new ManagedTransactionState();

    if ($this->_transaction_scopes === []) {
      $success = $this->_nativeBeginTransaction();
    } else {
      $savepoint = "tf_tx_sp_{$scopeId}";
      $success = $this->_nativeCreateSavepoint($savepoint);
    }

    if (!$success) {
      if ($savepoint !== null) {
        $this->_markAllTransactionScopesRollbackOnly();
        $this->_reconcileFailedTransactionOperation($savepoint);
      }
      $this->_last_transaction_failure = 'begin';
      $this->_addTransactionError('beginTransaction', 'Failed to create a transaction scope.');
      return false;
    }

    $this->_transaction_scopes[] = [
      'id' => $scopeId,
      'savepoint' => $savepoint,
      'rollbackOnly' => false,
      'failureCode' => null,
      'sqlState' => null,
      'state' => $state,
    ];

    return true;
  }

  public function commit(): bool
  {
    $this->_last_transaction_failure = null;

    if ($this->_transaction_scopes === []) {
      $this->_clearLastDriverFailure();
      $this->_last_transaction_failure = 'commit';
      $this->_addTransactionError('commit', 'Cannot commit without an active transaction.');
      return false;
    }

    $scope = $this->_currentTransactionScope();
    $state = $scope['state'];
    if ($state->rollbackReason !== null) {
      $this->_unwindEndedScope($scope);
      $this->_last_transaction_failure = 'rollback_only';
      $this->_addTransactionError('commit', $state->rollbackReason);
      return false;
    }

    if ($scope['rollbackOnly']) {
      if (!$this->_rollbackCurrentTransactionScope(false)) {
        $this->_last_transaction_failure = 'rollback';
        return false;
      }

      $this->_setLastDriverFailure($scope['failureCode'], $scope['sqlState']);
      $this->_last_transaction_failure = 'rollback_only';
      $this->_addTransactionError(
        'commit',
        'Commit was rejected because the transaction scope is rollback-only.'
      );
      return false;
    }

    $this->_clearLastDriverFailure();
    $success = $scope['savepoint'] === null
      ? $this->_nativeCommitTransaction()
      : $this->_nativeReleaseSavepoint($scope['savepoint']);

    if (!$success) {
      $this->_markAllTransactionScopesRollbackOnly();
      $this->_addTransactionError('commit', 'Failed to commit the transaction scope.');
      $this->_reconcileFailedTransactionOperation($scope['savepoint']);
      if ($state->rollbackReason !== null) {
        $this->_unwindEndedScope($scope);
      }
      $this->_last_transaction_failure = $state->rollbackReason === null ? 'commit' : 'rollback_only';
      return false;
    }

    \array_pop($this->_transaction_scopes);
    return true;
  }

  public function rollBack(): bool
  {
    $this->_last_transaction_failure = null;

    if ($this->_transaction_scopes === []) {
      $this->_clearLastDriverFailure();
      $this->_last_transaction_failure = 'rollback';
      $this->_addTransactionError('rollBack', 'Cannot roll back without an active transaction.');
      return false;
    }

    return $this->_rollbackCurrentTransactionScope(true);
  }

  public function inTransaction(): bool
  {
    if ($this->_transaction_scopes === [] || $this->_transaction_scopes[0]['state']->rollbackReason !== null) {
      return false;
    }

    $nativeState = $this->_nativeTransactionState();
    if ($nativeState === false) {
      $this->_addTransactionError(
        'inTransaction',
        'Managed transaction state no longer matches the native connection.'
      );
      $this->_resetTransactionState();
      return false;
    }

    return true;
  }

  public function transactionDepth(): int
  {
    if ($this->_transaction_scopes !== []) {
      $this->inTransaction();
    }

    return \count($this->_transaction_scopes);
  }

  public function transaction(callable $callback): mixed
  {
    $startingDepth = $this->transactionDepth();

    if (!$this->beginTransaction()) {
      throw new TransactionBeginException(
        'Failed to begin the managed transaction scope.',
        $this->lastErrorCode(),
        $this->lastSqlState()
      );
    }

    $ownedScope = $this->_currentTransactionScope();

    try {
      $result = $callback($this);
    } catch (\Throwable $applicationException) {
      $this->_finishServerEndedScope($ownedScope, $applicationException);
      if (!$this->_ownsTransactionScope($ownedScope, $startingDepth + 1)) {
        throw new TransactionException(
          'The transaction callback changed the scope it was expected to own.',
          $this->lastErrorCode(),
          $this->lastSqlState(),
          $applicationException
        );
      }

      if (!$this->rollBack()) {
        $this->_finishServerEndedScope($ownedScope, $applicationException);
        throw new TransactionRollbackException(
          'The transaction callback failed and its scope could not be rolled back.',
          $this->lastErrorCode(),
          $this->lastSqlState(),
          $applicationException
        );
      }

      throw $applicationException;
    }

    $this->_finishServerEndedScope($ownedScope);
    if (!$this->_ownsTransactionScope($ownedScope, $startingDepth + 1)) {
      throw new TransactionException(
        'The transaction callback changed the scope it was expected to own.',
        $this->lastErrorCode(),
        $this->lastSqlState()
      );
    }

    if ($this->commit()) {
      return $result;
    }

    $this->_finishServerEndedScope($ownedScope);
    if ($this->_last_transaction_failure === 'rollback') {
      throw new TransactionRollbackException(
        'The rollback-only transaction scope could not be rolled back.',
        $this->lastErrorCode(),
        $this->lastSqlState()
      );
    }

    if ($this->_last_transaction_failure === 'rollback_only') {
      throw new TransactionException(
        'The transaction scope was rolled back because a statement failed.',
        $this->lastErrorCode(),
        $this->lastSqlState()
      );
    }

    throw new TransactionCommitException(
      'The transaction scope could not be committed; its database outcome may be uncertain.',
      $this->lastErrorCode(),
      $this->lastSqlState()
    );
  }

  public function lastErrorCode(): int|string|null
  {
    return $this->_last_error_code;
  }

  public function lastSqlState(): ?string
  {
    return $this->_last_sql_state;
  }

  protected function _setLastDriverFailure(
    int|string|null $driverCode,
    ?string $sqlState
  ): void {
    $this->_last_error_code = $driverCode;
    $this->_last_sql_state = $sqlState;
  }

  protected function _clearLastDriverFailure(): void
  {
    $this->_last_error_code = null;
    $this->_last_sql_state = null;
  }

  protected function _usesMysqlTransactions(): bool
  {
    return true;
  }

  protected function _managedConnectionWasLost(): bool
  {
    return $this->_transaction_scopes[0]['state']->connectionLost ?? false;
  }

  protected function _rejectServerEndedOperation(string $context): bool
  {
    $state = $this->_transaction_scopes[0]['state'] ?? null;
    if ($state?->rollbackReason === null) {
      return false;
    }

    $this->_setLastDriverFailure($state->failureCode, $state->sqlState);
    $this->_addTransactionError($context, $state->rollbackReason);
    return true;
  }

  protected function _markTransactionStatementFailure(): void
  {
    if ($this->_transaction_scopes === []) {
      return;
    }

    $index = \array_key_last($this->_transaction_scopes);
    $state = $this->_transaction_scopes[$index]['state'];
    if ($state->rollbackReason !== null) {
      $this->_setLastDriverFailure($state->failureCode, $state->sqlState);
      return;
    }

    $this->_transaction_scopes[$index]['rollbackOnly'] = true;
    if ($this->_transaction_scopes[$index]['failureCode'] === null) {
      $this->_transaction_scopes[$index]['failureCode'] = $this->_last_error_code;
      $this->_transaction_scopes[$index]['sqlState'] = $this->_last_sql_state;
    }

    if (!$this->_usesMysqlTransactions()) {
      return;
    }

    if ($this->_isMysqlConnectionLoss()) {
      $this->_endManagedTransaction('The connection was lost before the transaction could complete.', true);
    } elseif ((string)$this->_last_error_code === '1213') {
      $this->_endManagedTransaction('The server rolled back the transaction after a deadlock.');
    } elseif ((string)$this->_last_error_code === '1205') {
      $rollbackOnTimeout = $this->_mysqlTransactionScalar('SELECT @@GLOBAL.innodb_rollback_on_timeout');
      if ((string)$rollbackOnTimeout === '1') {
        $this->_endManagedTransaction('The server rolled back the transaction after a lock wait timed out.');
      } elseif ($rollbackOnTimeout === null) {
        $this->_reconcileFailedSavepoint();
      }
    }
  }

  /**
   * Rolls back an active native transaction before a connection is discarded.
   *
   * A transaction the server already ended needs no rollback, and a lost handle cannot take one.
   */
  protected function _closeManagedTransaction(): void
  {
    $serverEnded = ($this->_transaction_scopes[0]['state'] ?? null)?->rollbackReason !== null;
    if ($this->_transaction_scopes !== [] && !$serverEnded
        && $this->_transactionConnectionAvailable() && !$this->_nativeRollbackTransaction()) {
      $this->_addTransactionError(
        'closeConnection',
        'The active transaction could not be explicitly rolled back before closing.'
      );
    }

    $this->_resetTransactionState();
  }

  protected function _resetTransactionState(): void
  {
    $this->_transaction_scopes = [];
    $this->_transaction_scope_sequence = 0;
    $this->_last_transaction_failure = null;
  }

  private function _rollbackCurrentTransactionScope(bool $clearDriverFailure): bool
  {
    $scope = $this->_currentTransactionScope();
    $state = $scope['state'];
    if ($state->rollbackReason !== null) {
      $this->_unwindEndedScope($scope);
      return true;
    }

    if ($clearDriverFailure) {
      $this->_clearLastDriverFailure();
    }

    if ($scope['savepoint'] === null) {
      $success = $this->_nativeRollbackTransaction();
    } else {
      $success = $this->_nativeRollbackToSavepoint($scope['savepoint']);
      if ($success) {
        $success = $this->_nativeReleaseSavepoint($scope['savepoint']);
      }
    }

    if (!$success) {
      $this->_markAllTransactionScopesRollbackOnly();
      $this->_addTransactionError('rollBack', 'Failed to roll back the transaction scope.');
      $this->_reconcileFailedTransactionOperation($scope['savepoint']);
      if ($state->rollbackReason !== null) {
        $this->_unwindEndedScope($scope);
      }
      $this->_last_transaction_failure = 'rollback';
      return false;
    }

    \array_pop($this->_transaction_scopes);
    return true;
  }

  private function _currentTransactionScope(): array
  {
    return $this->_transaction_scopes[\array_key_last($this->_transaction_scopes)];
  }

  private function _ownsTransactionScope(array $scope, int $expectedDepth): bool
  {
    if (\count($this->_transaction_scopes) !== $expectedDepth) {
      return false;
    }

    $current = $this->_currentTransactionScope();
    return $current['state'] === $scope['state'] && $current['id'] === $scope['id'];
  }

  private function _markAllTransactionScopesRollbackOnly(): void
  {
    foreach ($this->_transaction_scopes as $index => $scope) {
      $this->_transaction_scopes[$index]['rollbackOnly'] = true;

      if ($scope['failureCode'] === null) {
        $this->_transaction_scopes[$index]['failureCode'] = $this->_last_error_code;
        $this->_transaction_scopes[$index]['sqlState'] = $this->_last_sql_state;
      }
    }
  }

  /**
   * Client codes 2006, 2013 and 2055 report a lost connection. Server codes 1053 (shutdown),
   * 1927 (MariaDB connection killed) and 4031 (MySQL idle disconnect) precede one.
   */
  private function _isMysqlConnectionLoss(): bool
  {
    return \in_array((string)$this->_last_error_code, ['2006', '2013', '2055', '1053', '1927', '4031'], true)
      || \str_starts_with($this->_last_sql_state ?? '', '08');
  }

  /**
   * Ask the server whether this session is inside a transaction.
   *
   * MariaDB exposes @@in_transaction. MySQL does not, so an INNODB_TRX row for this
   * connection is used as positive evidence; its absence proves nothing, because a
   * transaction that has not touched InnoDB yet has no row. Null means unknown.
   */
  private function _mysqlServerTransactionState(): ?bool
  {
    $status = $this->_mysqlTransactionScalar('SELECT @@in_transaction');
    if ($status !== null) {
      return match ((string)$status) {
        '0' => false,
        '1' => true,
        default => null,
      };
    }

    $rows = $this->_mysqlTransactionScalar(
      'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = CONNECTION_ID()'
    );
    return (string)$rows === '1' ? true : null;
  }

  private function _reconcileFailedTransactionOperation(?string $savepoint): void
  {
    if ($savepoint !== null) {
      if ($this->_usesMysqlTransactions()) {
        $this->_reconcileFailedSavepoint();
      }
      return;
    }

    // A failed top-level COMMIT can be ambiguous, even if the handle is gone.
    if ($this->_usesMysqlTransactions() && $this->_isMysqlConnectionLoss()) {
      $this->_discardTransactionConnection();
      $this->_resetTransactionState();
    } elseif ($this->_nativeTransactionState() === false) {
      $this->_resetTransactionState();
    }
  }

  private function _reconcileFailedSavepoint(): void
  {
    if ($this->_isMysqlConnectionLoss()) {
      $this->_endManagedTransaction('The connection was lost while completing a transaction scope.', true);
      return;
    }

    $inTransaction = $this->_mysqlServerTransactionState();
    if ($inTransaction === false) {
      $this->_endManagedTransaction('The server ended the transaction and its savepoints.');
    } elseif ($inTransaction === null) {
      $this->_discardUnverifiedTransaction();
    } elseif ((string)$this->_last_error_code === '1305') {
      // Without the savepoint, only a full rollback can undo the child writes safely.
      $code = $this->_last_error_code;
      $sqlState = $this->_last_sql_state;
      $rolledBack = $this->_nativeRollbackTransaction();
      $this->_setLastDriverFailure($code, $sqlState);
      if ($rolledBack) {
        $this->_endManagedTransaction('The transaction was rolled back because a managed savepoint was missing.');
      } else {
        $this->_discardUnverifiedTransaction();
      }
    }
  }

  private function _discardUnverifiedTransaction(): void
  {
    $this->_endManagedTransaction('The server transaction state could not be verified. The connection was discarded.', true);
    $this->_addTransactionError('transaction', $this->_transaction_scopes[0]['state']->rollbackReason);
    $this->_discardTransactionConnection();
    $this->_resetTransactionState();
  }

  /**
   * Record that the server ended the native transaction. The first cause is kept.
   */
  private function _endManagedTransaction(string $reason, bool $connectionLost = false): void
  {
    $state = $this->_transaction_scopes[0]['state'];
    $state->connectionLost = $state->connectionLost || $connectionLost;
    if ($state->rollbackReason !== null) {
      return;
    }

    $state->rollbackReason = $reason;
    $state->failureCode = $this->_last_error_code;
    $state->sqlState = $this->_last_sql_state;
  }

  /**
   * Pop one scope of a server-ended stack without savepoint SQL.
   *
   * When the last scope goes, a live handle gets its driver flag cleared and a lost or
   * unconfirmed handle is discarded, so it cannot be reused.
   */
  private function _unwindEndedScope(array $scope): void
  {
    $state = $scope['state'];
    if ($this->_transaction_scopes !== []) {
      $current = $this->_currentTransactionScope();
      if ($current['state'] === $state && $current['id'] === $scope['id']) {
        \array_pop($this->_transaction_scopes);
        if ($this->_transaction_scopes === []) {
          if (!$state->connectionLost && !$this->_nativeAbandonEndedTransaction()) {
            $state->connectionLost = true;
            $this->_addTransactionError(
              'transaction',
              'The connection could not confirm the ended transaction. The connection was discarded.'
            );
          }
          if ($state->connectionLost) {
            $this->_discardTransactionConnection();
          }
        }
      }
    }
    $this->_setLastDriverFailure($state->failureCode, $state->sqlState);
  }

  /**
   * Unwind a scope owned by transaction() whose native transaction the server ended, then throw.
   *
   * A clean top-level scope keeps the v1.1.1 contract: the callback's exception is rethrown,
   * or a rollback-only TransactionException is raised when the callback returned. A nested
   * scope, a lost connection, or an unconfirmed handle raises TransactionRollbackException
   * carrying the original driver code. Returns only when the server has not ended the scope.
   */
  private function _finishServerEndedScope(array $scope, ?\Throwable $previous = null): void
  {
    $state = $scope['state'];
    if ($state->rollbackReason === null) {
      return;
    }

    while ($this->_transaction_scopes !== []) {
      $current = $this->_currentTransactionScope();
      if ($current['state'] !== $state || $current['id'] < $scope['id']) {
        break;
      }
      $this->_unwindEndedScope($current);
    }
    $this->_setLastDriverFailure($state->failureCode, $state->sqlState);
    $this->_last_transaction_failure = 'rollback_only';

    if ($previous instanceof TransactionRollbackException
        && $previous->driverCode() === $state->failureCode && $previous->sqlState() === $state->sqlState) {
      throw $previous;
    }

    if ($scope['savepoint'] === null && !$state->connectionLost) {
      if ($previous !== null) {
        throw $previous;
      }
      throw new TransactionException(
        'The transaction scope was rolled back because a statement failed.',
        $state->failureCode,
        $state->sqlState
      );
    }

    throw new TransactionRollbackException($state->rollbackReason, $state->failureCode, $state->sqlState, $previous);
  }

  private function _addTransactionError(string $context, string $message): void
  {
    $this->_addError($context, 256, $message, __FILE__, __LINE__);
  }
}
