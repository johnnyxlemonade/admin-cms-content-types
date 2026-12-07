<?php

declare(strict_types=1);

/*
 * This file is part of the Lemonade Framework.
 *
 * (c) Jan Mudrak <honzamudrak@gmail.com>
 *
 * This source file is licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lemonade\Cms\ContentTypes\Exception;

use Lemonade\Framework\Database\Exception\DatabaseException;
use RuntimeException;

/**
 * Identifies the dynamic field whose final database uniqueness guard rejected a value
 */
final class UniqueValueConflictException extends RuntimeException
{
    public function __construct(private readonly int $fieldId, DatabaseException $previous)
    {
        parent::__construct('A unique dynamic field value is already in use.', previous: $previous);
    }

    public function getFieldId(): int
    {
        return $this->fieldId;
    }
}
