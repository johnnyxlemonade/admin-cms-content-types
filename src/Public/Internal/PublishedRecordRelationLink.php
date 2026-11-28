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
 * Identifies a stored source-to-target link within one relation field
 *
 * @internal
 */
final readonly class PublishedRecordRelationLink
{
    /**
     * Creates a relation link without loading either record
     */
    public function __construct(
        private int $sourceId,
        private int $fieldId,
        private int $targetId,
    ) {}

    /**
     * Returns the source root record identifier
     */
    public function getSourceId(): int
    {
        return $this->sourceId;
    }

    /**
     * Returns the persisted relation field identifier
     */
    public function getFieldId(): int
    {
        return $this->fieldId;
    }

    /**
     * Returns the target root record identifier
     */
    public function getTargetId(): int
    {
        return $this->targetId;
    }

    /**
     * Adapts a relation row at the existing RecordModel boundary
     *
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            sourceId: (int) $row['source_record_id'],
            fieldId: (int) $row['field_id'],
            targetId: (int) $row['id'],
        );
    }
}
