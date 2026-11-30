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

namespace Lemonade\Cms\ContentTypes\Public;

/**
 * Selects scalar fields and an optional visible thumbnail for a listing
 */
final readonly class PublishedRecordProjection
{
    /**
     * @param list<string> $fields
     */
    public function __construct(private array $fields, private bool $thumbnail = false) {}

    /**
     * @return list<string>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function includesThumbnail(): bool
    {
        return $this->thumbnail;
    }
}
