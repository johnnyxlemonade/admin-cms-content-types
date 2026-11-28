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
 * Describes the metadata needed to read a scalar, media, repeater or relation field
 *
 * @internal
 */
final readonly class PublishedRecordFieldDefinition
{
    /**
     * Creates read metadata with typed options and repeater children
     *
     * @param list<PublishedRecordFieldOption> $options
     * @param list<PublishedRecordFieldDefinition> $children
     */
    public function __construct(
        private int $id,
        private string $code,
        private string $name,
        private string $kind,
        private bool $localized,
        private ?int $relationTargetTypeId,
        private ?string $archivedAt,
        private array $options,
        private array $children,
    ) {}

    /**
     * Returns the persisted field identifier
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Returns the public field code
     */
    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Returns the field label
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the registered field kind
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Reports whether values belong to a translation
     */
    public function isLocalized(): bool
    {
        return $this->localized;
    }

    /**
     * Returns the target Content Type of a relation
     */
    public function getRelationTargetTypeId(): ?int
    {
        return $this->relationTargetTypeId;
    }

    /**
     * Returns the archival timestamp when the field is no longer active
     */
    public function getArchivedAt(): ?string
    {
        return $this->archivedAt;
    }

    /**
     * Returns active and historical select options
     *
     * @return list<PublishedRecordFieldOption>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Returns repeater child definitions
     *
     * @return list<PublishedRecordFieldDefinition>
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /**
     * Reports whether the field is excluded from current public definitions
     */
    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    /**
     * Adapts definition model metadata without retaining its raw storage row
     *
     * @param array<string,mixed> $field
     */
    public static function fromDefinition(array $field): self
    {
        return new self(
            id: (int) $field['id'],
            code: (string) $field['code'],
            name: (string) $field['name'],
            kind: (string) $field['kind'],
            localized: (int) $field['localized'] === 1,
            relationTargetTypeId: isset($field['relation_target_type_id']) ? (int) $field['relation_target_type_id'] : null,
            archivedAt: $field['archived_at'] === null ? null : (string) $field['archived_at'],
            options: array_map(PublishedRecordFieldOption::fromDefinition(...), array_values($field['options'] ?? [])),
            children: array_map(self::fromDefinition(...), array_values($field['children'] ?? [])),
        );
    }

    /**
     * Adapts read metadata only at the unchanged RecordModel and FieldTypeRegistry boundary
     *
     * @return array{
     *     id: int,
     *     code: string,
     *     name: string,
     *     kind: string,
     *     localized: int,
     *     relation_target_type_id: int|null,
     *     archived_at: string|null,
     *     options: list<array{id:int,code:string,name:string,archived_at:string|null}>,
     *     children: list<array{
     *         id: int,
     *         code: string,
     *         name: string,
     *         kind: string,
     *         localized: int,
     *         relation_target_type_id: int|null,
     *         archived_at: string|null,
     *         options: list<array{id:int,code:string,name:string,archived_at:string|null}>
     *     }>
     * }
     */
    public function toModelDefinition(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'kind' => $this->kind,
            'localized' => (int) $this->localized,
            'relation_target_type_id' => $this->relationTargetTypeId,
            'archived_at' => $this->archivedAt,
            'options' => array_map(
                static fn(PublishedRecordFieldOption $option): array => $option->toModelDefinition(),
                $this->options,
            ),
            'children' => array_map(
                static fn(self $child): array => $child->toModelDefinition(),
                $this->children,
            ),
        ];
    }
}
