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

use Lemonade\Cms\ContentTypes\Record\RecordFieldValue;

/**
 * Localized record identity with only the requested fields
 */
final readonly class PublishedRecordSummary
{
    /**
     * @param array<string,RecordFieldValue> $fields
     * @param array<string,list<RepeatedFieldItem>> $repeaters
     */
    public function __construct(
        private int $id,
        private string $title,
        private ?string $publicUrl,
        private array $fields,
        private array $repeaters,
    ) {}

    public function getId(): int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getPublicUrl(): ?string
    {
        return $this->publicUrl;
    }

    /**
     * @return array<string,RecordFieldValue>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @return list<RepeatedFieldItem>
     */
    public function getRepeatedField(string $code): array
    {
        return $this->repeaters[$code] ?? throw new \InvalidArgumentException('Unknown repeatable field: ' . $code);
    }
}
