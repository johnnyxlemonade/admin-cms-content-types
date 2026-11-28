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

namespace Lemonade\Cms\ContentTypes\Public\Internal;

/**
 * Identifies source records and relation fields requested for one Content Type
 *
 * @internal
 */
final readonly class PublishedRecordRelationRequest
{
    /**
     * Selects source records and relation fields of one type
     *
     * @param list<int> $recordIds
     * @param list<string> $fieldCodes
     */
    public function __construct(
        private string $typeCode,
        private array $recordIds,
        private array $fieldCodes,
    ) {}

    /**
     * Returns the source Content Type code
     */
    public function getTypeCode(): string
    {
        return $this->typeCode;
    }

    /**
     * Returns the requested source identifiers
     *
     * @return list<int>
     */
    public function getRecordIds(): array
    {
        return $this->recordIds;
    }

    /**
     * Returns the requested relation field codes
     *
     * @return list<string>
     */
    public function getFieldCodes(): array
    {
        return $this->fieldCodes;
    }
}
