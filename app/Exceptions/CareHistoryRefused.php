<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Exceptions;

/** A care-history session cannot be opened or used; the reason is a stable code. */
final class CareHistoryRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Care history access refused: {$reason}.");
    }
}
