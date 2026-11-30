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

use InvalidArgumentException;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\ModuleManifest;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\Routing\Module\PublicModuleStateResolverInterface;

/**
 * Resolves Content Types and active field definitions within one reader scope
 *
 * @internal
 */
final class PublishedRecordCatalog
{
    /**
     * @var array<string,RecordModule>|null
     */
    private ?array $types = null;

    /**
     * @var array<int,list<PublishedRecordFieldDefinition>>
     */
    private array $fields = [];

    /**
     * Shares the existing definition models without loading their catalogs
     */
    public function __construct(
        private readonly RecordModel $records,
        private readonly DefinitionModel $definitions,
        private readonly PublicModuleStateResolverInterface $modules,
    ) {}

    /**
     * Reports module availability before any public metadata or record query
     */
    public function isAvailable(): bool
    {
        return $this->modules->isDiscoveredInstalledAndEnabled(ModuleManifest::CODE);
    }

    /**
     * Returns a configured type or rejects an unknown code
     */
    public function getType(string $code): RecordModule
    {
        return $this->getTypes()[$code] ?? throw new InvalidArgumentException('Unknown Content Type: ' . $code);
    }

    /**
     * Returns an active type by its internal identifier
     */
    public function findEnabledType(int $id): ?RecordModule
    {
        foreach ($this->getTypes() as $type) {
            if ($type->id() === $id && $type->enabled()) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Returns the configured Content Types for this reader scope
     *
     * @return array<string,RecordModule>
     */
    public function getTypes(): array
    {
        if ($this->types === null) {
            $this->types = [];
            foreach ($this->records->modules() as $type) {
                $this->types[$type->typeCode()] = $type;
            }
        }

        return $this->types;
    }

    /**
     * Returns active definitions of one Content Type
     *
     * @return list<PublishedRecordFieldDefinition>
     */
    public function getFields(RecordModule $type): array
    {
        $id = $type->id();

        return $this->fields[$id] ?? $this->getFieldsForTypes([$id])[$id];
    }

    /**
     * Converts active definitions only for requested types, retaining batch reads on a miss
     *
     * @param list<int> $typeIds
     * @return array<int,list<PublishedRecordFieldDefinition>>
     */
    public function getFieldsForTypes(array $typeIds): array
    {
        $missing = array_values(array_diff($typeIds, array_keys($this->fields)));
        foreach ($this->definitions->fieldsForTypes($missing) as $id => $definitions) {
            $fields = [];
            foreach ($definitions as $definition) {
                if ($definition['archived_at'] === null) {
                    $fields[] = PublishedRecordFieldDefinition::fromDefinition($definition);
                }
            }
            $this->fields[$id] = $fields;
        }

        return array_intersect_key($this->fields, array_flip($typeIds));
    }

    /**
     * Indexes active field definitions by their public codes
     *
     * @return array<string,PublishedRecordFieldDefinition>
     */
    public function getFieldsByCode(RecordModule $type): array
    {
        $fields = [];
        foreach ($this->getFields($type) as $field) {
            $fields[$field->getCode()] = $field;
        }

        return $fields;
    }

    /**
     * Returns one active relation field or rejects an unknown code
     */
    public function getRelationDefinition(RecordModule $type, string $code): PublishedRecordRelationDefinition
    {
        foreach ($this->getFields($type) as $field) {
            if ($field->getCode() === $code && $field->getKind() === 'relation') {
                return new PublishedRecordRelationDefinition(
                    $type->typeCode(),
                    $field->getId(),
                    $field->getCode(),
                    (int) $field->getRelationTargetTypeId(),
                );
            }
        }

        throw new InvalidArgumentException('Unknown relation field: ' . $code);
    }
}
