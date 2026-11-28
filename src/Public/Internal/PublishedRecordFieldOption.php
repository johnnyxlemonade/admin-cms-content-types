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
 * Describes a stored field option including historical values
 *
 * @internal
 */
final readonly class PublishedRecordFieldOption
{
    /**
     * Creates an option usable for current and historical values
     */
    public function __construct(
        private int $id,
        private string $code,
        private string $name,
        private ?string $archivedAt,
    ) {}

    /**
     * Returns the persisted option identifier
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Returns the public option value
     */
    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Returns the option label
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the archival timestamp when the option is no longer selectable
     */
    public function getArchivedAt(): ?string
    {
        return $this->archivedAt;
    }

    /**
     * Adapts the definition model result to a typed option
     *
     * @param array<string,mixed> $option
     */
    public static function fromDefinition(array $option): self
    {
        return new self(
            id: (int) $option['id'],
            code: (string) $option['code'],
            name: (string) $option['name'],
            archivedAt: $option['archived_at'] === null ? null : (string) $option['archived_at'],
        );
    }

    /**
     * Adapts the option to the existing RecordModel storage contract
     *
     * @return array{id:int,code:string,name:string,archived_at:string|null}
     */
    public function toModelDefinition(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'archived_at' => $this->archivedAt,
        ];
    }
}
