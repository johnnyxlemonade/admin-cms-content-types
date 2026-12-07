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

use DateTimeImmutable;
use InvalidArgumentException;
use Lemonade\Cms\CmsPublicationState;
use Lemonade\Cms\ContentTypes\Exception\UniqueValueConflictException;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\UniqueValueIdentity;
use Lemonade\Cms\ContentTypes\Public\RepeatedFieldItem;
use Lemonade\Cms\ContentTypes\Record\RecordFieldValue;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\Exception\DatabaseException;
use Lemonade\Framework\Database\QueryBuilder;
use RuntimeException;

/**
 * Queries and persists dynamic records and their typed values
 */
final class RecordModel
{
    private const int WRITE_BATCH_SIZE = 1000;

    private const string RELATION_TARGET_TITLE = "COALESCE(NULLIF(t.title, ''), d.title)";

    public const array FILTERS = [
        'integer' => ['number', '/^-?(?:0|[1-9][0-9]{0,15})$/D'],
        'decimal' => ['number', '/^-?(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?$/D'],
        'date' => ['date', '/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D'],
        'datetime' => ['datetime-local', '/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D'],
    ];

    private readonly UniqueValueIdentity $uniqueValues;

    /**
     * @var array<int,list<array{id:int,unique_value_hash:string|null}>>
     */
    private array $preparedUniqueValueHashes = [];

    private ?int $writePayloadLimit = null;

    /**
     * Receives the database, field types and unique value identity
     */
    public function __construct(
        private readonly Database $database,
        private readonly FieldTypeRegistry $types,
        ?UniqueValueIdentity $uniqueValues = null,
    ) {
        $this->uniqueValues = $uniqueValues ?? new UniqueValueIdentity();
    }

    public function translationId(int $id, string $locale): ?int
    {
        $row = $this->database->table('cms_content_record_translation')->select(['id'])->where('record_id', $id)->where('locale', $locale)->first();
        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Distinguishes a missing row from an explicitly empty value when applying defaults
     *
     * @param list<array<string,mixed>> $fields
     * @return array<int,int|string|null>
     */
    public function values(int $typeId, int $id, string $locale, array $fields): array
    {
        return array_map(
            static fn(array $row): int|string|null => $row['value'],
            $this->valueState($typeId, $id, $locale, $fields)['values'],
        );
    }

    /**
     * Loads scalar values together with their persistence identities
     *
     * @param list<array<string,mixed>> $fields
     * @return array{translationId:int|null,values:array<int,array{id:int,value:int|string|null}>}
     */
    public function valueState(int $typeId, int $id, string $locale, array $fields): array
    {
        $rows = $this->database->table('cms_content_record_value')->where('type_id', $typeId)->where('record_id', $id)->getArray();
        $translationId = $this->translationId($id, $locale);
        if ($translationId !== null) {
            $rows = [...$rows, ...$this->database->table('cms_content_record_translation_value')->where('type_id', $typeId)->where('translation_id', $translationId)->getArray()];
        }
        $definitions = array_column($fields, null, 'id');
        $values = [];
        foreach ($rows as $row) {
            $field = $definitions[$row['field_id']] ?? null;
            if ($field === null) {
                continue;
            }
            $storage = $this->types->get((string) $field['kind'])->storage();
            $value = $row['value_' . $storage];
            if ($storage === 'option' && $value !== null) {
                $options = array_column($field['options'], 'code', 'id');
                $value = $options[$value] ?? null;
            }
            $values[(int) $row['field_id']] = [
                'id' => (int) $row['id'],
                'value' => $value === null ? null : (string) $value,
            ];
        }

        return ['translationId' => $translationId, 'values' => $values];
    }

    /**
     * Loads scalar values for records of several Content Types in two queries
     *
     * @param array<int,list<int>> $recordIdsByType
     * @param array<int,list<array<string,mixed>>> $fieldsByType
     * @return array<int,list<\Lemonade\Cms\ContentTypes\Record\RecordFieldValue>>
     */
    public function fieldValuesForTypes(
        array $recordIdsByType,
        string $locale,
        array $fieldsByType,
    ): array {
        $recordIds = array_values(array_unique(array_merge(...array_values($recordIdsByType))));
        if ($recordIds === []) {
            return [];
        }

        $storageFields = [];
        foreach ($fieldsByType as $fields) {
            foreach ($fields as $field) {
                if ($field['archived_at'] !== null) {
                    continue;
                }
                $storage = $this->types->get((string) $field['kind'])->storage();
                if ($storage !== null) {
                    $storageFields[(int) $field['localized']][(int) $field['id']] = $storage;
                }
            }
        }

        $stored = [];
        foreach ($storageFields as $scope => $fields) {
            $columns = ['v.record_id', 'v.field_id'];
            foreach (array_unique($fields) as $storage) {
                $columns[] = 'v.value_' . $storage;
            }
            $query = $scope === 1
                ? $this->database->table('cms_content_record_translation_value v')
                    ->joinOn('cms_content_record_translation t', 't.id', '=', 'v.translation_id')
                    ->where('t.locale', $locale)
                : $this->database->table('cms_content_record_value v');
            $rows = $query->select($columns)->whereIn('v.record_id', $recordIds)->whereIn('v.field_id', array_keys($fields))->getArray();
            foreach ($rows as $row) {
                $stored[$scope][(int) $row['record_id']][(int) $row['field_id']] = $row;
            }
        }

        $result = [];
        foreach ($recordIdsByType as $typeId => $typeRecordIds) {
            foreach ($typeRecordIds as $recordId) {
                $result[$recordId] = [];
                foreach ($fieldsByType[$typeId] ?? [] as $field) {
                    if ($field['archived_at'] !== null || $field['kind'] === 'relation' || FieldTypeRegistry::isRepeater((string) $field['kind'])) {
                        continue;
                    }
                    $storage = $this->types->get((string) $field['kind'])->storage();
                    $row = $stored[(int) $field['localized']][$recordId][(int) $field['id']] ?? [];
                    $value = $storage === null ? null : ($row['value_' . $storage] ?? null);
                    $result[$recordId][] = \Lemonade\Cms\ContentTypes\Record\RecordFieldValue::fromStored(
                        $field,
                        $value === null ? null : (string) $value,
                    );
                }
            }
        }

        return $result;
    }

    /**
     * Persists scalar values while the caller holds the CMS root lock
     *
     * @param list<array<string,mixed>> $fields
     * @param array<int,array{id:int|null,value:int|string|null,uniqueValueHash:string|null}> $values
     */
    public function save(
        int $typeId,
        int $id,
        string $locale,
        array $fields,
        array $values,
        ?int $translationId = null,
    ): void {
        $translationId ??= $this->translationId($id, $locale);
        $inserts = [];
        $updates = [];
        foreach ($fields as $field) {
            $fieldId = (int) $field['id'];
            if (!array_key_exists($fieldId, $values)) {
                continue;
            }
            $localized = (int) $field['localized'] === 1;
            $table = $localized ? 'cms_content_record_translation_value' : 'cms_content_record_value';
            $identity = ['record_id' => $id, 'type_id' => $typeId, 'field_id' => $fieldId];
            if ($localized) {
                $identity['translation_id'] = $translationId;
            }
            $storage = $this->types->get((string) $field['kind'])->storage();
            if ($storage === null) {
                throw new InvalidArgumentException('Scalar field must use scalar storage.');
            }
            $value = $values[$fieldId]['value'];
            if ($storage === 'option' && $value !== null) {
                $options = array_column($field['options'], 'id', 'code');
                $value = (int) $options[$value];
            }
            $columns = [
                'value_' . $storage => $value,
                'unique_value_hash' => $values[$fieldId]['uniqueValueHash'],
            ];
            $operation = $values[$fieldId]['id'] === null ? 'insert' : 'update';
            if ($operation === 'update') {
                $updates[$table][$storage]['rows'][] = ['id' => $values[$fieldId]['id']] + $columns;
                $updates[$table][$storage]['fieldIds'][(int) $values[$fieldId]['id']] = $fieldId;
                $updates[$table][$storage]['hashes'][$fieldId] = $values[$fieldId]['uniqueValueHash'];

                continue;
            }
            $inserts[$table][$storage]['rows'][] = $identity + $columns;
            $inserts[$table][$storage]['hashes'][$fieldId] = $values[$fieldId]['uniqueValueHash'];
        }

        foreach ($updates as $table => $groups) {
            foreach ($groups as $storage => $group) {
                foreach ($this->writeBatches($group['rows'], $storage === 'text' ? 'value_text' : null) as $batch) {
                    try {
                        $this->database->table($table)->batchUpdate($batch, 'id');
                    } catch (DatabaseException $exception) {
                        $this->throwValueWriteException(
                            exception: $exception,
                            table: $table,
                            recordId: $id,
                            hashes: $this->batchHashes(
                                batch: $batch,
                                hashes: $group['hashes'],
                                fieldIds: $group['fieldIds'],
                            ),
                        );
                    }
                }
            }
        }
        foreach ($inserts as $table => $groups) {
            foreach ($groups as $storage => $group) {
                foreach ($this->writeBatches($group['rows'], $storage === 'text' ? 'value_text' : null) as $batch) {
                    try {
                        $this->database->table($table)->batchInsert($batch);
                    } catch (DatabaseException $exception) {
                        $this->throwValueWriteException(
                            exception: $exception,
                            table: $table,
                            recordId: $id,
                            hashes: $this->batchHashes(
                                batch: $batch,
                                hashes: $group['hashes'],
                            ),
                        );
                    }
                }
            }
        }
    }

    /**
     * Restricts unique identities to the scalar rows in one write batch
     *
     * @param list<array<string,mixed>> $batch
     * @param array<int,string|null> $hashes
     * @param array<int,int> $fieldIds
     * @return array<int,string|null>
     */
    private function batchHashes(array $batch, array $hashes, array $fieldIds = []): array
    {
        $batchHashes = [];
        foreach ($batch as $row) {
            $fieldId = isset($row['field_id'])
                ? (int) $row['field_id']
                : ($fieldIds[(int) $row['id']] ?? null);
            if ($fieldId !== null && array_key_exists($fieldId, $hashes)) {
                $batchHashes[$fieldId] = $hashes[$fieldId];
            }
        }

        return $batchHashes;
    }

    /**
     * Maps a final unique-index collision back to its dynamic field
     *
     * @param array<int,string|null> $hashes
     */
    private function throwValueWriteException(
        DatabaseException $exception,
        string $table,
        int $recordId,
        array $hashes,
    ): never {
        if (!$this->isUniqueValueConstraint($exception)) {
            throw $exception;
        }

        $nonEmptyHashes = array_filter($hashes, static fn(?string $hash): bool => $hash !== null);
        if ($nonEmptyHashes !== []) {
            $conflict = $this->database->table($table)
                ->select(['field_id'])
                ->whereIn('unique_value_hash', array_values($nonEmptyHashes))
                ->whereRaw('record_id <> ?', [$recordId])
                ->first();
            if ($conflict !== null && isset($hashes[(int) $conflict['field_id']])) {
                throw new UniqueValueConflictException((int) $conflict['field_id'], $exception);
            }
        }

        $fieldId = array_key_first($hashes);
        if ($fieldId === null) {
            throw $exception;
        }

        throw new UniqueValueConflictException($fieldId, $exception);
    }

    /**
     * Creates the same unique identity used by persisted typed value rows
     *
     * @param array<string,mixed> $field
     */
    public function uniqueValueHash(array $field, int|string|null $value, string $locale): ?string
    {
        return $this->uniqueValues->fromNormalized($field, $value, $locale);
    }

    /**
     * Validates all stored values and prepares their binary identities in one pass
     *
     * @param array<string,mixed> $field
     * @return list<array{id:int,unique_value_hash:string|null}>|null
     */
    public function prepareUniqueValueHashes(array $field): ?array
    {
        if (!FieldTypeRegistry::supportsUniqueValue((string) $field['kind'])) {
            throw new InvalidArgumentException('Unsupported unique dynamic field.');
        }

        $seen = [];
        $prepared = [];
        foreach ($this->uniqueValueRows($field) as $row) {
            $hash = $this->uniqueValues->fromStored(
                $field,
                $row['value'] === null ? null : (string) $row['value'],
                (string) ($row['locale'] ?? ''),
            );
            if ($hash !== null && isset($seen[$hash])) {
                return null;
            }
            if ($hash !== null) {
                $seen[$hash] = true;
            }
            $prepared[] = [
                'id' => (int) $row['id'],
                'unique_value_hash' => $hash,
            ];
        }

        return $prepared;
    }

    /**
     * Runs the custom framework rule and retains its result only until it is consumed
     */
    public function fieldValuesAreUnique(int $fieldId): bool
    {
        $this->preparedUniqueValueHashes = [];
        $field = $this->uniqueField($fieldId);
        if ($field === null || !FieldTypeRegistry::supportsUniqueValue((string) $field['kind'])) {
            return false;
        }

        $hashes = $this->prepareUniqueValueHashes($field);
        if ($hashes === null) {
            return false;
        }
        $this->preparedUniqueValueHashes[$fieldId] = $hashes;

        return true;
    }

    /**
     * Returns and clears the hashes prepared by the immediately preceding validation
     *
     * @return list<array{id:int,unique_value_hash:string|null}>
     */
    public function takePreparedUniqueValueHashes(int $fieldId): array
    {
        if (!array_key_exists($fieldId, $this->preparedUniqueValueHashes)) {
            throw new InvalidArgumentException('Unique value hashes were not prepared.');
        }

        $hashes = $this->preparedUniqueValueHashes[$fieldId];
        $this->preparedUniqueValueHashes = [];

        return $hashes;
    }

    /**
     * Loads one persisted field and its stable select option identities
     *
     * @return array<string,mixed>|null
     */
    private function uniqueField(int $fieldId): ?array
    {
        $field = $this->database->table('cms_content_field')->where('id', $fieldId)->first();
        if ($field === null) {
            return null;
        }

        $field['options'] = $this->database->table('cms_content_field_option')
            ->where('field_id', $fieldId)
            ->getArray();

        return $field;
    }

    /**
     * Adds or clears unique identities while the caller holds the Content Type lock
     *
     * @param array<string,mixed> $field
     * @param list<array{id:int,unique_value_hash:string|null}> $hashes
     */
    public function synchronizeUniqueValueHashes(array $field, bool $enabled, array $hashes = []): void
    {
        if (!FieldTypeRegistry::supportsUniqueValue((string) $field['kind'])) {
            throw new InvalidArgumentException('Unsupported unique dynamic field.');
        }

        $table = (int) $field['localized'] === 1
            ? 'cms_content_record_translation_value'
            : 'cms_content_record_value';
        if (!$enabled) {
            $this->database->table($table)
                ->where('field_id', (int) $field['id'])
                ->set(['unique_value_hash' => null])
                ->update();

            return;
        }
        if ($hashes !== []) {
            foreach (array_chunk($hashes, self::WRITE_BATCH_SIZE) as $batch) {
                $this->database->table($table)->batchUpdate($batch, 'id');
            }
        }
    }

    /**
     * Returns stored values with their locale scope in one query
     *
     * @param array<string,mixed> $field
     * @return list<array<string,mixed>>
     */
    private function uniqueValueRows(array $field): array
    {
        $storage = $this->types->get((string) $field['kind'])->storage();
        if ($storage === null) {
            throw new InvalidArgumentException('Unique field must use scalar storage.');
        }

        $localized = (int) $field['localized'] === 1;
        $table = $localized
            ? 'cms_content_record_translation_value v'
            : 'cms_content_record_value v';
        $query = $this->database->table($table)
            ->select(['v.id', 'v.record_id'])
            ->selectRaw('v.value_' . $storage . ' AS value')
            ->where('v.field_id', (int) $field['id']);
        if ($localized) {
            return $query
                ->selectRaw('t.locale AS locale')
                ->joinOn('cms_content_record_translation t', 't.id', '=', 'v.translation_id')
                ->getArray();
        }

        return $query->selectRaw('NULL AS locale')->getArray();
    }

    private function isUniqueValueConstraint(DatabaseException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'uq_cms_content_record_unique_value')
            || str_contains($message, 'uq_cms_content_translation_unique_value');
    }

    /**
     * Loads ordered repeatable items and typed child values for several records
     *
     * @param list<int> $recordIds
     * @param list<array<string,mixed>> $fields
     * @return array<int,array<int,list<RepeatedFieldItem>>>
     */
    public function repeaterItemsForRecords(array $recordIds, string $locale, array $fields): array
    {
        $result = [];
        foreach ($recordIds as $recordId) {
            foreach ($fields as $field) {
                $result[$recordId][(int) $field['id']] = [];
            }
        }
        if ($recordIds === [] || $fields === []) {
            return $result;
        }
        $fieldIds = array_map(static fn(array $field): int => (int) $field['id'], $fields);
        $items = $this->database->table('cms_content_repeater_item')
            ->select(['id', 'record_id', 'field_id'])
            ->whereIn('record_id', $recordIds)
            ->whereIn('field_id', $fieldIds)
            ->orderBy('record_id')
            ->orderBy('field_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->getArray();
        if ($items === []) {
            return $result;
        }
        $itemIds = array_map(static fn(array $item): int => (int) $item['id'], $items);
        $childIds = [];
        foreach ($fields as $field) {
            foreach ($field['children'] as $child) {
                if ($child['archived_at'] === null) {
                    $childIds[(int) $child['localized']][] = (int) $child['id'];
                }
            }
        }

        $values = [];
        foreach ($childIds as $localized => $ids) {
            $query = $localized === 1
                ? $this->database->table('cms_content_repeater_item_translation_value v')
                    ->joinOn('cms_content_record_translation t', 't.id', '=', 'v.translation_id')
                    ->where('t.locale', $locale)
                : $this->database->table('cms_content_repeater_item_value v');
            $storedValues = $query->select(['v.item_id', 'v.child_field_id', 'v.value_text'])
                ->whereIn('v.item_id', $itemIds)
                ->whereIn('v.child_field_id', $ids)
                ->getArray();
            foreach ($storedValues as $value) {
                $values[$localized][(int) $value['item_id']][(int) $value['child_field_id']] = $value['value_text'];
            }
        }
        $definitions = array_column($fields, null, 'id');
        foreach ($items as $item) {
            $field = $definitions[$item['field_id']] ?? null;
            if ($field === null) {
                continue;
            }
            $children = [];
            foreach ($field['children'] as $child) {
                if ($child['archived_at'] !== null) {
                    continue;
                }
                $stored = $values[(int) $child['localized']][(int) $item['id']][(int) $child['id']] ?? null;
                $value = RecordFieldValue::fromStored(
                    $child + ['options' => []],
                    $stored === null ? null : (string) $stored,
                );
                $children[$value->getCode()] = $value;
            }
            $result[(int) $item['record_id']][(int) $item['field_id']][] = new RepeatedFieldItem(
                (int) $item['id'],
                $children,
            );
        }

        return $result;
    }

    /**
     * Persists changed repeaters while retaining item identities and unsubmitted child values
     *
     * @param array<int,array<string,mixed>> $fields
     * @param array<int,list<array{id:int|null,values:array<int,string|null>}>> $items
     * @param array<int,list<RepeatedFieldItem>> $current
     */
    public function saveRepeaters(
        int $typeId,
        int $recordId,
        ?int $translationId,
        array $fields,
        array $items,
        array $current,
    ): void {
        if ($items === []) {
            return;
        }

        $fieldIds = array_keys($items);
        sort($fieldIds, SORT_NUMERIC);
        $lockedItems = array_column(
            $this->database->table('cms_content_repeater_item')
                ->where('record_id', $recordId)
                ->whereIn('field_id', $fieldIds)
                ->orderBy('id', 'ASC')
                ->lockForUpdate()
                ->getArray(),
            null,
            'id',
        );

        $currentIds = [];
        foreach ($current as $fieldId => $fieldItems) {
            foreach ($fieldItems as $fieldItem) {
                $itemId = $fieldItem->getId();
                $currentIds[$fieldId][$itemId] = true;
                if (!isset($lockedItems[$itemId]) || (int) $lockedItems[$itemId]['field_id'] !== $fieldId) {
                    throw new InvalidArgumentException('Invalid repeated item identity.');
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        $kept = [];
        $itemUpdates = [];
        $valueChanges = [];
        foreach ($items as $fieldId => $fieldItems) {
            $field = $fields[$fieldId] ?? throw new InvalidArgumentException('Unknown repeated field.');
            $children = array_column($field['children'], null, 'id');
            foreach ($fieldItems as $position => $item) {
                $itemId = $item['id'];
                if ($itemId === null) {
                    $this->database->table('cms_content_repeater_item')->insert([
                        'record_id' => $recordId,
                        'type_id' => $typeId,
                        'field_id' => $fieldId,
                        'sort_order' => $position,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $itemId = (int) $this->database->lastInsertId();
                } elseif (!isset($currentIds[$fieldId][$itemId])) {
                    throw new InvalidArgumentException('Invalid repeated item identity.');
                } elseif ((int) $lockedItems[$itemId]['sort_order'] !== $position) {
                    $itemUpdates[] = [
                        'id' => $itemId,
                        'sort_order' => $position,
                        'updated_at' => $now,
                    ];
                }
                $kept[$itemId] = true;

                foreach ($item['values'] as $childId => $value) {
                    $child = $children[$childId] ?? throw new InvalidArgumentException('Unknown repeated child field.');
                    $localized = (int) $child['localized'] === 1;
                    $table = $localized
                        ? 'cms_content_repeater_item_translation_value'
                        : 'cms_content_repeater_item_value';
                    $identity = [
                        'item_id' => $itemId,
                        'record_id' => $recordId,
                        'field_id' => $fieldId,
                        'child_field_id' => $childId,
                    ];
                    if ($localized) {
                        $identity['translation_id'] = $translationId;
                    }
                    $valueChanges[$table][] = $identity + ['value_text' => $value];
                }
            }
        }

        if ($itemUpdates !== []) {
            foreach (array_chunk($itemUpdates, self::WRITE_BATCH_SIZE) as $batch) {
                $this->database->table('cms_content_repeater_item')->batchUpdate($batch, 'id');
            }
        }
        foreach ($valueChanges as $table => $changes) {
            $this->saveRepeaterValueChanges(
                table: $table,
                changes: $changes,
                localized: $table === 'cms_content_repeater_item_translation_value',
                translationId: $translationId,
            );
        }

        $removed = array_values(array_diff(array_keys($lockedItems), array_keys($kept)));
        if ($removed !== []) {
            $this->database->table('cms_content_repeater_item')
                ->where('record_id', $recordId)
                ->whereIn('id', $removed)
                ->delete();
        }
    }

    /**
     * @param list<array<string,mixed>> $changes
     */
    private function saveRepeaterValueChanges(
        string $table,
        array $changes,
        bool $localized,
        ?int $translationId,
    ): void {
        if ($changes === []) {
            return;
        }

        $itemIds = [];
        $childIds = [];
        foreach ($changes as $change) {
            $itemIds[(int) $change['item_id']] = true;
            $childIds[(int) $change['child_field_id']] = true;
        }
        $query = $this->database->table($table)
            ->select(['id', 'item_id', 'child_field_id'])
            ->whereIn('item_id', array_keys($itemIds))
            ->whereIn('child_field_id', array_keys($childIds));
        if ($localized) {
            $query = $query->where('translation_id', $translationId);
        }
        $existing = [];
        foreach ($query->getArray() as $row) {
            $existing[(int) $row['item_id']][(int) $row['child_field_id']] = (int) $row['id'];
        }

        $inserts = [];
        $updates = [];
        foreach ($changes as $change) {
            $rowId = $existing[(int) $change['item_id']][(int) $change['child_field_id']] ?? null;
            if ($rowId === null) {
                $inserts[] = $change;
            } else {
                $updates[] = ['id' => $rowId, 'value_text' => $change['value_text']];
            }
        }
        foreach ($this->writeBatches($updates, 'value_text') as $batch) {
            $this->database->table($table)->batchUpdate($batch, 'id');
        }
        foreach ($this->writeBatches($inserts, 'value_text') as $batch) {
            $this->database->table($table)->batchInsert($batch);
        }
    }

    /**
     * Keeps batch statements below both the row and active database packet limits
     *
     * @param list<array<string,mixed>> $rows
     * @return iterable<list<array<string,mixed>>>
     */
    private function writeBatches(array $rows, ?string $payloadColumn = null): iterable
    {
        if ($payloadColumn === null || count($rows) < 2) {
            yield from array_chunk($rows, self::WRITE_BATCH_SIZE);

            return;
        }

        $payloadLimit = $this->writePayloadLimit();
        $batch = [];
        $batchSize = 0;
        foreach ($rows as $row) {
            $rowSize = strlen((string) ($row[$payloadColumn] ?? '')) + 512;
            if ($batch !== [] && (count($batch) >= self::WRITE_BATCH_SIZE || $batchSize + $rowSize > $payloadLimit)) {
                yield $batch;
                $batch = [];
                $batchSize = 0;
            }

            $batch[] = $row;
            $batchSize += $rowSize;
        }

        yield $batch;
    }

    /**
     * Reserves one quarter of the active MySQL packet for SQL and non-payload bindings
     */
    private function writePayloadLimit(): int
    {
        if ($this->writePayloadLimit !== null) {
            return $this->writePayloadLimit;
        }

        $row = $this->database->select(
            sql: 'SELECT @@max_allowed_packet AS max_allowed_packet',
        )[0] ?? null;
        $maxAllowedPacket = (int) ($row['max_allowed_packet'] ?? 0);
        if ($maxAllowedPacket < 1) {
            throw new RuntimeException('The database did not report max_allowed_packet.');
        }

        return $this->writePayloadLimit = intdiv($maxAllowedPacket, 4) * 3;
    }

    /**
     * Checks whether shared required fields must remain valid for another published translation
     */
    public function hasOtherPublishedLocale(int $id, string $locale): bool
    {
        return $this->database->table('cms_content_record_translation')->where('record_id', $id)->where('publication_state', CmsPublicationState::Published->value)->whereRaw('locale <> ?', [$locale])->exists();
    }

    /**
     * Returns ordered target IDs for the requested sources and fields
     *
     * @param list<int> $sourceIds
     * @param list<int> $fieldIds
     * @return array<int,array<int,list<int>>>
     */
    public function relationIdsForSources(array $sourceIds, array $fieldIds): array
    {
        if ($sourceIds === [] || $fieldIds === []) {
            return [];
        }
        $rows = $this->database->table('cms_content_record_relation')
            ->select(['source_record_id', 'field_id', 'target_record_id'])
            ->whereIn('source_record_id', $sourceIds)->whereIn('field_id', $fieldIds)
            ->orderBy('source_record_id')->orderBy('field_id')->orderBy('sort_order')->orderBy('id')->getArray();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['source_record_id']][(int) $row['field_id']][] = (int) $row['target_record_id'];
        }
        return $result;
    }

    /**
     * Replaces several ordered relation fields while the caller holds the source root lock
     *
     * @param array<int,array{targetTypeId:int,ids:list<int>}> $relations
     */
    public function saveRelations(int $sourceId, int $sourceTypeId, array $relations): void
    {
        if ($relations === []) {
            return;
        }

        $this->database->table('cms_content_record_relation')
            ->where('source_record_id', $sourceId)
            ->whereIn('field_id', array_keys($relations))
            ->delete();

        $rows = [];
        foreach ($relations as $fieldId => $relation) {
            foreach ($relation['ids'] as $position => $targetId) {
                $rows[] = [
                    'source_record_id' => $sourceId,
                    'source_type_id' => $sourceTypeId,
                    'field_id' => $fieldId,
                    'target_record_id' => $targetId,
                    'target_type_id' => $relation['targetTypeId'],
                    'sort_order' => $position,
                ];
            }
        }
        foreach (array_chunk($rows, self::WRITE_BATCH_SIZE) as $batch) {
            $this->database->table('cms_content_record_relation')->batchInsert($batch);
        }
    }

    /**
     * Returns relation targets and optionally holds shared row locks until transaction completion
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public function relationTargets(int $typeId, array $ids, bool $lock = false): array
    {
        if ($ids === []) {
            return [];
        }
        $query = $this->database->table('cms_content_record')
            ->where('type_id', $typeId)
            ->whereIn('id', $ids)
            ->orderBy('id', 'ASC');
        $rows = ($lock ? $query->sharedLock() : $query)->getArray();
        return array_column($rows, null, 'id');
    }

    /**
     * Returns labels for selected target records in one locale
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public function relationTargetLabels(int $typeId, array $ids, string $locale): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->relationTargetProjection(
            query: $this->database->table('cms_content_record r'),
            locale: $locale,
        )
            ->where('r.type_id', $typeId)->whereIn('r.id', $ids)->where('r.deleted_at', null)->getArray();
        return array_column($rows, null, 'id');
    }

    /**
     * @return array<string,mixed>|null
     */
    public function record(int $typeId, int $id): ?array
    {
        return $this->database->table('cms_content_record')->where('type_id', $typeId)->where('id', $id)->first();
    }

    /**
     * @param list<int> $sourceIds
     * @param list<int> $fieldIds
     * @return list<array<string,mixed>>
     */
    public function relationRowsForSources(array $sourceIds, array $fieldIds, string $locale): array
    {
        if ($sourceIds === [] || $fieldIds === []) {
            return [];
        }

        return $this->relationTargetProjection(
            query: $this->database->table('cms_content_record_relation relation')
                ->joinOn('cms_content_record r', 'r.id', '=', 'relation.target_record_id'),
            locale: $locale,
            columns: ['relation.source_record_id', 'relation.field_id', 'relation.sort_order'],
        )
            ->whereIn('relation.source_record_id', $sourceIds)
            ->whereIn('relation.field_id', $fieldIds)
            ->orderBy('relation.source_record_id')
            ->orderBy('relation.field_id')
            ->orderBy('relation.sort_order')
            ->orderBy('relation.id')
            ->getArray();
    }

    /**
     * Restricts a record query to sources linked to any requested target
     *
     * @param int|list<int> $targetIds
     */
    public function filterByRelation(QueryBuilder $query, int $fieldId, int|array $targetIds): QueryBuilder
    {
        $targetIds = is_int($targetIds) ? [$targetIds] : $targetIds;
        if ($targetIds === []) {
            return $query->whereRaw('1 = 0');
        }
        $placeholders = implode(', ', array_fill(0, count($targetIds), '?'));
        return $query->whereRaw(
            'EXISTS (SELECT 1 FROM cms_content_record_relation relation'
            . ' WHERE relation.source_record_id = a.id AND relation.field_id = ? AND relation.target_record_id IN (' . $placeholders . '))',
            [$fieldId, ...$targetIds],
        );
    }

    /**
     * Restricts sources to records with or without a stored relation
     */
    public function filterByRelationPresence(QueryBuilder $query, int $fieldId, bool $present): QueryBuilder
    {
        return $query->whereRaw(
            ($present ? 'EXISTS' : 'NOT EXISTS')
            . ' (SELECT 1 FROM cms_content_record_relation relation'
            . ' WHERE relation.source_record_id = a.id AND relation.field_id = ?)',
            [$fieldId],
        );
    }

    /**
     * Builds the stored scalar value expression for one field
     *
     * @param array<string,mixed> $field
     */
    public function scalarFieldExpression(array $field): string
    {
        $storage = $this->types->get((string) $field['kind'])->storage();
        if ($storage === null) {
            throw new InvalidArgumentException('Field has no scalar storage.');
        }
        $id = (int) $field['id'];
        $alias = 'fv' . $id;
        $localized = (int) $field['localized'] === 1;
        $table = $localized ? 'cms_content_record_translation_value' : 'cms_content_record_value';
        $condition = $alias . '.record_id = a.id AND ' . $alias . '.field_id = ' . $id
            . ($localized ? ' AND ' . $alias . '.translation_id = t.id' : '');
        return 'SELECT ' . $alias . '.value_' . $storage . ' FROM ' . $table . ' ' . $alias . ' WHERE ' . $condition;
    }

    /**
     * Applies a supported scalar field filter to an existing record query
     *
     * @param array<string,mixed> $field
     */
    public function filterByScalar(QueryBuilder $query, array $field, string $filter): QueryBuilder
    {
        $storage = $this->types->get((string) $field['kind'])->storage();
        $expression = '(' . $this->scalarFieldExpression($field) . ')';
        if (isset(self::FILTERS[$storage])) {
            if (preg_match(self::FILTERS[$storage][1], $filter) !== 1) {
                throw new InvalidArgumentException('Invalid typed field filter.');
            }
            return $query->whereRaw($expression . ' = ?', [$storage === 'datetime' ? str_replace('T', ' ', $filter) . ':00' : $filter]);
        }
        if ($storage === 'boolean') {
            if (!in_array($filter, ['0', '1'], true)) {
                throw new InvalidArgumentException('Invalid boolean field filter.');
            }
            return $query->whereRaw($expression . ' = ?', [(int) $filter]);
        }
        if ($storage === 'option') {
            foreach ($field['options'] as $option) {
                if ($option['code'] === $filter && $option['archived_at'] === null) {
                    return $query->whereRaw($expression . ' = ?', [(int) $option['id']]);
                }
            }
            throw new InvalidArgumentException('Invalid option field filter.');
        }
        if ($storage === 'text') {
            return $query->whereRaw($expression . ' = ?', [$filter]);
        }
        throw new InvalidArgumentException('Unsupported scalar field filter.');
    }

    /**
     * Applies inclusive bounds to a numeric or temporal field
     *
     * @param array<string,mixed> $field
     * @param array{from?:string,to?:string} $bounds
     */
    public function filterByRange(QueryBuilder $query, array $field, array $bounds): QueryBuilder
    {
        if ($bounds === []) {
            return $query;
        }
        $storage = $this->types->get((string) $field['kind'])->storage();
        if (!isset(self::FILTERS[$storage])) {
            throw new InvalidArgumentException('Unsupported range field.');
        }

        $alias = 'range_value';
        $localized = (int) $field['localized'] === 1;
        $table = $localized ? 'cms_content_record_translation_value' : 'cms_content_record_value';
        $conditions = [$alias . '.record_id = a.id', $alias . '.field_id = ?'];
        $bindings = [(int) $field['id']];
        if ($localized) {
            $conditions[] = $alias . '.translation_id = t.id';
        }
        foreach ($bounds as $bound => $value) {
            $pattern = $storage === 'datetime'
                ? '/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(?::[0-9]{2})?$/D'
                : self::FILTERS[$storage][1];
            if (preg_match($pattern, $value) !== 1) {
                throw new InvalidArgumentException('Invalid typed range bound.');
            }
            if (in_array($storage, ['date', 'datetime'], true)) {
                $withSeconds = $storage === 'datetime' && substr_count($value, ':') === 1 ? $value . ':00' : $value;
                $format = $storage === 'date' ? 'Y-m-d' : 'Y-m-d\TH:i:s';
                $date = DateTimeImmutable::createFromFormat('!' . $format, $withSeconds);
                if ($date === false || $date->format($format) !== $withSeconds) {
                    throw new InvalidArgumentException('Invalid typed range bound.');
                }
            }
            $conditions[] = $alias . '.value_' . $storage . ($bound === 'from' ? ' >= ?' : ' <= ?');
            $bindings[] = $storage === 'datetime'
                ? str_replace('T', ' ', $value) . (substr_count($value, ':') === 1 ? ':00' : '')
                : $value;
        }

        return $query->whereRaw('EXISTS (SELECT 1 FROM ' . $table . ' ' . $alias . ' WHERE ' . implode(' AND ', $conditions) . ')', $bindings);
    }

    /**
     * Searches authorized target candidates for the relation option endpoint
     *
     * @return list<array<string,mixed>>
     */
    public function searchRelationTargets(
        int $typeId,
        string $locale,
        string $search,
        int $limit,
        int $offset,
        ?int $ownerId = null,
        ?int $excludeId = null,
        ?int $selectedId = null,
        bool $includeDeleted = false,
    ): array {
        $title = self::RELATION_TARGET_TITLE;
        $query = $this->relationTargetProjection(
            query: $this->database->table('cms_content_record r'),
            locale: $locale,
        )
            ->where('r.type_id', $typeId)
            ->orderBy('title')->orderBy('r.id');
        if (!$includeDeleted) {
            $query = $query->where('r.deleted_at', null);
        }
        if ($search !== '') {
            $condition = $title . ' LIKE ?';
            $bindings = ['%' . $search . '%'];
            if (ctype_digit($search)) {
                $condition = '(' . $condition . ' OR r.id = ?)';
                $bindings[] = (int) $search;
            }
            $query = $query->whereRaw($condition, $bindings);
        }
        if ($ownerId !== null) {
            $query = $query->where('r.owner_id', $ownerId);
        }
        if ($excludeId !== null) {
            $query = $query->whereRaw('r.id <> ?', [$excludeId]);
        }
        if ($selectedId !== null) {
            $query = $query->where('r.id', $selectedId);
        }
        return $query->limit($limit, $offset)->getArray();
    }

    /**
     * Adds the shared relation target identity and localized title projection
     *
     * @param list<string> $columns
     */
    private function relationTargetProjection(QueryBuilder $query, string $locale, array $columns = []): QueryBuilder
    {
        return $query
            ->select([...$columns, 'r.id', 'r.owner_id', 'r.deleted_at'])
            ->selectRaw(self::RELATION_TARGET_TITLE . ' AS title')
            ->joinRaw('cms_content_record_translation t', 't.record_id = r.id AND t.locale = ?', [$locale], 'LEFT')
            ->joinRaw('system_language l', 'l.is_default = 1', [], 'LEFT')
            ->joinRaw('cms_content_record_translation d', 'd.record_id = r.id AND d.locale = l.code', [], 'LEFT');
    }
}
