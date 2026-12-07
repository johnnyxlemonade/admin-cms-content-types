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

namespace Lemonade\Cms\ContentTypes\Models;

use Lemonade\Cms\ContentTypes\Record\ContentTypeBootstrapSnapshot;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Framework\Database\Database;

/**
 * Reads and persists Content Type and field definitions
 */
final class DefinitionModel
{
    /**
     * @var list<RecordModule>|null
     */
    private ?array $moduleCatalog;

    /**
     * @var array<int,list<array<string,mixed>>>
     */
    private array $fieldCatalog = [];

    /**
     * @param array<int,list<array<string,mixed>>> $fieldCatalog
     * @param list<RecordModule>|null $moduleCatalog
     */
    public function __construct(
        private readonly Database $database,
        array $fieldCatalog = [],
        ?array $moduleCatalog = null,
        private ?ContentTypeBootstrapSnapshot $snapshot = null,
    ) {
        $this->fieldCatalog = $fieldCatalog;
        $this->moduleCatalog = $moduleCatalog;
    }

    /**
     * Returns enabled and disabled types so existing content stays manageable
     *
     * @return list<RecordModule>
     */
    public function modules(): array
    {
        if ($this->moduleCatalog !== null) {
            return $this->moduleCatalog;
        }
        if ($this->snapshot !== null) {
            return $this->moduleCatalog = $this->snapshot->modules();
        }

        $routePrefixes = [];
        foreach ($this->database->table('cms_content_type_route_prefix')->getArray() as $row) {
            $routePrefixes[(int) $row['type_id']][(string) $row['locale']] = (string) $row['path_prefix'];
        }

        $types = $this->database->table('cms_content_type')->orderBy('id', 'ASC')->getArray();
        usort($types, static fn(array $left, array $right): int => [
            (int) ($left['sort_order'] ?? 0),
            (int) $left['id'],
        ] <=> [
            (int) ($right['sort_order'] ?? 0),
            (int) $right['id'],
        ]);

        return $this->moduleCatalog = array_map(static fn(array $row, int $position): RecordModule => new RecordModule(
            id: (int) $row['id'],
            name: (string) $row['name'],
            typeCode: (string) $row['code'],
            enabled: (int) $row['enabled'] === 1 && $row['deleted_at'] === null,
            description: $row['description'] === null ? null : (string) $row['description'],
            galleryEnabled: (int) ($row['gallery_enabled'] ?? 0) === 1,
            attachmentsEnabled: (int) ($row['attachments_enabled'] ?? 0) === 1,
            thumbnailEnabled: (int) ($row['thumbnail_enabled'] ?? 0) === 1,
            tagsEnabled: (int) ($row['tags_enabled'] ?? 0) === 1,
            routePrefixes: $routePrefixes[(int) $row['id']] ?? [],
            navigationOrder: 60 + $position,
            canonicalUrlEnabled: (int) ($row['canonical_url_enabled'] ?? 1) === 1,
            seoEnabled: (int) ($row['seo_enabled'] ?? 1) === 1,
            displaySettingsEnabled: (int) ($row['display_settings_enabled'] ?? 1) === 1,
            routeBaseRelationFieldId: isset($row['route_base_relation_field_id'])
                ? (int) $row['route_base_relation_field_id']
                : null,
        ), $types, array_keys($types));
    }

    /**
     * Returns target type labels for relation field configuration
     *
     * @return array<int,string>
     */
    public function relationTargetOptions(): array
    {
        $query = $this->database->table('cms_content_type')->select(['id', 'name', 'deleted_at'])->orderBy('name');
        $options = [];
        foreach ($query->getArray() as $type) {
            $name = (string) $type['name'];
            $options[(int) $type['id']] = $type['deleted_at'] === null ? $name : $name . ' (deleted)';
        }
        return $options;
    }

    /**
     * Returns active single relation fields that can provide a canonical route base
     *
     * @return array<int,string>
     */
    public function routeBaseRelationOptions(int $typeId): array
    {
        $options = [];
        foreach ($this->fields($typeId) as $field) {
            if ($field['kind'] === 'relation'
                && $field['archived_at'] === null
                && (int) $field['relation_multiple'] === 0
            ) {
                $options[(int) $field['id']] = (string) $field['name'];
            }
        }

        return $options;
    }

    /**
     * Returns stored relation route-base configurations after the caller has locked the graph
     *
     * @return array<int,array<string,mixed>>
     */
    public function routeBaseRelationConfigurations(): array
    {
        $configurations = [];
        foreach ($this->database->select(
            'SELECT content_type.id AS source_type_id, content_type.route_base_relation_field_id, field.type_id AS field_type_id, field.kind, field.archived_at, field.relation_multiple, field.relation_target_type_id FROM cms_content_type content_type LEFT JOIN cms_content_field field ON field.id = content_type.route_base_relation_field_id WHERE content_type.route_base_relation_field_id IS NOT NULL ORDER BY content_type.id',
        ) as $row) {
            $configurations[(int) $row['source_type_id']] = $row;
        }

        return $configurations;
    }

    /**
     * Locks type rows by ID so concurrent graph writers cannot validate stale edges
     */
    public function lockRouteBaseGraph(): void
    {
        $this->database->table('cms_content_type')
            ->select(['id'])
            ->orderBy('id', 'ASC')
            ->lockForUpdate()
            ->getArray();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function type(int $id, bool $lock = false, bool $includeDeleted = false): ?array
    {
        $query = $this->database->table('cms_content_type')->where('id', $id);
        if (!$includeDeleted) {
            $query = $query->where('deleted_at', null);
        }

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function codeExists(string $code): bool
    {
        return $this->database->table('cms_content_type')->where('code', $code)->exists();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function fields(int $id, bool $lock = false, bool $includeLayout = true): array
    {
        if (!$lock && $this->snapshot !== null && !isset($this->fieldCatalog[$id])) {
            $this->fieldCatalog += $this->snapshot->fields([$id]);
        }
        if (!$lock && array_key_exists($id, $this->fieldCatalog)) {
            return $this->fieldCatalog[$id];
        }
        $query = $this->database->table('cms_content_field')
            ->where('type_id', $id)
            ->orderBy('sort_order', 'ASC')
            ->orderBy('id', 'ASC');

        $fields = $this->withFieldDetails(
            ($lock ? $query->lockForUpdate() : $query)->getArray(),
            $lock,
            $includeLayout,
        );
        if (!$lock && $includeLayout) {
            $this->fieldCatalog[$id] = $fields;
        }

        return $fields;
    }

    /**
     * Returns field definitions grouped by Content Type
     *
     * @param list<int> $typeIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function fieldsForTypes(array $typeIds, bool $lock = false): array
    {
        $typeIds = array_values(array_unique($typeIds));
        $result = array_fill_keys($typeIds, []);
        if ($typeIds === []) {
            return $result;
        }
        if (!$lock && $this->snapshot !== null) {
            $this->fieldCatalog += $this->snapshot->fields($typeIds);
        }
        $missingTypeIds = $lock ? $typeIds : array_values(array_filter(
            $typeIds,
            fn(int $typeId): bool => !array_key_exists($typeId, $this->fieldCatalog),
        ));
        if ($missingTypeIds === []) {
            return array_intersect_key($this->fieldCatalog, $result);
        }

        $query = $this->database->table('cms_content_field')
            ->whereIn('type_id', $missingTypeIds)
            ->orderBy('type_id', 'ASC')
            ->orderBy('sort_order', 'ASC')
            ->orderBy('id', 'ASC');
        $fields = $this->withFieldDetails(
            ($lock ? $query->lockForUpdate() : $query)->getArray(),
            $lock,
        );
        foreach ($fields as $field) {
            $result[(int) $field['type_id']][] = $field;
        }
        if (!$lock) {
            foreach ($missingTypeIds as $typeId) {
                $this->fieldCatalog[$typeId] = $result[$typeId];
            }
            foreach ($typeIds as $typeId) {
                $result[$typeId] = $this->fieldCatalog[$typeId];
            }
        }

        return $result;
    }

    /**
     * Adds options and repeater children to loaded field definitions
     *
     * @param list<array<string,mixed>> $fields
     * @return list<array<string,mixed>>
     */
    private function withFieldDetails(array $fields, bool $lock, bool $includeLayout = true): array
    {
        $options = [];
        $children = [];
        $layoutRows = [];
        $layoutTabs = [];
        if ($fields !== []) {
            $selectFieldIds = array_values(array_map(
                static fn(array $field): int => (int) $field['id'],
                array_filter($fields, static fn(array $field): bool => $field['kind'] === 'select'),
            ));
            if ($selectFieldIds !== []) {
                $optionQuery = $this->database->table('cms_content_field_option')
                    ->whereIn('field_id', $selectFieldIds)
                    ->orderBy('sort_order', 'ASC')->orderBy('id', 'ASC');
                foreach (($lock ? $optionQuery->lockForUpdate() : $optionQuery)->getArray() as $option) {
                    $options[(int) $option['field_id']][] = $option;
                }
            }
            $repeaterFieldIds = array_values(array_map(
                static fn(array $field): int => (int) $field['id'],
                array_filter($fields, static fn(array $field): bool => $field['kind'] === 'repeater'),
            ));
            if ($repeaterFieldIds !== []) {
                $childQuery = $this->database->table('cms_content_repeater_field')
                    ->whereIn('field_id', $repeaterFieldIds)
                    ->orderBy('sort_order', 'ASC')->orderBy('id', 'ASC');
                foreach (($lock ? $childQuery->lockForUpdate() : $childQuery)->getArray() as $child) {
                    $children[(int) $child['field_id']][] = $child;
                }
            }
            $rowIds = $includeLayout ? array_values(array_unique(array_map(
                static fn(array $field): int => (int) $field['row_id'],
                array_filter($fields, static fn(array $field): bool => $field['row_id'] !== null),
            ))) : [];
            if ($rowIds !== []) {
                $rowQuery = $this->database->table('cms_content_layout_row')->whereIn('id', $rowIds);
                foreach (($lock ? $rowQuery->lockForUpdate() : $rowQuery)->getArray() as $row) {
                    $layoutRows[(int) $row['id']] = $row;
                }
                $tabIds = array_values(array_unique(array_map(
                    static fn(array $row): int => (int) $row['tab_id'],
                    array_filter($layoutRows, static fn(array $row): bool => $row['tab_id'] !== null),
                )));
                if ($tabIds !== []) {
                    $tabQuery = $this->database->table('cms_content_layout_tab')->whereIn('id', $tabIds);
                    foreach (($lock ? $tabQuery->lockForUpdate() : $tabQuery)->getArray() as $tab) {
                        $layoutTabs[(int) $tab['id']] = $tab;
                    }
                }
            }
        }
        foreach ($fields as &$field) {
            $field['options'] = $options[(int) $field['id']] ?? [];
            $field['children'] = $children[(int) $field['id']] ?? [];
            $row = $field['row_id'] === null ? null : ($layoutRows[(int) $field['row_id']] ?? null);
            $tab = $row === null || $row['tab_id'] === null ? null : ($layoutTabs[(int) $row['tab_id']] ?? null);
            $field['layout_tab_id'] = $tab === null ? null : (int) $tab['id'];
            $field['layout_tab_name'] = $tab === null ? null : (string) $tab['name'];
            $field['layout_tab_sort_order'] = $tab === null ? null : (int) $tab['sort_order'];
        }
        unset($field);

        return $fields;
    }

    /**
     * Finds an active relation field by its internal identifier
     *
     * @return array<string,mixed>|null
     */
    public function relationField(int $fieldId): ?array
    {
        return $this->database->table('cms_content_field')->where('id', $fieldId)->where('kind', 'relation')->where('archived_at', null)->first();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function options(int $fieldId, bool $lock = false): array
    {
        $query = $this->database->table('cms_content_field_option')->where('field_id', $fieldId)->orderBy('sort_order', 'ASC');
        return ($lock ? $query->lockForUpdate() : $query)->getArray();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function rows(int $typeId, bool $lock = false): array
    {
        $query = $this->database->table('cms_content_layout_row')
            ->where('type_id', $typeId)
            ->orderBy('sort_order', 'ASC');

        return ($lock ? $query->lockForUpdate() : $query)->getArray();
    }

    /**
     * Returns organizational layout tabs in display order
     *
     * @return list<array<string,mixed>>
     */
    public function tabs(int $typeId, bool $lock = false): array
    {
        $query = $this->database->table('cms_content_layout_tab')
            ->where('type_id', $typeId)
            ->orderBy('sort_order', 'ASC')
            ->orderBy('id', 'ASC');

        return ($lock ? $query->lockForUpdate() : $query)->getArray();
    }

    /**
     * Returns localized canonical path prefixes for one content type
     *
     * @return array<string,string>
     */
    public function routePrefixes(int $typeId): array
    {
        $prefixes = [];
        foreach ($this->database->table('cms_content_type_route_prefix')->where('type_id', $typeId)->getArray() as $row) {
            $prefixes[(string) $row['locale']] = (string) $row['path_prefix'];
        }

        return $prefixes;
    }

    /**
     * @param array<string,int|string|null> $values
     */
    public function createType(array $values): int
    {
        if (!array_key_exists('sort_order', $values)) {
            $values['sort_order'] = $this->nextSortOrder();
        }
        $this->database->table('cms_content_type')->insert($values + ['created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        return (int) $this->database->lastInsertId();
    }

    /**
     * Returns the next position after all current Content Types
     */
    public function nextSortOrder(): int
    {
        $row = $this->database->table('cms_content_type')
            ->selectRaw('MAX(sort_order) AS max_sort_order')
            ->first();

        return (int) ($row['max_sort_order'] ?? -1) + 1;
    }

    /**
     * @param array<string,int|string|null> $values
     */
    public function updateType(int $id, array $values, int $revision): void
    {
        $this->database->table('cms_content_type')->where('id', $id)->set($values + ['revision' => $revision + 1, 'updated_at' => date('Y-m-d H:i:s')])->update();
    }

    /**
     * Synchronizes only locale prefixes submitted by the definition editor
     *
     * @param array<string,string> $prefixes
     */
    public function saveRoutePrefixes(int $typeId, array $prefixes): void
    {
        foreach ($prefixes as $locale => $pathPrefix) {
            $query = $this->database->table('cms_content_type_route_prefix')
                ->where('type_id', $typeId)
                ->where('locale', $locale);
            if ($pathPrefix === '') {
                $query->delete();

                continue;
            }
            if ($query->exists()) {
                $query->set(['path_prefix' => $pathPrefix])->update();

                continue;
            }
            $this->database->table('cms_content_type_route_prefix')->insert([
                'type_id' => $typeId,
                'locale' => $locale,
                'path_prefix' => $pathPrefix,
            ]);
        }
    }

    public function saveTab(int $typeId, ?int $id, string $name, int $position): int
    {
        $values = ['name' => $name, 'sort_order' => $position];
        if ($id !== null) {
            $this->database->table('cms_content_layout_tab')
                ->where('id', $id)
                ->where('type_id', $typeId)
                ->set($values)
                ->update();
            $this->clearFieldCatalog();

            return $id;
        }
        $this->database->table('cms_content_layout_tab')->insert($values + ['type_id' => $typeId]);
        $this->clearFieldCatalog();

        return (int) $this->database->lastInsertId();
    }

    public function saveRow(int $typeId, ?int $id, int $position, ?int $tabId = null): int
    {
        $values = ['sort_order' => $position, 'tab_id' => $tabId];
        if ($id !== null) {
            $this->database->table('cms_content_layout_row')
                ->where('id', $id)
                ->where('type_id', $typeId)
                ->set($values)
                ->update();
            $this->clearFieldCatalog();

            return $id;
        }
        $this->database->table('cms_content_layout_row')->insert($values + ['type_id' => $typeId]);
        $this->clearFieldCatalog();

        return (int) $this->database->lastInsertId();
    }

    /**
     * Removes layout rows omitted from the complete submitted definition
     *
     * @param list<int> $rowIds
     */
    public function deleteRowsExcept(int $typeId, array $rowIds): void
    {
        $this->database->table('cms_content_layout_row')
            ->where('type_id', $typeId)
            ->whereNotIn('id', $rowIds)
            ->delete();
        $this->clearFieldCatalog();
    }

    /**
     * Removes layout tabs omitted from the complete submitted definition
     *
     * @param list<int> $tabIds
     */
    public function deleteTabsExcept(int $typeId, array $tabIds): void
    {
        $this->database->table('cms_content_layout_tab')
            ->where('type_id', $typeId)
            ->whereNotIn('id', $tabIds)
            ->delete();
        $this->clearFieldCatalog();
    }

    /**
     * @param array<string,int|string|null> $values
     */
    public function saveField(int $typeId, ?int $id, array $values): int
    {
        $values['updated_at'] = date('Y-m-d H:i:s');
        if ($id !== null) {
            $this->database->table('cms_content_field')->where('id', $id)->where('type_id', $typeId)->set($values)->update();
            $this->clearFieldCatalog();

            return $id;
        }
        $this->database->table('cms_content_field')->insert($values + ['type_id' => $typeId, 'created_at' => $values['updated_at']]);
        $this->clearFieldCatalog();

        return (int) $this->database->lastInsertId();
    }

    /**
     * Missing options are archived to preserve existing value references.
     *
     * @param list<array{code:string,name:string}> $options
     * @param list<array<string,mixed>>|null $existingOptions
     */
    public function saveOptions(int $fieldId, array $options, ?array $existingOptions = null): void
    {
        $existing = array_column($existingOptions ?? $this->options($fieldId), null, 'code');
        $now = date('Y-m-d H:i:s');
        $this->database->table('cms_content_field_option')->where('field_id', $fieldId)->where('archived_at', null)->set(['archived_at' => $now, 'updated_at' => $now])->update();
        foreach ($options as $position => $option) {
            $values = $option + ['sort_order' => $position, 'archived_at' => null, 'updated_at' => $now];
            if (isset($existing[$option['code']])) {
                $this->database->table('cms_content_field_option')->where('id', (int) $existing[$option['code']]['id'])->set($values)->update();
            } else {
                $this->database->table('cms_content_field_option')->insert($values + ['field_id' => $fieldId, 'created_at' => $now]);
            }
        }
        $this->clearFieldCatalog();
    }

    /**
     * Synchronizes child definitions without deleting historical values
     *
     * @param list<array{id:int|null,code:string,name:string,kind:string,required:int,localized:int,row_id?:int|null,span?:int}> $children
     * @param list<array<string,mixed>>|null $existingChildren
     */
    public function saveRepeaterFields(int $fieldId, array $children, ?array $existingChildren = null): void
    {
        $existing = array_column($existingChildren ?? $this->repeaterFields($fieldId), null, 'id');
        $now = date('Y-m-d H:i:s');
        $this->database->table('cms_content_repeater_field')
            ->where('field_id', $fieldId)
            ->where('archived_at', null)
            ->set(['archived_at' => $now, 'updated_at' => $now])
            ->update();
        foreach ($children as $position => $child) {
            $values = [
                'code' => $child['code'],
                'name' => $child['name'],
                'kind' => $child['kind'],
                'required' => $child['required'],
                'localized' => $child['localized'],
                'row_id' => $child['row_id'] ?? null,
                'span' => $child['span'] ?? 12,
                'sort_order' => $position,
                'archived_at' => null,
                'updated_at' => $now,
            ];
            if ($child['id'] !== null && isset($existing[$child['id']])) {
                $this->database->table('cms_content_repeater_field')
                    ->where('id', $child['id'])
                    ->where('field_id', $fieldId)
                    ->set($values)
                    ->update();

                continue;
            }
            $this->database->table('cms_content_repeater_field')->insert(
                $values + ['field_id' => $fieldId, 'created_at' => $now],
            );
        }
        $this->clearFieldCatalog();
    }

    /**
     * Invalidates definitions changed within the current request
     */
    private function clearFieldCatalog(): void
    {
        $this->snapshot = null;
        $this->fieldCatalog = [];
    }

    /**
     * Returns all child definitions including archived ones
     *
     * @return list<array<string,mixed>>
     */
    public function repeaterFields(int $fieldId): array
    {
        return $this->database->table('cms_content_repeater_field')
            ->where('field_id', $fieldId)
            ->orderBy('sort_order', 'ASC')
            ->orderBy('id', 'ASC')
            ->getArray();
    }

    /**
     * Loads field usage required by definition change validation in bounded queries
     *
     * @param list<int> $valueFieldIds
     * @param list<int> $relationFieldIds
     * @param list<int> $multipleRelationFieldIds
     * @param list<int> $repeaterFieldIds
     * @return array{
     *     values: array<int,true>,
     *     relations: array<int,true>,
     *     multiple_relations: array<int,true>,
     *     repeater_values: array<int,true>
     * }
     */
    public function fieldUsage(
        array $valueFieldIds,
        array $relationFieldIds,
        array $multipleRelationFieldIds,
        array $repeaterFieldIds,
    ): array {
        $usage = [
            'values' => [],
            'relations' => [],
            'multiple_relations' => [],
            'repeater_values' => [],
        ];

        $valueFieldIds = array_values(array_unique($valueFieldIds));
        if ($valueFieldIds !== []) {
            foreach (['cms_content_record_value', 'cms_content_record_translation_value'] as $table) {
                foreach ($this->database->table($table)
                    ->selectRaw('DISTINCT field_id')
                    ->whereIn('field_id', $valueFieldIds)
                    ->getArray() as $row) {
                    $usage['values'][(int) $row['field_id']] = true;
                }
            }
        }

        $relationFieldIds = array_values(array_unique($relationFieldIds));
        $multipleRelationFieldIds = array_values(array_unique($multipleRelationFieldIds));
        if ($relationFieldIds !== []) {
            foreach ($this->database->table('cms_content_record_relation')
                ->selectRaw('DISTINCT field_id')
                ->whereIn('field_id', $relationFieldIds)
                ->getArray() as $row) {
                $usage['relations'][(int) $row['field_id']] = true;
            }
        }

        if ($multipleRelationFieldIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($multipleRelationFieldIds), '?'));
            $sql = 'SELECT DISTINCT relation_a.field_id'
                . ' FROM cms_content_record_relation relation_a'
                . ' INNER JOIN cms_content_record_relation relation_b'
                . ' ON relation_b.field_id = relation_a.field_id'
                . ' AND relation_b.source_record_id = relation_a.source_record_id'
                . ' AND relation_b.id > relation_a.id'
                . ' WHERE relation_a.field_id IN (' . $placeholders . ')';
            $rows = $this->database->select(
                sql: $sql,
                bindings: $multipleRelationFieldIds,
            );
            foreach ($rows as $row) {
                $usage['multiple_relations'][(int) $row['field_id']] = true;
            }
        }

        $repeaterFieldIds = array_values(array_unique($repeaterFieldIds));
        if ($repeaterFieldIds !== []) {
            foreach (['cms_content_repeater_item_value', 'cms_content_repeater_item_translation_value'] as $table) {
                foreach ($this->database->table($table)
                    ->selectRaw('DISTINCT child_field_id')
                    ->whereIn('child_field_id', $repeaterFieldIds)
                    ->getArray() as $row) {
                    $usage['repeater_values'][(int) $row['child_field_id']] = true;
                }
            }
        }

        return $usage;
    }

    /**
     * Returns Content Types indexed by their identifiers
     *
     * @param list<int> $typeIds
     * @return array<int,array<string,mixed>>
     */
    public function typesByIds(array $typeIds, bool $lock = false): array
    {
        $typeIds = array_values(array_unique($typeIds));
        if ($typeIds === []) {
            return [];
        }

        $query = $this->database->table('cms_content_type')
            ->whereIn('id', $typeIds)
            ->orderBy('id', 'ASC');

        return array_column(
            ($lock ? $query->lockForUpdate() : $query)->getArray(),
            null,
            'id',
        );
    }
}
