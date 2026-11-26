# Changelog

All notable changes to this project are documented in this file.

## [1.1.2] - 2026-11-26

A behaviour fix for MySQL and MariaDB transactions that the server ends on its
own. No public API, method signature, exception class, or
`TransactionalConnectionInterface` change.

### Fixed

- **Nested scopes after a server-side rollback.** InnoDB rolls back the whole
  transaction, including every savepoint, when it picks a deadlock victim
  (1213). In `1.1.1` only the innermost scope was marked rollback-only. The
  nested `transaction()` then failed on `ROLLBACK TO SAVEPOINT` (1305), the
  outer `transaction()` raised "callback changed the scope" without unwinding,
  and the connection kept a managed depth above 0 while the server was in
  autocommit. Later "transactional" statements committed one by one, and a
  later `commit()` failed after the writes had already persisted.

  The managed stack is now marked **server-ended** when a statement fails with
  a code that ends the server transaction:
  - 1213 (deadlock);
  - 1205 (lock wait timeout) when `@@GLOBAL.innodb_rollback_on_timeout` is ON;
  - connection loss: 2006, 2013, 2055, SQLSTATE class `08`, and the server
    codes 1053 (shutdown), 1927 (MariaDB connection killed), and 4031 (MySQL
    idle disconnect).

  The first failure's driver code and SQLSTATE are kept on the stack.
- **No statement runs inside a server-ended stack.** Until the stack unwinds,
  `execute()`, `query()`, `fetchAll()`, `fetchOne()`, `prepare()`,
  `multiQuery()`, `confirmQuery()`, `changeDB()`, `openConnection()`,
  `beginTransaction()`, and the MySQLi `useResult()`/`nextResult()` helpers
  return `false` without sending SQL. `lastErrorCode()` and `lastSqlState()`
  report the original failure.
- **Unwinding sends no savepoint SQL.** `commit()` and `rollBack()` on a
  server-ended scope pop it without `ROLLBACK TO SAVEPOINT` or
  `RELEASE SAVEPOINT`. `commit()` fails as rollback-only. When the last scope
  goes, the driver sends one plain `ROLLBACK`, which cannot change data
  outside a transaction. PDO needs it because pdo_mysql keeps reporting
  `inTransaction()` after the error packet that ended the transaction, so
  `PDO::beginTransaction()` would refuse the next transaction. If that
  `ROLLBACK` fails, the handle is discarded.
- **`transaction()` unwinds instead of raising "changed the scope".** A nested
  `transaction()` whose transaction the server ended unwinds its scope and
  throws `TransactionRollbackException` with the original driver code (for
  example 1213 or 1305), wrapping the callback's exception. Each enclosing
  `transaction()` unwinds its own scope and rethrows it, so the stack reaches
  depth 0 and the connection is reusable.
- **Unclassified savepoint failures check the server.** When
  `ROLLBACK TO SAVEPOINT`, `RELEASE SAVEPOINT`, or `SAVEPOINT` fails for a
  reason that was not classified, the driver asks the server whether the
  session is still in a transaction: `@@in_transaction` on MariaDB, or an
  `information_schema.INNODB_TRX` row for `CONNECTION_ID()` on MySQL.
  - Outside a transaction: the stack is server-ended and unwinds as above.
  - Inside a transaction, with the savepoint missing (1305): the whole native
    transaction is rolled back, because nothing else can undo the child's
    writes, and the stack is server-ended.
  - Unknown: the connection is closed, managed state is reset, and the
    failure is raised explicitly. The library does not guess.
- **Lost connections are not reused.** After connection loss inside a scope,
  the stack unwinds to depth 0, `checkConnection()` returns `false`, and the
  handle is discarded. Call `openConnection()` to continue.
- Closing a connection whose transaction the server already ended no longer
  sends a `ROLLBACK` or records a close error.

### Unchanged

- A clean top-level scope keeps the `1.1.1` contract. When the server ended the
  transaction, `transaction()` rethrows the callback's own exception, or throws
  a rollback-only `TransactionException` with the driver code if the callback
  returned. Top-level connection loss raises `TransactionRollbackException`, as
  the failed rollback did in `1.1.1`.
- Lock wait timeouts with `innodb_rollback_on_timeout` OFF, duplicate keys
  (1062), and other statement errors still mark only the current scope
  rollback-only while the server transaction continues.
- An ambiguous commit still raises `TransactionCommitException`, distinct from
  a definite rollback.
- PostgreSQL, SQLite, and other non-MySQL PDO drivers behave as in `1.1.1`.

### Tests

- Rewritten: `TransactionStateTest::testParentFailureSurvivesSuccessfulChildScope`
  modelled 1213 as a statement error that leaves the server transaction open,
  which InnoDB never does. It now uses 1062 for the same rollback-only rule.
  The server-ended 1213 behaviour has its own tests.
- New unit tests (`server-ended` group) cover each row of the behaviour table.
- New integration tests for every driver and facade combination run a real
  InnoDB deadlock with the victim at top level and inside a nested savepoint.
  They also cover a savepoint released out of band, a transaction ended out of
  band, `KILL CONNECTION` inside a nested scope, a nested 1205 under either
  `innodb_rollback_on_timeout` setting, and a nested 1062. Run them with
  `composer test-server-ended`.

## [1.1.1] - 2026-08-12

Documentation corrections and one additive contract change, following a review
of the `1.1.0` transaction release. No behavioural change to the drivers.

### Platform requirement

- The minimum supported PHP version is now **8.5**, raised from the `>=8.4`
  declared by `1.1.0`, completing the move to the first-party 8.5 platform
  baseline. This is a requirement change rather than an API change: Composer
  evaluates it during resolution, so a project on an older runtime is not
  broken — it is simply not offered `1.1.1` and stays on the version it can
  satisfy. Upgrade the runtime first, then resolve `^1.1`.

### Added

- `lastErrorCode()` and `lastSqlState()` are now declared on
  `TransactionalConnectionInterface`, so consumers that type-hint the contract
  rather than a concrete driver can classify duplicate keys, deadlocks, and
  lock timeouts without widening to the concrete union.

  Every implementation shipped in this package already provided both methods, so
  no first-party code changes. Any **external** implementation of the interface
  must add them.

### Documentation

- `UPGRADING.md` and `README.md` previously stated that failed statements mark
  only their current scope rollback-only, without noting that transaction
  *infrastructure* failures mark every open scope. Both now document the
  distinction, including that a failed nested `SAVEPOINT` rolls back an
  otherwise clean parent.
- Both documents now describe the state left behind when `transaction()` raises
  `TransactionException` for scope-ownership loss: a leaked scope leaves the
  connection inside a transaction with nothing closed, while a callback that
  already committed the wrapper's scope leaves that work durable — the exception
  does not mean the operation had no effect.
- `CHANGELOG.md` and `UPGRADING.md` described this work as a `2.0.0` release.
  It ships within the coordinated `1.1.x` generation; `2.0` remains reserved for
  a later deliberate platform shift.

## [1.1.0] - 2026-08-06

The hardened transaction contract for the coordinated `1.1.x` project
generation.

The change set is additive: every public method, constructor, return
convention, and error-array shape from `1.0.x` is preserved.

### Platform requirement

- The minimum supported PHP version is `>=8.4`, raised from `>=8.1`.
  Superseded by `1.1.1`, which requires 8.5.

### Added

- Common `TransactionalConnectionInterface` implemented by both concrete
  drivers.
- Explicit manual and callback transaction APIs on both drivers and the facade.
- Savepoint-backed nested transaction scopes with ownership validation.
- Rollback-only protection after failed package-managed statements. A failed
  statement marks its own scope; a failure of the transaction machinery itself
  marks every open scope.
- Begin-, commit-, and rollback-specific transaction exceptions carrying safe
  driver code and SQLSTATE context.
- `lastErrorCode()` and `lastSqlState()` driver diagnostics on both concrete
  drivers and the facade. (Added to `TransactionalConnectionInterface` in
  `1.1.1`.)
- `SQLDatabase::pdo()` and `SQLDatabase::fromConnection()` factories.
- Unit, MySQLi, PDO-MySQL, facade, rollback-only, nesting, lifecycle, and
  concurrency test suites.

### Changed

- PDO now retains prepared DML `rowCount()` for `affectedRows()`.
- MySQLi now captures statement affected rows before closing the statement.
- MySQLi statements are closed through `finally` on all execution paths.
- Closing or reopening a connection resets managed transaction state.
- `changeDB()` now fails during an active managed transaction.
- Prepared-statement failure messages no longer include native messages that
  may reveal bound values.
- The README now uses a PDO construction path that includes the database name.

### Compatibility

- Existing constructors, query methods, facade magic forwarding,
  `getInstance()` return type, and `getErrors()` entry shape are preserved.
- No automatic transaction or deadlock retry has been added.
