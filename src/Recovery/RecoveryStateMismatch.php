<?php

declare(strict_types=1);

namespace CCS\Recovery;

/** Safe diagnostic category for a signed restore that fails independent reconciliation. */
final class RecoveryStateMismatch extends \RuntimeException
{
}
