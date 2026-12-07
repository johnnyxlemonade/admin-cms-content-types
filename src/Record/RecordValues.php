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

namespace Lemonade\Cms\ContentTypes\Record;

use DomainException;
use InvalidArgumentException;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Cms\CmsPublicationState;
use Lemonade\Cms\Content\CmsCanonicalRouteBaseProvider;
use Lemonade\Cms\Content\CmsContentValueWriter;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Cms\ContentTypes\Exception\UniqueValueConflictException;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\FieldValidation;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\RepeatedFieldItem;
use Lemonade\Cms\Routing\Cms\CmsRouteReservationService;
use Throwable;
use UnexpectedValueException;

/**
 * Validates and persists scalar and relation values for one Content Type
 */
final class RecordValues implements CmsContentValueWriter, CmsCanonicalRouteBaseProvider
{
    /**
     * @var array<int,array{id:int|null,value:int|string|null,uniqueValueHash:string|null}>
     */
    private array $prepared = [];

    /**
     * @var array<int,array{targetTypeId:int,ids:list<int>}>
     */
    private array $preparedRelations = [];

    /**
     * @var array<int,list<array{id:int|null,values:array<int,string|null>}>>
     */
    private array $preparedRepeaters = [];

    /**
     * @var array<int,list<RepeatedFieldItem>>
     */
    private array $preparedRepeaterCurrent = [];

    /**
     * @var list<array<string,mixed>>
     */
    private array $fields = [];

    /**
     * @var list<array<string,mixed>>|null
     */
    private ?array $loadedFields = null;

    private ?string $preparedRouteBasePath = null;

    private ?int $preparedTranslationId = null;

    /**
     * Receives the field definitions, storage and mandatory authorization service
     */
    public function __construct(
        private readonly RecordModule $module,
        private readonly DefinitionModel $definitions,
        private readonly RecordModel $model,
        private readonly FieldTypeRegistry $types,
        private readonly FieldValidation $validation,
        private readonly AuthorizationService $authorization,
        private readonly ?CmsRouteReservationService $routes = null,
    ) {}

    public function beforeCreateDraft(string $locale): void
    {
        $type = $this->definitions->type($this->module->id(), lock: true);
        if ($type === null || (int) $type['enabled'] !== 1) {
            throw new DomainException('records.validation.type_disabled');
        }
    }

    public function createDraft(int $id, string $locale): void
    {
        $this->prepare($id, $locale, CmsPublicationState::Draft, new RecordData(null, []));
        $this->save($id, $locale);
    }

    public function prepare(int $id, string $locale, CmsPublicationState $state, object $domain): bool
    {
        $this->resetPreparedState();
        try {
            if (!$domain instanceof RecordData) {
                throw new InvalidArgumentException('Unexpected content record data.');
            }

            // Serialize definition changes with content saves
            $this->definitions->type($this->module->id(), lock: true, includeDeleted: true);
            $this->loadedFields = null;
            $this->fields = $this->scalarFields(lock: true);
            $stored = $this->model->valueState($this->module->id(), $id, $locale, $this->fields);
            $this->preparedTranslationId = $stored['translationId'];
            $input = $domain->fields();
            $globalRequired = $state === CmsPublicationState::Published
                || $this->model->hasOtherPublishedLocale($id, $locale);

            $errors = $this->prepareScalarValues(
                recordId: $id,
                locale: $locale,
                state: $state,
                input: $input,
                stored: $stored['values'],
                globalRequired: $globalRequired,
            );
            if ($errors !== []) {
                throw new DefinitionValidationException($errors);
            }

            $errors = array_merge(
                $this->prepareRelationValues(
                    recordId: $id,
                    locale: $locale,
                    input: $input,
                    globalRequired: $globalRequired,
                ),
                $this->prepareRepeaterValues(
                    recordId: $id,
                    locale: $locale,
                    state: $state,
                    input: $input,
                    globalRequired: $globalRequired,
                ),
            );
            if ($errors !== []) {
                throw new DefinitionValidationException($errors);
            }

            return $this->prepared !== [] || $this->preparedRelations !== [] || $this->preparedRepeaters !== [];
        } catch (Throwable $exception) {
            $this->resetPreparedState();
            throw $exception;
        }
    }

    /**
     * @param array<string,mixed> $input
     * @param array<int,array{id:int,value:int|string|null}> $stored
     * @return array<string,string>
     */
    private function prepareScalarValues(
        int $recordId,
        string $locale,
        CmsPublicationState $state,
        array $input,
        array $stored,
        bool $globalRequired,
    ): array {
        $errors = [];
        foreach ($this->fields as $field) {
            $fieldId = (int) $field['id'];
            $key = 'field_' . $fieldId;
            $type = $this->types->get((string) $field['kind']);
            $projection = $this->types->editorField($field);
            if (array_key_exists($key, $input)) {
                $value = $input[$key];
            } elseif (array_key_exists($fieldId, $stored)) {
                $value = $this->displayValue($field, $stored[$fieldId]['value']);
            } else {
                $value = $projection['default_value'];
            }

            try {
                $result = $type->validate(['default_value' => $value] + $projection, $this->validation);
                $normalized = $result['values']['default_' . $type->storage()];
                $required = (int) $field['localized'] === 1
                    ? $state === CmsPublicationState::Published
                    : $globalRequired;
                if ($required && (int) $field['required'] === 1 && $this->isEmptyValue($normalized)) {
                    $this->validation->fail($key, 'required');
                }
                $uniqueValueHash = null;
                if ((int) ($field['unique_value'] ?? 0) === 1) {
                    $uniqueValueHash = $this->model->uniqueValueHash($field, $normalized, $locale);
                    $this->validation->uniqueValueHash(
                        field: $key,
                        label: (string) $field['name'],
                        hash: $uniqueValueHash,
                        recordId: $recordId,
                        localized: (int) $field['localized'] === 1,
                    );
                }
            } catch (DefinitionValidationException $exception) {
                $errors[$key] = implode(' ', $exception->errors());
                continue;
            }

            $storedValue = $stored[$fieldId]['value'] ?? null;
            if (!$this->valuesEqual($type->storage(), $storedValue, $normalized) || !array_key_exists($fieldId, $stored)) {
                $this->prepared[$fieldId] = [
                    'id' => $stored[$fieldId]['id'] ?? null,
                    'value' => $normalized,
                    'uniqueValueHash' => $uniqueValueHash,
                ];
            }
        }

        return $errors;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,string>
     */
    private function prepareRelationValues(int $recordId, string $locale, array $input, bool $globalRequired): array
    {
        $fields = $this->relationFields(lock: true);
        $currentRelations = $this->model->relationIdsForSources(
            [$recordId],
            array_map(static fn(array $field): int => (int) $field['id'], $fields),
        )[$recordId] ?? [];
        $errors = [];
        foreach ($fields as $field) {
            $fieldId = (int) $field['id'];
            $key = 'field_' . $fieldId;
            $current = $currentRelations[$fieldId] ?? [];
            $marker = $input[$key . '_present'] ?? null;
            try {
                if ($marker !== null && $marker !== '1') {
                    $this->validation->fail($key, 'invalid');
                }
                if ($marker === null && ($input[$key] ?? null) !== null) {
                    $this->validation->fail($key, 'invalid');
                }
                $selected = $marker === '1'
                    ? $this->relationInput($input[$key] ?? null, (int) $field['relation_multiple'] === 1, $key)
                    : $current;
                if ($fieldId === $this->module->routeBaseRelationFieldId()) {
                    $this->preparedRouteBasePath = count($selected) === 1
                        ? $this->activeCanonicalPath((int) $field['relation_target_type_id'], $selected[0], $locale)
                        : null;
                }
                if ($selected !== $current) {
                    $this->validateRelationTargets($field, array_values(array_diff($selected, $current)), $recordId, $key);
                }
                if ($globalRequired && (int) $field['required'] === 1 && $selected === []) {
                    $this->validation->fail($key, 'required');
                }
                if ($selected !== $current) {
                    $this->preparedRelations[$fieldId] = [
                        'targetTypeId' => (int) $field['relation_target_type_id'],
                        'ids' => $selected,
                    ];
                }
            } catch (DefinitionValidationException $exception) {
                $errors[$key] = implode(' ', $exception->errors());
            }
        }

        return $errors;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,string>
     */
    private function prepareRepeaterValues(
        int $recordId,
        string $locale,
        CmsPublicationState $state,
        array $input,
        bool $globalRequired,
    ): array {
        $fields = $this->repeaterFields(lock: true);
        $submittedFields = [];
        foreach ($fields as $field) {
            if (($input['field_' . $field['id'] . '_present'] ?? null) === '1') {
                $submittedFields[] = $field;
            }
        }
        $currentItems = [];
        if ($submittedFields !== []) {
            $currentItems = $this->model->repeaterItemsForRecords(
                recordIds: [$recordId],
                locale: $locale,
                fields: $submittedFields,
            )[$recordId] ?? [];
        }
        $errors = [];
        foreach ($fields as $field) {
            $fieldId = (int) $field['id'];
            $key = 'field_' . $fieldId;
            $marker = $input[$key . '_present'] ?? null;
            try {
                if ($marker === null) {
                    if (array_key_exists($key, $input)) {
                        $this->validation->fail($key, 'invalid');
                    }

                    continue;
                }
                if ($marker !== '1') {
                    $this->validation->fail($key, 'invalid');
                }
                $current = $currentItems[$fieldId] ?? [];
                $submitted = $input[$key] ?? ['order' => [], 'items' => []];
                $items = $this->repeaterInput(
                    input: $submitted,
                    field: $field,
                    current: $current,
                    state: $state,
                    globalRequired: $globalRequired,
                    key: $key,
                );
                $currentIds = array_map(static fn(RepeatedFieldItem $item): int => $item->getId(), $current);
                $submittedIds = array_values(array_filter(array_column($items, 'id'), is_int(...)));
                $changed = $currentIds !== $submittedIds;
                foreach ($items as $item) {
                    if ($item['id'] === null || $item['values'] !== []) {
                        $changed = true;
                    }
                }
                if ($changed) {
                    $this->preparedRepeaters[$fieldId] = $items;
                    $this->preparedRepeaterCurrent[$fieldId] = $current;
                }
            } catch (DefinitionValidationException $exception) {
                $errors[$key] = implode(' ', $exception->errors());
            }
        }

        return $errors;
    }

    private function resetPreparedState(): void
    {
        $this->prepared = [];
        $this->preparedRelations = [];
        $this->preparedRepeaters = [];
        $this->preparedRepeaterCurrent = [];
        $this->preparedRouteBasePath = null;
        $this->preparedTranslationId = null;
    }

    public function getPreparedPath(): ?string
    {
        return $this->preparedRouteBasePath;
    }

    public function findStoredPath(int $id, string $locale): ?string
    {
        $fieldId = $this->module->routeBaseRelationFieldId();
        if ($fieldId === null) {
            return null;
        }
        $field = array_column($this->relationFields(), null, 'id')[$fieldId] ?? null;
        if ($field === null || (int) $field['relation_multiple'] !== 0) {
            return null;
        }
        $selected = $this->model->relationIdsForSources([$id], [$fieldId])[$id][$fieldId] ?? [];
        if (count($selected) !== 1) {
            return null;
        }

        return $this->activeCanonicalPath((int) $field['relation_target_type_id'], $selected[0], $locale);
    }

    private function activeCanonicalPath(int $typeId, int $recordId, string $locale): ?string
    {
        return $this->routes?->activeReservationPath('cms.type_' . $typeId, $recordId, $locale);
    }

    /**
     * Parses ordered relation identifiers from submitted form values
     *
     * @return list<int>
     */
    private function relationInput(mixed $input, bool $multiple, string $key): array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (!$multiple && (is_string($input) || is_int($input))) {
            $input = [$input];
        }
        if (!is_array($input) || !array_is_list($input) || (!$multiple && count($input) > 1)) {
            $this->validation->fail($key, 'invalid');
        }
        $ids = [];
        $seen = [];
        foreach ($input as $value) {
            if (!is_string($value) && !is_int($value)) {
                $this->validation->fail($key, 'invalid');
            }
            $text = (string) $value;
            if (preg_match('/^[1-9][0-9]*$/D', $text) !== 1 || filter_var($text, FILTER_VALIDATE_INT) === false) {
                $this->validation->fail($key, 'invalid');
            }
            $id = (int) $text;
            if (isset($seen[$id])) {
                $this->validation->fail($key, 'duplicate');
            }
            $seen[$id] = true;
            $ids[] = $id;
        }
        return $ids;
    }

    /**
     * Checks newly selected targets while holding shared root row locks
     *
     * @param array<string,mixed> $field
     * @param list<int> $ids
     */
    private function validateRelationTargets(array $field, array $ids, int $sourceId, string $key): void
    {
        if ($ids === []) {
            return;
        }
        $typeId = (int) $field['relation_target_type_id'];
        $targetType = $this->definitions->type($typeId);
        if ($targetType === null || (int) $targetType['enabled'] !== 1) {
            $this->validation->fail($key, 'invalid');
        }
        sort($ids, SORT_NUMERIC);
        $targets = $this->model->relationTargets(typeId: $typeId, ids: $ids, lock: true);
        $module = 'cms.type_' . $typeId;
        foreach ($ids as $id) {
            $target = $targets[$id] ?? null;
            if ($id === $sourceId || $target === null || $target['deleted_at'] !== null) {
                $this->validation->fail($key, 'invalid');
            }
            $owner = $target['owner_id'] === null ? null : (int) $target['owner_id'];
            if (!$this->authorization->canForOwner($module . '.view', $module . '.view_own', $owner)) {
                $this->validation->fail($key, 'invalid');
            }
        }
    }

    /**
     * Checks whether a required scalar value has visible content
     */
    private function isEmptyValue(int|string|null $value): bool
    {
        if ($value === null) {
            return true;
        }

        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/^\s*$/u', $text) === 1;
    }

    /**
     * Compares stored and submitted values according to the storage type
     */
    private function valuesEqual(?string $storage, int|string|null $stored, int|string|null $value): bool
    {
        if ($storage === 'decimal' && $stored !== null && $value !== null) {
            return FieldValidation::compareNumbers((string) $stored, (string) $value) === 0;
        }
        if ($stored === null) {
            return $value === null;
        }

        return (string) $stored === (string) $value;
    }

    public function save(int $id, string $locale): void
    {
        try {
            $translationId = $this->preparedTranslationId ?? $this->model->translationId($id, $locale);
            try {
                $this->model->save(
                    typeId: $this->module->id(),
                    id: $id,
                    locale: $locale,
                    fields: $this->fields,
                    values: $this->prepared,
                    translationId: $translationId,
                );
            } catch (UniqueValueConflictException $exception) {
                $field = array_column($this->fields, null, 'id')[$exception->getFieldId()] ?? null;
                if ($field === null) {
                    throw $exception;
                }
                $this->validation->failUniqueValue(
                    'field_' . $exception->getFieldId(),
                    (string) $field['name'],
                );
            }
            if ($this->preparedRelations !== []) {
                $this->model->saveRelations(
                    sourceId: $id,
                    sourceTypeId: $this->module->id(),
                    relations: $this->preparedRelations,
                );
            }
            if ($this->preparedRepeaters !== []) {
                $this->model->saveRepeaters(
                    typeId: $this->module->id(),
                    recordId: $id,
                    translationId: $translationId,
                    fields: array_column($this->repeaterFields(), null, 'id'),
                    items: $this->preparedRepeaters,
                    current: $this->preparedRepeaterCurrent,
                );
            }
        } finally {
            $this->resetPreparedState();
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function activeFields(bool $lock = false): array
    {
        return $this->loadedFields ??= array_values(array_filter(
            $this->definitions->fields(
                id: $this->module->id(),
                lock: $lock,
                includeLayout: !$lock,
            ),
            static fn(array $field): bool => $field['archived_at'] === null,
        ));
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function scalarFields(bool $lock = false): array
    {
        return array_values(array_filter(
            $this->activeFields($lock),
            fn(array $field): bool => $this->types->get((string) $field['kind'])->storage() !== null,
        ));
    }

    /**
     * Returns active fields backed by ordered record relations
     *
     * @return list<array<string,mixed>>
     */
    public function relationFields(bool $lock = false): array
    {
        return array_values(array_filter($this->activeFields($lock), static fn(array $field): bool => $field['kind'] === 'relation'));
    }

    /**
     * Returns active ordered repeatable fields
     *
     * @return list<array<string,mixed>>
     */
    public function repeaterFields(bool $lock = false): array
    {
        return array_values(array_filter(
            $this->activeFields($lock),
            static fn(array $field): bool => $field['kind'] === 'repeater',
        ));
    }

    /**
     * Returns repeatable items for the record editor and preserves valid old input
     *
     * @param array<string,mixed> $input
     * @return array<int,list<array{key:string,id:int|null,values:array<int,string>}>>
     */
    public function repeaterEditorItems(int $id, string $locale, array $input = []): array
    {
        $fields = $this->repeaterFields();
        $stored = $this->model->repeaterItemsForRecords([$id], $locale, $fields)[$id] ?? [];
        $result = [];
        foreach ($fields as $field) {
            $fieldId = (int) $field['id'];
            $key = 'field_' . $fieldId;
            $submitted = $input[$key] ?? null;
            if (($input[$key . '_present'] ?? null) === '1') {
                if ($submitted === null) {
                    $result[$fieldId] = [];
                    continue;
                }
                if (is_array($submitted)) {
                    $restored = $this->restoreRepeaterInput($submitted, $field);
                    if ($restored !== null) {
                        $result[$fieldId] = $restored;
                        continue;
                    }
                }
            }
            foreach ($stored[$fieldId] ?? [] as $item) {
                $values = [];
                foreach ($item->getFields() as $child) {
                    $value = $child->getValue();
                    if ($value !== null && !is_string($value)) {
                        throw new UnexpectedValueException('Invalid repeated text value.');
                    }
                    $values[$child->getId()] = $value ?? '';
                }
                $result[$fieldId][] = [
                    'key' => (string) $item->getId(),
                    'id' => $item->getId(),
                    'values' => $values,
                ];
            }
            $result[$fieldId] ??= [];
        }

        return $result;
    }

    /**
     * Validates one submitted ordered item list
     *
     * @param array<string,mixed> $field
     * @param list<RepeatedFieldItem> $current
     * @return list<array{id:int|null,values:array<int,string|null>}>
     */
    private function repeaterInput(
        mixed $input,
        array $field,
        array $current,
        CmsPublicationState $state,
        bool $globalRequired,
        string $key,
    ): array {
        if (!is_array($input) || !is_array($input['order'] ?? null) || !array_is_list($input['order']) || !is_array($input['items'] ?? null) || count($input['order']) > 100) {
            $this->validation->fail($key, 'invalid');
        }
        if ($globalRequired && (int) $field['required'] === 1 && $input['order'] === []) {
            $this->validation->fail($key, 'required');
        }
        $children = array_column(array_filter(
            $field['children'],
            static fn(array $child): bool => $child['archived_at'] === null,
        ), null, 'id');
        $currentById = [];
        foreach ($current as $currentItem) {
            $currentById[$currentItem->getId()] = $currentItem;
        }
        $seen = [];
        $prepared = [];
        foreach ($input['order'] as $token) {
            if (!is_string($token) || preg_match('/^(?:[1-9][0-9]*|new_[a-zA-Z0-9-]{1,64})$/D', $token) !== 1 || isset($seen[$token])) {
                $this->validation->fail($key, 'invalid');
            }
            $seen[$token] = true;
            $itemInput = $input['items'][$token] ?? null;
            if (!is_array($itemInput)) {
                $this->validation->fail($key, 'invalid');
            }
            $itemId = str_starts_with($token, 'new_') ? null : (int) $token;
            if ($itemId !== null && (!isset($currentById[$itemId]) || (string) ($itemInput['id'] ?? '') !== $token)) {
                $this->validation->fail($key, 'invalid');
            }
            $prepared[] = [
                'id' => $itemId,
                'values' => $this->repeaterItemValues(
                    input: $itemInput,
                    children: $children,
                    current: $itemId === null ? null : $currentById[$itemId],
                    state: $state,
                    globalRequired: $globalRequired,
                    key: $key,
                ),
            ];
        }
        if (count($seen) !== count($input['items'])) {
            $this->validation->fail($key, 'invalid');
        }

        return $prepared;
    }

    /**
     * @param array<string,mixed> $input
     * @param array<int,array<string,mixed>> $children
     * @return array<int,string|null>
     */
    private function repeaterItemValues(
        array $input,
        array $children,
        ?RepeatedFieldItem $current,
        CmsPublicationState $state,
        bool $globalRequired,
        string $key,
    ): array {
        $allowedKeys = ['id'];
        $changedValues = [];
        foreach ($children as $childId => $child) {
            $childKey = 'field_' . $childId;
            $allowedKeys[] = $childKey;
            $value = $this->validation->text($input, $childKey);
            try {
                $type = $this->types->get((string) $child['kind']);
                $normalized = $type->validate(['default_value' => $value], $this->validation)['values']['default_text'];
                if ($normalized !== null && !is_string($normalized)) {
                    $this->validation->fail($key, 'invalid');
                }
                $required = (int) $child['localized'] === 1
                    ? $state === CmsPublicationState::Published
                    : $globalRequired;
                if ($required && (int) $child['required'] === 1 && $this->isEmptyValue($normalized)) {
                    $this->validation->fail($key, 'required');
                }
            } catch (DefinitionValidationException) {
                $this->validation->fail($key, 'invalid');
            }

            $currentValue = $current?->getField((string) $child['code'])->getValue();
            if ($currentValue !== null && !is_string($currentValue)) {
                throw new UnexpectedValueException('Invalid repeated text value.');
            }
            if ($current === null || ($currentValue ?? '') !== ($normalized ?? '')) {
                $changedValues[(int) $childId] = $normalized;
            }
        }
        if (array_diff(array_keys($input), $allowedKeys) !== []) {
            $this->validation->fail($key, 'invalid');
        }

        return $changedValues;
    }

    /**
     * Restores submitted items for a validation response without trusting their shape
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $field
     * @return list<array{key:string,id:int|null,values:array<int,string>}>|null
     */
    private function restoreRepeaterInput(array $input, array $field): ?array
    {
        if (!is_array($input['order'] ?? null) || !array_is_list($input['order']) || !is_array($input['items'] ?? null)) {
            return null;
        }
        $children = array_column($field['children'], null, 'id');
        $items = [];
        foreach ($input['order'] as $token) {
            if (!is_string($token) || !is_array($input['items'][$token] ?? null)) {
                return null;
            }
            $values = [];
            foreach ($children as $childId => $child) {
                if ($child['archived_at'] === null) {
                    $values[(int) $childId] = $this->validation->text($input['items'][$token], 'field_' . $childId);
                }
            }
            $items[] = [
                'key' => $token,
                'id' => ctype_digit($token) ? (int) $token : null,
                'values' => $values,
            ];
        }

        return $items;
    }

    /**
     * Returns authorized labels for existing relation selections
     *
     * @return array<int,array<int,string>>
     */
    public function relationOptions(int $id, string $locale): array
    {
        return $this->relationOptionsForRecords([$id], $locale)[$id] ?? [];
    }

    /**
     * Restores authorized selections from submitted editor values in their submitted order
     *
     * @param array<string,mixed> $input
     * @return array<int,array<int,string>>
     */
    public function relationOptionsWithInput(int $id, string $locale, array $input): array
    {
        $stored = $this->relationOptions($id, $locale);
        $selected = [];
        $idsByType = [];
        foreach ($this->relationFields() as $field) {
            $fieldId = (int) $field['id'];
            $key = 'field_' . $fieldId;
            if (($input[$key . '_present'] ?? null) !== '1') {
                continue;
            }
            try {
                $ids = $this->relationInput($input[$key] ?? null, (int) $field['relation_multiple'] === 1, $key);
            } catch (DefinitionValidationException) {
                continue;
            }
            $selected[$fieldId] = $ids;
            $typeId = (int) $field['relation_target_type_id'];
            foreach ($ids as $targetId) {
                $idsByType[$typeId][$targetId] = $targetId;
            }
        }
        if ($selected === []) {
            return $stored;
        }

        $labels = [];
        foreach ($idsByType as $typeId => $targetIds) {
            $targetType = $this->definitions->type($typeId);
            if ($targetType === null || (int) $targetType['enabled'] !== 1) {
                continue;
            }
            foreach ($this->model->relationTargetLabels($typeId, array_values($targetIds), $locale) as $targetId => $target) {
                if ((int) $targetId === $id) {
                    continue;
                }
                $ownerId = $target['owner_id'] === null ? null : (int) $target['owner_id'];
                $module = 'cms.type_' . $typeId;
                if (!$this->authorization->canForOwner($module . '.view', $module . '.view_own', $ownerId)) {
                    continue;
                }
                $title = trim((string) ($target['title'] ?? ''));
                $labels[$typeId][(int) $targetId] = $title === '' ? '#' . $targetId : $title;
            }
        }

        foreach ($this->relationFields() as $field) {
            $fieldId = (int) $field['id'];
            if (!isset($selected[$fieldId])) {
                continue;
            }
            $typeId = (int) $field['relation_target_type_id'];
            $options = [];
            foreach ($selected[$fieldId] as $targetId) {
                if (isset($labels[$typeId][$targetId])) {
                    $options[$targetId] = $labels[$typeId][$targetId];
                } elseif (isset($stored[$fieldId][$targetId])) {
                    $options[$targetId] = $stored[$fieldId][$targetId];
                }
            }
            $stored[$fieldId] = $options + ($stored[$fieldId] ?? []);
        }
        return $stored;
    }

    /**
     * Returns authorized labels for relation selections on several source records
     *
     * @param list<int> $sourceIds
     * @param list<array<string,mixed>>|null $fields
     * @return array<int,array<int,array<int,string>>>
     */
    public function relationOptionsForRecords(array $sourceIds, string $locale, ?array $fields = null): array
    {
        $modules = [];
        foreach ($fields ?? $this->relationFields() as $field) {
            $modules[(int) $field['id']] = 'cms.type_' . (int) $field['relation_target_type_id'];
        }
        if ($sourceIds === [] || $modules === []) {
            return [];
        }

        $options = [];
        foreach ($this->model->relationRowsForSources($sourceIds, array_keys($modules), $locale) as $target) {
            $sourceId = (int) $target['source_record_id'];
            $fieldId = (int) $target['field_id'];
            $targetId = (int) $target['id'];
            $owner = $target['owner_id'] === null ? null : (int) $target['owner_id'];
            $module = $modules[$fieldId];
            if (!$this->authorization->canForOwner($module . '.view', $module . '.view_own', $owner)) {
                $options[$sourceId][$fieldId][$targetId] = '#' . $targetId . ' [unavailable]';
                continue;
            }
            $title = trim((string) ($target['title'] ?? ''));
            $label = $title === '' ? '#' . $targetId : $title;
            if ($target['deleted_at'] !== null) {
                $label .= ' [deleted]';
            }
            $options[$sourceId][$fieldId][$targetId] = $label;
        }
        return $options;
    }

    /**
     * Returns current scalar and ordered relation values for the editor
     *
     * @return array<string,int|string|list<string>|null>
     */
    public function editorValues(int $id, string $locale): array
    {
        $fields = $this->scalarFields();
        $stored = $this->model->values($this->module->id(), $id, $locale, $fields);
        $values = [];
        foreach ($fields as $field) {
            $fieldId = (int) $field['id'];
            $values['field_' . $fieldId] = array_key_exists($fieldId, $stored)
                ? $this->displayValue($field, $stored[$fieldId])
                : $this->types->get((string) $field['kind'])->editorValues($field)['default_value'];
        }
        $relationFields = $this->relationFields();
        $relationIds = $this->model->relationIdsForSources(
            [$id],
            array_map(static fn(array $field): int => (int) $field['id'], $relationFields),
        )[$id] ?? [];
        foreach ($relationFields as $field) {
            $fieldId = (int) $field['id'];
            $ids = $relationIds[$fieldId] ?? [];
            $values['field_' . $fieldId] = (int) $field['relation_multiple'] === 1
                ? array_map(strval(...), $ids)
                : (isset($ids[0]) ? (string) $ids[0] : '');
            $values['field_' . $fieldId . '_present'] = '1';
        }
        return $values;
    }

    /**
     * Converts a stored scalar into its editor representation
     *
     * @param array<string,mixed> $field
     */
    private function displayValue(array $field, int|string|null $value): int|string|null
    {
        $type = $this->types->get((string) $field['kind']);
        return $type->editorValues(['default_' . $type->storage() => $value] + $field)['default_value'];
    }
}
