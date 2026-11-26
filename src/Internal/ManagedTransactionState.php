<?php

declare(strict_types=1);

namespace TimeFrontiers\Internal;

/** @internal Shared by every scope in one native transaction. */
final class ManagedTransactionState
{
  public ?string $rollbackReason = null;
  public int|string|null $failureCode = null;
  public ?string $sqlState = null;
  public bool $connectionLost = false;
}
