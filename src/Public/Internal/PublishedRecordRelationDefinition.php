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
 * Identifies a relation from one Content Type to its target type
 *
 * @internal
 */
final readonly class PublishedRecordRelationDefinition
{
    /**
     * Connects a source field to its target Content Type
     */
    public function __construct(
        private string $sourceTypeCode,
        private int $fieldId,
        private string $fieldCode,
        private int $targetTypeId,
    ) {}

    /**
     * Returns the source Content Type code
     */
    public function getSourceTypeCode(): string
    {
        return $this->sourceTypeCode;
    }

    /**
     * Returns the persisted relation field identifier
     */
    public function getFieldId(): int
    {
        return $this->fieldId;
    }

    /**
     * Returns the public relation field code
     */
    public function getFieldCode(): string
    {
        return $this->fieldCode;
    }

    /**
     * Returns the target Content Type identifier
     */
    public function getTargetTypeId(): int
    {
        return $this->targetTypeId;
    }
}
