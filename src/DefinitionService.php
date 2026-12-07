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

namespace Lemonade\Cms\ContentTypes;

use Lemonade\Admin\Audit\AuditActor;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\PermissionSyncService;
use Lemonade\Admin\Editor\Exception\EditorCapabilityException;
use Lemonade\Admin\Editor\Exception\EditorEntityNotFoundException;
use Lemonade\Admin\Event\DomainEvent;
use Lemonade\Admin\Event\TransactionalEventCollector;
use Lemonade\Admin\Event\TransactionalEventProcessor;
use Lemonade\Admin\Http\AdminErrorCode;
use Lemonade\Admin\Identity\LocalActorGuard;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\ContentTypeDefinitionCache;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Framework\Database\Exception\DatabaseException;
use Lemonade\Framework\Http\HttpStatus;
use LogicException;

/**
 * Validates and saves Content Type definitions with audit events
 *
 * @phpstan-import-type DefinitionPayload from DefinitionValidation
 * @phpstan-import-type PreparedField from DefinitionValidation
 */
final readonly class DefinitionService
{
    public function __construct(
        private DefinitionModel $model,
        private DefinitionValidation $validation,
        private FieldTypeRegistry $types,
        private TransactionalEventProcessor $events,
        private LocalActorGuard $actors,
        private AuthorizationService $authorization,
        private ?PermissionSyncService $permissions = null,
        private ?ContentTypeDefinitionCache $definitionCache = null,
        private ?RecordModel $records = null,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function detail(int $id): array
    {
        $type = $this->model->type($id) ?? throw new EditorEntityNotFoundException('Content type not found.');
        $fields = array_map($this->types->editorField(...), $this->model->fields(
            id: $id,
            includeLayout: false,
        ));
        $tabs = [];
        $tabKeys = [];
        foreach ($this->model->tabs(typeId: $id) as $tab) {
            $key = 'tab-' . $tab['id'];
            $tabKeys[(int) $tab['id']] = $key;
            $tabs[] = [
                'id' => (int) $tab['id'],
                'key' => $key,
                'name' => (string) $tab['name'],
            ];
        }
        $columnsByRow = [];
        foreach ($fields as $field) {
            if ($field['archived'] === false) {
                $columnsByRow[(int) ($field['row_id'] ?? 0)][] = ['field' => $field['key'], 'span' => (int) $field['span']];
            }
        }
        $rows = [];
        foreach ($this->model->rows(typeId: $id) as $row) {
            $columns = $columnsByRow[(int) $row['id']] ?? [];
            if ($columns !== []) {
                $layoutRow = ['id' => (int) $row['id'], 'columns' => $columns];
                if ($row['tab_id'] !== null && isset($tabKeys[(int) $row['tab_id']])) {
                    $layoutRow['tab'] = $tabKeys[(int) $row['tab_id']];
                }
                $rows[] = $layoutRow;
            }
        }
        $type['definition'] = json_encode(['fields' => $fields, 'rows' => $rows, 'tabs' => $tabs], JSON_THROW_ON_ERROR);
        foreach ($this->model->routePrefixes($id) as $locale => $pathPrefix) {
            $type['route_prefix_' . $locale] = $pathPrefix;
        }

        return $type;
    }

    /**
     * Returns the default menu position for a new Content Type
     */
    public function nextSortOrder(): int
    {
        return $this->model->nextSortOrder();
    }

    /**
     * Saves a definition while preserving existing field and relation data
     *
     * @param array<string,mixed> $input
     */
    public function save(?int $id, array $input): int
    {
        $this->requireManagement();
        $actor = $this->actors->requireLocalUser();
        $values = $this->validation->type($input);
        $routePrefixes = $this->validation->routePrefixes($input);
        $definition = $this->validation->definition($input['definition'] ?? null);
        $storedType = $id === null ? null : $this->model->type(id: $id);
        $requiresRouteBaseGraphLock = $values['route_base_relation_field_id'] !== null
            || ($storedType !== null && $storedType['route_base_relation_field_id'] !== null);
        $definitionTypeIds = $this->definitionTypeIds(typeId: $id, definition: $definition);

        try {
            return $this->events->execute(
                actor: AuditActor::user($actor->id()),
                mutation: function (TransactionalEventCollector $events) use ($id, $input, $values, $routePrefixes, $definition, $requiresRouteBaseGraphLock, $definitionTypeIds): int {
                    if ($requiresRouteBaseGraphLock) {
                        $this->model->lockRouteBaseGraph();
                    } else {
                        $this->model->typesByIds(typeIds: $definitionTypeIds, lock: true);
                    }
                    $existing = $id === null ? null : ($this->model->type(
                        id: $id,
                        lock: true,
                    ) ?? throw new EditorEntityNotFoundException('Content type not found.'));
                    $values = $this->validateTypeChange(existing: $existing, input: $input, values: $values);
                    $storedFields = $id === null ? [] : $this->model->fields(
                        id: $id,
                        lock: true,
                        includeLayout: false,
                    );
                    $storedRows = $id === null ? [] : $this->model->rows(typeId: $id, lock: true);
                    $storedTabs = $id === null ? [] : $this->model->tabs(typeId: $id, lock: true);
                    $prepared = $this->validation->prepare(
                        definition: $definition,
                        storedFields: $storedFields,
                        storedRows: $storedRows,
                        storedTabs: $storedTabs,
                    );
                    $storedById = array_column($storedFields, null, 'id');
                    $uniqueValueHashes = $this->validateFieldChanges(
                        fields: $prepared,
                        storedById: $storedById,
                        existingType: $existing,
                    );
                    $this->validateRouteBaseRelationField(
                        typeId: $id,
                        fieldId: is_int($values['route_base_relation_field_id']) ? $values['route_base_relation_field_id'] : null,
                        fields: $prepared,
                    );

                    $typeId = $id ?? $this->model->createType($values);
                    if ($existing === null && $this->permissions !== null) {
                        $module = new RecordModule(
                            id: $typeId,
                            name: (string) $values['name'],
                            typeCode: (string) $values['code'],
                            enabled: (int) $values['enabled'] === 1,
                            canonicalUrlEnabled: (int) $values['canonical_url_enabled'] === 1,
                            seoEnabled: (int) $values['seo_enabled'] === 1,
                            displaySettingsEnabled: (int) $values['display_settings_enabled'] === 1,
                            routeBaseRelationFieldId: is_int($values['route_base_relation_field_id'])
                                ? $values['route_base_relation_field_id']
                                : null,
                        );
                        $this->permissions->syncDefinitions($module->permissionDefinitions());
                    }
                    [$tabIds, $rowIds] = $this->synchronizeLayout(typeId: $typeId, definition: $definition);
                    $this->saveFieldDefinitions(
                        typeId: $typeId,
                        fields: $prepared,
                        rowIds: $rowIds,
                        storedById: $storedById,
                        uniqueValueHashes: $uniqueValueHashes,
                    );
                    $this->model->deleteRowsExcept($typeId, array_values($rowIds));
                    $this->model->deleteTabsExcept($typeId, array_values($tabIds));

                    if ($existing !== null) {
                        $this->model->updateType($typeId, $values, (int) $existing['revision']);
                    }
                    if ((int) $values['canonical_url_enabled'] === 1 && $values['route_base_relation_field_id'] === null) {
                        $this->model->saveRoutePrefixes($typeId, $routePrefixes);
                    }
                    $this->definitionCache?->invalidateAfterCommit();
                    $events->record(new DomainEvent(
                        code: ModuleManifest::CODE . ($existing === null ? '.created' : '.updated'),
                        moduleCode: ModuleManifest::CODE,
                        entityType: 'cms_content_type',
                        entityKey: (string) $typeId,
                        payload: ['code' => $values['code'], 'field_count' => count($prepared)],
                    ));

                    return $typeId;
                },
            );
        } catch (DatabaseException $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'uq_cms_content_type_code')) {
                $this->validation->fail('code', 'duplicate');
            }
            if (str_contains($message, 'uq_cms_content_record_unique_value')
                || str_contains($message, 'uq_cms_content_translation_unique_value')) {
                $this->validation->failUniqueDefinition();
            }
            throw $exception;
        }
    }

    /**
     * Returns the Content Types whose rows must precede definition and foreign-key writes
     *
     * @param DefinitionPayload $definition
     * @return list<int>
     */
    private function definitionTypeIds(?int $typeId, array $definition): array
    {
        $typeIds = $typeId === null ? [] : [$typeId => true];
        foreach ($definition['fields'] as $field) {
            if (($field['kind'] ?? null) !== 'relation') {
                continue;
            }
            $targetTypeId = $field['relation_target_type_id'] ?? null;
            if ((!is_string($targetTypeId) && !is_int($targetTypeId))
                || preg_match('/^[1-9][0-9]*$/D', (string) $targetTypeId) !== 1
                || filter_var((string) $targetTypeId, FILTER_VALIDATE_INT) === false
            ) {
                continue;
            }
            $typeIds[(int) $targetTypeId] = true;
        }

        return array_map(intval(...), array_keys($typeIds));
    }

    /**
     * @param array<string,mixed>|null $existing
     * @param array<string,mixed> $input
     * @param array<string,int|string|null> $values
     * @return array<string,int|string|null>
     */
    private function validateTypeChange(?array $existing, array $input, array $values): array
    {
        if ($existing === null) {
            if ($this->model->codeExists((string) $values['code'])) {
                $this->validation->fail('code', 'duplicate');
            }
        } else {
            if ((string) $values['code'] !== (string) $existing['code']) {
                $this->validation->fail('code', 'immutable');
            }
            if ((string) ($input['revision'] ?? '') !== (string) $existing['revision']) {
                $this->validation->fail('_form', 'stale');
            }
        }
        if ((int) $values['canonical_url_enabled'] !== 1) {
            $values['route_base_relation_field_id'] = isset($existing['route_base_relation_field_id'])
                ? (int) $existing['route_base_relation_field_id']
                : null;
        }

        return $values;
    }

    /**
     * @param list<PreparedField> $fields
     * @param array<int,array<string,mixed>> $storedById
     * @param array<string,mixed>|null $existingType
     * @return array<int,list<array{id:int,unique_value_hash:string|null}>>
     */
    private function validateFieldChanges(array $fields, array $storedById, ?array $existingType): array
    {
        $targetTypeIds = [];
        $valueFieldIds = [];
        $relationFieldIds = [];
        $multipleRelationFieldIds = [];
        $repeaterFieldIds = [];
        $uniqueValueHashes = [];
        foreach ($fields as $field) {
            $fieldId = $field['id'];
            $previous = $fieldId === null ? null : $storedById[$fieldId];

            if ($field['values']['kind'] === 'relation') {
                $targetTypeId = (int) $field['values']['relation_target_type_id'];
                $targetTypeIds[$targetTypeId] = true;
                if ($previous !== null) {
                    if ((int) $previous['relation_target_type_id'] !== $targetTypeId) {
                        $relationFieldIds[$fieldId] = true;
                    }
                    if ((int) $previous['relation_multiple'] === 1
                        && (int) $field['values']['relation_multiple'] === 0) {
                        $multipleRelationFieldIds[$fieldId] = true;
                    }
                }
            }
            if ($fieldId === null) {
                continue;
            }
            $previous = $storedById[$fieldId];
            if ((int) $previous['localized'] !== (int) $field['values']['localized']) {
                $valueFieldIds[$fieldId] = true;
            }
            if ($field['values']['kind'] !== 'repeater') {
                continue;
            }

            $previousChildren = array_column($previous['children'], null, 'id');
            foreach ($field['children'] as $child) {
                if ($child['id'] !== null
                    && isset($previousChildren[$child['id']])
                    && (int) $previousChildren[$child['id']]['localized'] !== $child['localized']) {
                    $repeaterFieldIds[$child['id']] = true;
                }
            }
        }

        if ($existingType !== null) {
            unset($targetTypeIds[(int) $existingType['id']]);
        }
        $targetTypes = $this->model->typesByIds(
            typeIds: array_map(intval(...), array_keys($targetTypeIds)),
        );
        if ($existingType !== null) {
            $targetTypes[(int) $existingType['id']] = $existingType;
        }
        $usage = $this->model->fieldUsage(
            valueFieldIds: array_map(intval(...), array_keys($valueFieldIds)),
            relationFieldIds: array_map(intval(...), array_keys($relationFieldIds)),
            multipleRelationFieldIds: array_map(intval(...), array_keys($multipleRelationFieldIds)),
            repeaterFieldIds: array_map(intval(...), array_keys($repeaterFieldIds)),
        );

        foreach ($fields as $field) {
            $fieldId = $field['id'];
            $previous = $fieldId === null ? null : $storedById[$fieldId];
            if ($field['values']['kind'] === 'relation') {
                $targetTypeId = (int) $field['values']['relation_target_type_id'];
                $sameTarget = $previous !== null && (int) $previous['relation_target_type_id'] === $targetTypeId;
                $targetType = $targetTypes[$targetTypeId] ?? null;
                if ($targetType === null || (!$sameTarget && $targetType['deleted_at'] !== null)) {
                    $this->validation->fail('definition', 'relation_target_type');
                }
                if ($fieldId !== null && !$sameTarget && isset($usage['relations'][$fieldId])) {
                    $this->validation->fail('definition', 'relation_in_use');
                }
                $changedToSingle = $previous !== null
                    && (int) $previous['relation_multiple'] === 1
                    && (int) $field['values']['relation_multiple'] === 0;
                if ($fieldId !== null && $changedToSingle && isset($usage['multiple_relations'][$fieldId])) {
                    $this->validation->fail('definition', 'relation_in_use');
                }
            }
            if ($fieldId === null) {
                continue;
            }
            if (isset($usage['values'][$fieldId])) {
                $this->validation->fail('definition', 'localized_in_use');
            }
            if ((int) ($previous['unique_value'] ?? 0) === 0
                && (int) $field['values']['unique_value'] === 1) {
                $this->validation->uniqueFieldValues($fieldId, (string) $field['values']['name']);
                $uniqueValueHashes[$fieldId] = $this->recordModel()->takePreparedUniqueValueHashes($fieldId);
            }
            if ($field['values']['kind'] !== 'repeater') {
                continue;
            }
            foreach ($field['children'] as $child) {
                if ($child['id'] !== null && isset($usage['repeater_values'][$child['id']])) {
                    $this->validation->fail('definition', 'localized_in_use');
                }
            }
        }

        return $uniqueValueHashes;
    }

    /**
     * @param DefinitionPayload $definition
     * @return array{0:array<string,int>,1:array<int,int>}
     */
    private function synchronizeLayout(int $typeId, array $definition): array
    {
        $tabIds = [];
        foreach ($definition['tabs'] as $position => $tab) {
            $tabIds[$tab['key']] = $this->model->saveTab(
                typeId: $typeId,
                id: isset($tab['id']) ? (int) $tab['id'] : null,
                name: (string) $tab['name'],
                position: $position,
            );
        }

        $rowIds = [];
        foreach ($definition['rows'] as $position => $row) {
            $rowIds[$position] = $this->model->saveRow(
                typeId: $typeId,
                id: isset($row['id']) ? (int) $row['id'] : null,
                position: $position,
                tabId: isset($row['tab']) ? $tabIds[$row['tab']] : null,
            );
        }

        return [$tabIds, $rowIds];
    }

    /**
     * @param list<PreparedField> $fields
     * @param array<int,int> $rowIds
     * @param array<int,array<string,mixed>> $storedById
     * @param array<int,list<array{id:int,unique_value_hash:string|null}>> $uniqueValueHashes
     */
    private function saveFieldDefinitions(
        int $typeId,
        array $fields,
        array $rowIds,
        array $storedById,
        array $uniqueValueHashes,
    ): void {
        foreach ($fields as $field) {
            $attributes = $field['values'];
            $attributes['row_id'] = $field['row'] === null ? null : $rowIds[$field['row']];
            $fieldId = $this->model->saveField(
                typeId: $typeId,
                id: $field['id'],
                values: $attributes,
            );
            $previous = $field['id'] === null ? null : $storedById[$field['id']];
            if ($field['values']['kind'] === 'select') {
                $this->model->saveOptions(
                    fieldId: $fieldId,
                    options: $field['options'],
                    existingOptions: $previous['options'] ?? [],
                );
            }
            if ($field['values']['kind'] === 'repeater') {
                $this->model->saveRepeaterFields(
                    fieldId: $fieldId,
                    children: $field['children'],
                    existingChildren: $previous['children'] ?? [],
                );
            }
            if ($field['id'] === null) {
                continue;
            }

            $wasUnique = (int) ($storedById[$field['id']]['unique_value'] ?? 0) === 1;
            $isUnique = (int) $field['values']['unique_value'] === 1;
            if ($wasUnique !== $isUnique) {
                $this->recordModel()->synchronizeUniqueValueHashes(
                    field: $previous,
                    enabled: $isUnique,
                    hashes: $uniqueValueHashes[$fieldId] ?? [],
                );
            }
        }
    }

    private function recordModel(): RecordModel
    {
        return $this->records ?? throw new LogicException(
            'RecordModel is required to change dynamic field uniqueness.',
        );
    }

    /**
     * Validates the selected route-base field and the complete locked type graph
     *
     * @param list<PreparedField> $fields
     */
    private function validateRouteBaseRelationField(?int $typeId, ?int $fieldId, array $fields): void
    {
        if ($fieldId === null) {
            return;
        }
        if ($typeId === null) {
            $this->validation->fail('route_base_relation_field_id', 'route_base_relation_field');
        }

        $field = array_column($fields, null, 'id')[$fieldId] ?? null;
        if ($field === null
            || $field['values']['kind'] !== 'relation'
            || $field['values']['archived_at'] !== null
            || (int) $field['values']['relation_multiple'] !== 0
        ) {
            $this->validation->fail('route_base_relation_field_id', 'route_base_relation_field');
        }

        $configurations = $this->model->routeBaseRelationConfigurations();
        $configurations[$typeId] = [
            'source_type_id' => $typeId,
            'route_base_relation_field_id' => $fieldId,
            'field_type_id' => $typeId,
            'kind' => 'relation',
            'archived_at' => null,
            'relation_multiple' => 0,
            'relation_target_type_id' => $field['values']['relation_target_type_id'],
        ];

        $validated = [];
        foreach (array_keys($configurations) as $startTypeId) {
            $path = [];
            $sourceTypeId = (int) $startTypeId;
            while (isset($configurations[$sourceTypeId]) && !isset($validated[$sourceTypeId])) {
                if (isset($path[$sourceTypeId])) {
                    $this->validation->fail('route_base_relation_field_id', 'route_base_relation_cycle');
                }
                $configuration = $configurations[$sourceTypeId];
                $targetTypeId = (int) ($configuration['relation_target_type_id'] ?? 0);
                if ((int) ($configuration['field_type_id'] ?? 0) !== $sourceTypeId
                    || ($configuration['kind'] ?? null) !== 'relation'
                    || ($configuration['archived_at'] ?? null) !== null
                    || (int) ($configuration['relation_multiple'] ?? 1) !== 0
                    || $targetTypeId < 1
                ) {
                    $this->validation->fail('route_base_relation_field_id', 'route_base_relation_field');
                }
                $path[$sourceTypeId] = true;
                $sourceTypeId = $targetTypeId;
            }
            $validated += $path;
        }
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->requireManagement();
        $actor = $this->actors->requireLocalUser();
        $this->events->execute(AuditActor::user($actor->id()), function (TransactionalEventCollector $events) use ($id, $enabled): void {
            $type = $this->model->type($id, true) ?? throw new EditorEntityNotFoundException('Content type not found.');
            if (((int) $type['enabled'] === 1) === $enabled) {
                $events->noOp();

                return;
            }
            $this->model->updateType($id, ['enabled' => (int) $enabled], (int) $type['revision']);
            $this->definitionCache?->invalidateAfterCommit();
            $events->record(new DomainEvent(
                ModuleManifest::CODE . ($enabled ? '.enabled' : '.disabled'),
                ModuleManifest::CODE,
                'cms_content_type',
                (string) $id,
                ['code' => $type['code']],
            ));
        });
    }

    /**
     * Restoring a type leaves it disabled; child definitions are preserved.
     */
    public function setDeleted(int $id, bool $deleted): void
    {
        $this->requireManagement();
        $actor = $this->actors->requireLocalUser();
        $this->events->execute(AuditActor::user($actor->id()), function (TransactionalEventCollector $events) use ($id, $deleted): void {
            $type = $this->model->type($id, lock: true, includeDeleted: true) ?? throw new EditorEntityNotFoundException('Content type not found.');
            if (($type['deleted_at'] !== null) === $deleted) {
                $events->noOp();

                return;
            }
            $this->model->updateType($id, [
                'deleted_at' => $deleted ? date('Y-m-d H:i:s') : null,
                'enabled' => 0,
            ], (int) $type['revision']);
            $this->definitionCache?->invalidateAfterCommit();
            $events->record(new DomainEvent(
                ModuleManifest::CODE . ($deleted ? '.deleted' : '.restored'),
                ModuleManifest::CODE,
                'cms_content_type',
                (string) $id,
                ['code' => $type['code']],
            ));
        });
    }

    private function requireManagement(): void
    {
        if (!$this->authorization->hasPermission(ModuleManifest::CODE . '.manage_definitions')) {
            throw new EditorCapabilityException(HttpStatus::FORBIDDEN, AdminErrorCode::PERMISSION_DENIED, 'Permission denied.');
        }
    }
}
