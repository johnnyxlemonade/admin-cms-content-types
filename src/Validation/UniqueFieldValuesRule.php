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

namespace Lemonade\Cms\ContentTypes\Validation;

use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Framework\Validation\Rule\ValidationRuleInterface;

/**
 * Verifies all stored values before uniqueness is enabled for a dynamic field
 */
final readonly class UniqueFieldValuesRule implements ValidationRuleInterface
{
    public const string NAME = 'content_types_unique_field_values';

    public function __construct(private RecordModel $records) {}

    /**
     * @param array<string,mixed> $data
     */
    public function validate(mixed $value, ?string $param, array $data): bool
    {
        unset($param, $data);

        return (is_string($value) || is_int($value))
            && preg_match('/^[1-9][0-9]*$/D', (string) $value) === 1
            && $this->records->fieldValuesAreUnique((int) $value);
    }
}
