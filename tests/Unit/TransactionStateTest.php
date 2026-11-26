<?php

declare(strict_types=1);

namespace TimeFrontiers\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use TimeFrontiers\Exceptions\TransactionBeginException;
use TimeFrontiers\Exceptions\TransactionCommitException;
use TimeFrontiers\Exceptions\TransactionException;
use TimeFrontiers\Exceptions\TransactionRollbackException;
use TimeFrontiers\Tests\Support\FakeTransactionalConnection;

final class TransactionStateTest extends TestCase
{
  public function testManualTransactionBoundaries(): void
  {
    $database = new FakeTransactionalConnection();

    self::assertFalse($database->inTransaction());
    self::assertSame(0, $database->transactionDepth());
    self::assertTrue($database->beginTransaction());
    self::assertTrue($database->inTransaction());
    self::assertSame(1, $database->transactionDepth());
    self::assertTrue($database->commit());
    self::assertFalse($database->inTransaction());
    self::assertSame(['begin', 'commit'], $database->operations);

    self::assertFalse($database->commit());
    self::assertFalse($database->rollBack());
  }

  #[DataProvider('callbackValues')]
  public function testCallbackReturnsOriginalValue(mixed $value): void
  {
    $database = new FakeTransactionalConnection();

    self::assertSame($value, $database->transaction(fn (): mixed => $value));
    self::assertSame(['begin', 'commit'], $database->operations);
  }

  public static function callbackValues(): array
  {
    return [
      'false' => [false],
      'zero' => [0],
      'null' => [null],
      'empty array' => [[]],
      'string' => ['committed'],
    ];
  }

  public function testCallbackExceptionIsRethrownUnchangedAfterRollback(): void
  {
    $database = new FakeTransactionalConnection();
    $expected = new \RuntimeException('application failure');

    try {
      $database->transaction(static fn () => throw $expected);
      self::fail('The callback exception was not thrown.');
    } catch (\RuntimeException $actual) {
      self::assertSame($expected, $actual);
    }

    self::assertSame(['begin', 'rollback'], $database->operations);
    self::assertSame(0, $database->transactionDepth());
  }

  public function testInfrastructureFailuresUseSpecificExceptions(): void
  {
    $begin = new FakeTransactionalConnection();
    $begin->failNext('begin');

    try {
      $begin->transaction(static fn () => self::fail('Callback must not run.'));
      self::fail('Begin failure was not thrown.');
    } catch (TransactionBeginException $exception) {
      self::assertSame(9999, $exception->driverCode());
      self::assertSame('HY000', $exception->sqlState());
    }

    $commit = new FakeTransactionalConnection();
    $commit->failNext('commit');
    try {
      $commit->transaction(static fn (): string => 'done');
      self::fail('Commit failure was not thrown.');
    } catch (TransactionCommitException $exception) {
      self::assertSame(9999, $exception->driverCode());
      self::assertSame(1, $commit->transactionDepth());
    }
    self::assertTrue($commit->rollBack());

    $rollback = new FakeTransactionalConnection();
    $rollback->failNext('rollback');
    $applicationException = new \LogicException('callback');
    try {
      $rollback->transaction(static fn () => throw $applicationException);
      self::fail('Rollback failure was not thrown.');
    } catch (TransactionRollbackException $exception) {
      self::assertSame($applicationException, $exception->getPrevious());
      self::assertSame(1, $rollback->transactionDepth());
    }
    self::assertTrue($rollback->rollBack());
  }

  public function testUnavailableConnectionCannotBeginOrRunCallback(): void
  {
    $database = new FakeTransactionalConnection();
    $database->disconnect();

    self::assertFalse($database->beginTransaction());

    $callbackRan = false;
    try {
      $database->transaction(function () use (&$callbackRan): void {
        $callbackRan = true;
      });
      self::fail('An unavailable connection must not run the callback.');
    } catch (TransactionBeginException) {
      self::assertFalse($callbackRan);
    }
  }

  #[Group('nested')]
  public function testNestedScopesUseUniqueSavepoints(): void
  {
    $database = new FakeTransactionalConnection();

    self::assertTrue($database->beginTransaction());
    self::assertTrue($database->beginTransaction());
    self::assertTrue($database->beginTransaction());
    self::assertSame(3, $database->transactionDepth());
    self::assertTrue($database->commit());
    self::assertTrue($database->rollBack());
    self::assertTrue($database->commit());

    self::assertSame([
      'begin',
      'savepoint:tf_tx_sp_2',
      'savepoint:tf_tx_sp_3',
      'release:tf_tx_sp_3',
      'rollback-to:tf_tx_sp_2',
      'release:tf_tx_sp_2',
      'commit',
    ], $database->operations);
  }

  #[Group('nested')]
  public function testCaughtInnerExceptionAllowsOuterContinuation(): void
  {
    $database = new FakeTransactionalConnection();

    $result = $database->transaction(function (FakeTransactionalConnection $database): string {
      try {
        $database->transaction(static fn () => throw new \RuntimeException('inner'));
      } catch (\RuntimeException) {
        $database->succeedStatement();
      }
      return 'outer';
    });

    self::assertSame('outer', $result);
    self::assertSame(0, $database->transactionDepth());
  }

  #[Group('nested')]
  public function testUncaughtInnerExceptionRollsBackOuterScope(): void
  {
    $database = new FakeTransactionalConnection();

    try {
      $database->transaction(function (FakeTransactionalConnection $database): void {
        $database->transaction(static fn () => throw new \RuntimeException('inner'));
      });
      self::fail('The inner exception was not propagated.');
    } catch (\RuntimeException $exception) {
      self::assertSame('inner', $exception->getMessage());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertSame([
      'begin',
      'savepoint:tf_tx_sp_2',
      'rollback-to:tf_tx_sp_2',
      'release:tf_tx_sp_2',
      'rollback',
    ], $database->operations);
  }

  #[Group('nested')]
  public function testScopeReplacementAtSameDepthIsDetected(): void
  {
    $database = new FakeTransactionalConnection();

    $this->expectException(TransactionException::class);
    try {
      $database->transaction(function (FakeTransactionalConnection $database): void {
        self::assertTrue($database->rollBack());
        self::assertTrue($database->beginTransaction());
      });
    } finally {
      if ($database->inTransaction()) {
        $database->rollBack();
      }
    }
  }

  #[Group('rollback-only')]
  public function testIgnoredStatementFailureRejectsCommitAndRollsBack(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->failStatement();

    self::assertFalse($database->commit());
    self::assertSame(0, $database->transactionDepth());
    self::assertSame(1062, $database->lastErrorCode());
    self::assertSame(['begin', 'rollback'], $database->operations);
  }

  #[Group('rollback-only')]
  public function testCallbackThrowsWhenIgnoredStatementFailureMakesScopeRollbackOnly(): void
  {
    $database = new FakeTransactionalConnection();

    try {
      $database->transaction(function (FakeTransactionalConnection $database): string {
        $database->failStatement(1062, '23000');
        return 'ignored';
      });
      self::fail('Rollback-only callback completion must throw.');
    } catch (TransactionException $exception) {
      self::assertNotInstanceOf(TransactionCommitException::class, $exception);
      self::assertSame(1062, $exception->driverCode());
      self::assertSame('23000', $exception->sqlState());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertSame(['begin', 'rollback'], $database->operations);
  }

  #[Group('rollback-only')]
  public function testNestedRollbackOnlyScopeDoesNotPoisonCleanParent(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->beginTransaction();
    $database->failStatement();

    self::assertFalse($database->commit());
    self::assertSame(1, $database->transactionDepth());
    self::assertTrue($database->commit());
    self::assertSame(0, $database->transactionDepth());
  }

  #[Group('rollback-only')]
  public function testParentFailureSurvivesSuccessfulChildScope(): void
  {
    // v1.1.2: modelled with 1062, which leaves the server transaction open. v1.1.1 used 1213,
    // which InnoDB never reports with the transaction still open.
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->failStatement(1062, '23000');
    $database->beginTransaction();
    $database->succeedStatement();

    self::assertTrue($database->commit());
    self::assertFalse($database->commit());
    self::assertSame(1062, $database->lastErrorCode());
    self::assertSame(0, $database->transactionDepth());
  }

  #[Group('server-ended')]
  public function testServerEndedStackRefusesStatementsAndScopesUntilUnwound(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->serverEndsTransaction(1213, '40001');

    self::assertFalse($database->inTransaction());
    self::assertFalse($database->beginTransaction());
    self::assertFalse($database->statement());
    self::assertSame(1213, $database->lastErrorCode());
    self::assertSame(1, $database->transactionDepth());

    self::assertFalse($database->commit());
    self::assertSame(0, $database->transactionDepth());
    self::assertSame(1213, $database->lastErrorCode());
    self::assertSame('40001', $database->lastSqlState());
    self::assertSame(['begin', 'abandon'], $database->operations);

    self::assertTrue($database->beginTransaction());
    self::assertTrue($database->statement());
    self::assertTrue($database->commit());
    self::assertSame(['begin', 'abandon', 'begin', 'statement', 'commit'], $database->operations);
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testNestedDeadlockUnwindsWithoutSavepointSqlAndThrowsRollback(): void
  {
    $database = new FakeTransactionalConnection();
    $applicationException = new \RuntimeException('deadlock');

    try {
      $database->transaction(function (FakeTransactionalConnection $database) use ($applicationException): void {
        self::assertTrue($database->statement());
        $database->transaction(function (FakeTransactionalConnection $database) use ($applicationException): never {
          $database->serverEndsTransaction(1213, '40001');
          throw $applicationException;
        });
      });
      self::fail('The server-ended rollback was not thrown.');
    } catch (TransactionRollbackException $exception) {
      self::assertSame(1213, $exception->driverCode());
      self::assertSame('40001', $exception->sqlState());
      self::assertSame($applicationException, $exception->getPrevious());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertSame(1213, $database->lastErrorCode());
    self::assertSame(['begin', 'statement', 'savepoint:tf_tx_sp_2', 'abandon'], $database->operations);

    self::assertSame('next', $database->transaction(static fn (): string => 'next'));
    self::assertSame(['begin', 'commit'], \array_slice($database->operations, -2));
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testSwallowedNestedDeadlockCannotContinueOrCommitTheParent(): void
  {
    $database = new FakeTransactionalConnection();

    try {
      $database->transaction(function (FakeTransactionalConnection $database): string {
        try {
          $database->transaction(static function (FakeTransactionalConnection $database): string {
            $database->serverEndsTransaction(1213, '40001');
            return 'inner ignored the failure';
          });
          self::fail('The nested scope must report the server rollback.');
        } catch (TransactionRollbackException $exception) {
          self::assertSame(1213, $exception->driverCode());
        }

        self::assertSame(1, $database->transactionDepth());
        self::assertFalse($database->statement());
        return 'outer ignored the failure';
      });
      self::fail('The parent must not commit after the server ended its transaction.');
    } catch (TransactionException $exception) {
      self::assertNotInstanceOf(TransactionCommitException::class, $exception);
      self::assertSame(1213, $exception->driverCode());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertNotContains('statement', $database->operations);
    self::assertNotContains('commit', $database->operations);
  }

  #[Group('server-ended')]
  public function testTopLevelDeadlockKeepsTheV111Contract(): void
  {
    $thrown = new FakeTransactionalConnection();
    $expected = new \RuntimeException('deadlock');
    try {
      $thrown->transaction(function (FakeTransactionalConnection $database) use ($expected): never {
        $database->serverEndsTransaction(1213, '40001');
        throw $expected;
      });
      self::fail('The callback exception was not rethrown.');
    } catch (\RuntimeException $actual) {
      self::assertSame($expected, $actual);
    }
    self::assertSame(0, $thrown->transactionDepth());
    self::assertSame(1213, $thrown->lastErrorCode());

    $returned = new FakeTransactionalConnection();
    try {
      $returned->transaction(static function (FakeTransactionalConnection $database): string {
        $database->serverEndsTransaction(1213, '40001');
        return 'ignored';
      });
      self::fail('Rollback-only completion must throw.');
    } catch (TransactionException $exception) {
      self::assertNotInstanceOf(TransactionCommitException::class, $exception);
      self::assertNotInstanceOf(TransactionRollbackException::class, $exception);
      self::assertSame(1213, $exception->driverCode());
      self::assertSame('40001', $exception->sqlState());
    }
    self::assertSame(0, $returned->transactionDepth());
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testMissingSavepointWithServerOutsideTransactionUnwinds(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->beginTransaction();
    $database->endServerTransactionSilently();
    $database->failNext('rollback-to', 1, 1305, '42000');

    self::assertFalse($database->rollBack());
    self::assertSame(1, $database->transactionDepth());
    self::assertSame(1305, $database->lastErrorCode());
    self::assertFalse($database->statement());
    self::assertTrue($database->rollBack());
    self::assertSame(0, $database->transactionDepth());
    self::assertTrue($database->connectionAvailable());
    self::assertSame([
      'begin',
      'savepoint:tf_tx_sp_2',
      'rollback-to:tf_tx_sp_2',
      'probe:SELECT @@in_transaction',
      'abandon',
    ], $database->operations);
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testMissingSavepointInsideOpenTransactionRollsBackEverything(): void
  {
    $database = new FakeTransactionalConnection();
    $applicationException = new \RuntimeException('child failed');

    try {
      $database->transaction(function (FakeTransactionalConnection $database) use ($applicationException): void {
        $database->transaction(function (FakeTransactionalConnection $database) use ($applicationException): never {
          $database->failNext('rollback-to', 1, 1305, '42000');
          throw $applicationException;
        });
      });
      self::fail('The missing savepoint was not reported.');
    } catch (TransactionRollbackException $exception) {
      self::assertSame(1305, $exception->driverCode());
      self::assertSame($applicationException, $exception->getPrevious());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertSame([
      'begin',
      'savepoint:tf_tx_sp_2',
      'rollback-to:tf_tx_sp_2',
      'probe:SELECT @@in_transaction',
      'rollback',
      'abandon',
    ], $database->operations);
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testUnknownServerStateClosesConnectionAndFailsExplicitly(): void
  {
    $database = new FakeTransactionalConnection();
    $database->forceServerInTransaction(null);

    try {
      $database->transaction(function (FakeTransactionalConnection $database): void {
        $database->transaction(static function (FakeTransactionalConnection $database): never {
          $database->failNext('rollback-to', 1, 1305, '42000');
          throw new \RuntimeException('child failed');
        });
      });
      self::fail('An unverified server state must fail explicitly.');
    } catch (TransactionRollbackException $exception) {
      self::assertSame(1305, $exception->driverCode());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertFalse($database->connectionAvailable());
    self::assertContains('discard', $database->operations);
    self::assertNotContains('abandon', $database->operations);
    self::assertFalse($database->beginTransaction());
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testConnectionLossInsideNestedScopeDiscardsTheHandle(): void
  {
    $database = new FakeTransactionalConnection();

    try {
      $database->transaction(function (FakeTransactionalConnection $database): void {
        $database->transaction(static function (FakeTransactionalConnection $database): never {
          $database->serverEndsTransaction(2006, 'HY000');
          throw new \RuntimeException('connection lost');
        });
      });
      self::fail('Connection loss was not reported.');
    } catch (TransactionRollbackException $exception) {
      self::assertSame(2006, $exception->driverCode());
    }

    self::assertSame(0, $database->transactionDepth());
    self::assertFalse($database->connectionAvailable());
    self::assertSame(['begin', 'savepoint:tf_tx_sp_2', 'discard'], $database->operations);

    $topLevel = new FakeTransactionalConnection();
    $this->expectException(TransactionRollbackException::class);
    $topLevel->transaction(static function (FakeTransactionalConnection $database): never {
      $database->serverEndsTransaction(2013, 'HY000');
      throw new \RuntimeException('connection lost');
    });
  }

  #[Group('server-ended')]
  #[Group('nested')]
  public function testLockWaitTimeoutFollowsInnodbRollbackOnTimeout(): void
  {
    $off = new FakeTransactionalConnection();
    $off->setRollbackOnTimeout('0');
    $off->beginTransaction();
    $off->beginTransaction();
    $off->failStatement(1205, 'HY000');
    self::assertTrue($off->statement());
    self::assertFalse($off->commit());
    self::assertSame(1, $off->transactionDepth());
    self::assertTrue($off->commit());
    self::assertContains('rollback-to:tf_tx_sp_2', $off->operations);

    $on = new FakeTransactionalConnection();
    $on->setRollbackOnTimeout('1');
    $on->beginTransaction();
    $on->beginTransaction();
    $on->serverEndsTransaction(1205, 'HY000');
    self::assertFalse($on->statement());
    self::assertFalse($on->commit());
    self::assertFalse($on->commit());
    self::assertSame(0, $on->transactionDepth());
    self::assertSame(1205, $on->lastErrorCode());
    self::assertNotContains('rollback-to:tf_tx_sp_2', $on->operations);
    self::assertNotContains('release:tf_tx_sp_2', $on->operations);
  }

  #[Group('server-ended')]
  public function testUnconfirmedHandleAfterServerRollbackIsDiscarded(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->serverEndsTransaction(1213, '40001');
    $database->failAbandon();

    self::assertFalse($database->commit());
    self::assertSame(0, $database->transactionDepth());
    self::assertSame(['begin', 'abandon', 'discard'], $database->operations);
    self::assertFalse($database->connectionAvailable());
  }

  #[Group('server-ended')]
  public function testClosingAServerEndedStackSendsNoRollback(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->beginTransaction();
    $database->serverEndsTransaction(1213, '40001');
    $database->disconnect();

    self::assertSame(0, $database->transactionDepth());
    self::assertSame(['begin', 'savepoint:tf_tx_sp_2'], $database->operations);
  }

  #[Group('rollback-only')]
  public function testSuccessfulZeroOrEmptyResultDoesNotMarkRollbackOnly(): void
  {
    $database = new FakeTransactionalConnection();
    $database->beginTransaction();
    $database->succeedStatement();

    self::assertTrue($database->commit());
  }

  #[Group('nested')]
  public function testSavepointFailuresDoNotCorruptDepth(): void
  {
    $create = new FakeTransactionalConnection();
    $create->beginTransaction();
    $create->failNext('savepoint');
    self::assertFalse($create->beginTransaction());
    self::assertSame(1, $create->transactionDepth());
    self::assertFalse($create->commit());
    self::assertSame(0, $create->transactionDepth());

    $release = new FakeTransactionalConnection();
    $release->beginTransaction();
    $release->beginTransaction();
    $release->failNext('release');
    self::assertFalse($release->commit());
    self::assertSame(2, $release->transactionDepth());
    self::assertTrue($release->rollBack());
    self::assertFalse($release->commit());
    self::assertSame(0, $release->transactionDepth());

    $rollback = new FakeTransactionalConnection();
    $rollback->beginTransaction();
    $rollback->beginTransaction();
    $rollback->failNext('rollback-to');
    self::assertFalse($rollback->rollBack());
    self::assertSame(2, $rollback->transactionDepth());
    self::assertTrue($rollback->rollBack());
    self::assertFalse($rollback->commit());
  }

  public function testConnectionLifecycleAndNativeStateMismatchResetManagedState(): void
  {
    $closed = new FakeTransactionalConnection();
    $closed->beginTransaction();
    $closed->disconnect();
    self::assertFalse($closed->inTransaction());
    self::assertSame(0, $closed->transactionDepth());

    $mismatch = new FakeTransactionalConnection();
    $mismatch->beginTransaction();
    $mismatch->forceNativeState(false);
    self::assertFalse($mismatch->inTransaction());
    self::assertSame(0, $mismatch->transactionDepth());
  }

  public function testSuccessfulOperationClearsLatestDriverIdentityButKeepsErrors(): void
  {
    $database = new FakeTransactionalConnection();
    $database->failNext('begin');
    self::assertFalse($database->beginTransaction());
    self::assertSame(9999, $database->lastErrorCode());
    self::assertTrue($database->beginTransaction());
    self::assertNull($database->lastErrorCode());

    foreach ($database->getErrors() as $entries) {
      foreach ($entries as $entry) {
        self::assertCount(5, $entry);
      }
    }
  }
}
