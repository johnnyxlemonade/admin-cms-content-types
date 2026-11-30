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

use DateTimeImmutable;
use InvalidArgumentException;
use Lemonade\Cms\CmsPublicationState;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecord;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordCollection;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordProjection;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordReference;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordSitemapEntry;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordSummary;
use Lemonade\Cms\ContentTypes\Record\RecordFieldValue;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\Routing\Cms\PublicCmsUrlBuilder;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\QueryBuilder;

/**
 * Selects publicly visible records and lightweight projections using the publication scope
 *
 * @internal
 */
final class PublishedRecordSelector
{
    private const int HYDRATION_BATCH_SIZE = 500;

    /**
     * Visibility established by lighter selections within this reader and locale
     *
     * @var array<int,array<string,array<int,true>>>
     */
    private array $visibleIds = [];

    /**
     * Connects publication queries to the shared catalog and record hydration
     */
    public function __construct(
        private readonly Database $database,
        private readonly RecordModel $records,
        private readonly FieldTypeRegistry $fieldTypes,
        private readonly PublicCmsUrlBuilder $urls,
        private readonly PublishedRecordCatalog $catalog,
        private readonly PublishedRecordHydrator $hydrator,
    ) {}

    /**
     * Returns canonical URLs of published translations in enabled language order
     *
     * @return array<string,string>
     */
    public function languageAlternatives(string $typeCode, int $id, PublicLocaleResolution $resolution): array
    {
        if (!$this->catalog->isAvailable() || $resolution->getLocale() === null) {
            return [];
        }

        $type = $this->catalog->getType($typeCode);
        if (!$type->enabled()) {
            return [];
        }

        $rows = $this->publishedScope($type)
            ->select(['t.locale', 'route.path'])
            ->where('a.id', $id)
            ->whereRaw('route.path IS NOT NULL')
            ->orderBy('language.sort_order', 'ASC')
            ->orderBy('language.code', 'ASC')
            ->getArray();

        $alternatives = [];
        foreach ($rows as $row) {
            $locale = (string) $row['locale'];
            $alternatives[$locale] = $this->urls->build($resolution, $locale, (string) $row['path']);
        }

        return $alternatives;
    }

    /**
     * Returns one visible record or null when the record is unavailable
     */
    public function record(string $typeCode, int $id, PublicLocaleResolution $locale): ?PublishedRecord
    {
        if (!$this->catalog->isAvailable()) {
            return null;
        }

        $type = $this->catalog->getType($typeCode);
        $language = $locale->getLocale();

        if (!$type->enabled() || $language === null) {
            return null;
        }

        $row = $this->publishedQuery($type, $language)->where('a.id', $id)->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrator->hydrate($type, [PublishedRecordBaseRow::fromRow($row)], $locale)[0];
    }

    /**
     * Returns a page of visible records filtered by field codes
     */
    public function collection(
        string $typeCode,
        PublicLocaleResolution $locale,
        PublishedRecordCriteria $criteria,
        ?PublishedRecordProjection $projection = null,
    ): PublishedRecordCollection {
        $page = $criteria->getPage();
        $perPage = $criteria->getPerPage();

        if ($page < 1 || $perPage < 1) {
            throw new InvalidArgumentException('Page and page size must be positive.');
        }

        if (!$this->catalog->isAvailable()) {
            return new PublishedRecordCollection([], 0, $page, $perPage);
        }

        $type = $this->catalog->getType($typeCode);
        $fields = $projection === null ? null : $this->hydrator->projectionFields($type, $projection);
        $sortColumn = $this->resolveSortExpression($this->catalog->getFieldsByCode($type), $criteria->getSortBy());
        $direction = $this->sortDirection($criteria);
        $query = $this->listingQuery($type, $locale, $criteria);
        if ($query === null) {
            return new PublishedRecordCollection([], 0, $page, $perPage);
        }

        $total = $query->countAllResults();

        if ($total === 0 || $page - 1 > intdiv($total - 1, $perPage)) {
            return new PublishedRecordCollection([], $total, $page, $perPage);
        }

        $query = $this->applySorting($query, $criteria, $sortColumn, $direction)->orderBy('a.id', 'DESC');
        $items = $this->hydrateListing($query->limit($perPage, ($page - 1) * $perPage), $type, $locale, $fields, $projection?->includesThumbnail() ?? false);

        return new PublishedRecordCollection($items, $total, $page, $perPage);
    }

    /**
     * Selects a listing without counting the result set
     *
     * @return list<PublishedRecord>
     */
    public function items(
        string $typeCode,
        PublicLocaleResolution $locale,
        PublishedRecordCriteria $criteria,
        ?int $limit,
        ?PublishedRecordProjection $projection,
    ): array {
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Record limit must be positive.');
        }
        if (!$this->catalog->isAvailable()) {
            return [];
        }
        $type = $this->catalog->getType($typeCode);
        $fields = $projection === null ? null : $this->hydrator->projectionFields($type, $projection);
        $query = $this->listingQuery($type, $locale, $criteria);
        if ($query === null) {
            return [];
        }
        if ($limit !== null) {
            $query = $query->limit($limit);
        }

        return $this->hydrateListing($query->orderBy('t.published_at', 'DESC')->orderBy('a.id', 'DESC'), $type, $locale, $fields, $projection?->includesThumbnail() ?? false);
    }

    /**
     * @param list<string> $resultFields Scalar or repeater codes needed by the caller
     * @return list<PublishedRecordSummary>
     */
    public function summaries(
        string $typeCode,
        PublicLocaleResolution $locale,
        PublishedRecordCriteria $criteria,
        array $resultFields,
        int $limit,
    ): array {
        if ($limit < 1) {
            throw new InvalidArgumentException('Record limit must be positive.');
        }
        $language = $locale->getLocale();
        if ($language === null || !$this->catalog->isAvailable()) {
            return [];
        }

        $type = $this->catalog->getType($typeCode);
        if (!$type->enabled()) {
            return [];
        }

        $fields = $this->catalog->getFieldsByCode($type);
        $this->validateSearchFields($fields, $criteria);
        $query = $this->publishedScope($type, $language)->select(['a.id', 't.title', 'route.path']);
        $query = $this->applySearch($query, $fields, $criteria, $language);
        $scalars = [];
        $repeaters = [];
        foreach (array_unique($resultFields) as $code) {
            $field = $fields[$code] ?? null;
            if ($field === null || $field->isArchived()) {
                throw new InvalidArgumentException('Unknown result field: ' . $code);
            }
            $definition = $field->toModelDefinition();
            if ($field->getKind() === 'repeater') {
                $repeaters[$code] = $definition;
                continue;
            }

            $expression = $this->records->scalarFieldExpression($definition);
            $query = $query->selectRaw('(' . $expression . ') AS field_' . $field->getId());
            $scalars[$code] = $definition;
        }

        $rows = $query->orderBy('t.published_at', 'DESC')->orderBy('a.id', 'DESC')->limit($limit)->getArray();
        $items = $repeaters === [] ? [] : $this->records->repeaterItemsForRecords(
            array_map(intval(...), array_column($rows, 'id')),
            $language,
            array_values($repeaters),
        );

        $results = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $this->visibleIds[$type->id()][$language][$id] = true;
            $values = [];
            foreach ($scalars as $code => $definition) {
                $value = $row['field_' . $definition['id']];
                $values[$code] = RecordFieldValue::fromStored($definition, $value === null ? null : (string) $value);
            }
            $sections = [];
            foreach ($repeaters as $code => $definition) {
                $sections[$code] = $items[$id][$definition['id']] ?? [];
            }
            $results[] = new PublishedRecordSummary(
                $id,
                (string) $row['title'],
                $row['path'] === null ? null : $this->urls->build($locale, $language, (string) $row['path']),
                $values,
                $sections,
            );
        }

        return $results;
    }

    private function listingQuery(
        RecordModule $type,
        PublicLocaleResolution $locale,
        PublishedRecordCriteria $criteria,
    ): ?QueryBuilder {
        $language = $locale->getLocale();
        $fields = $this->catalog->getFieldsByCode($type);

        $this->validateFieldFilters($fields, $criteria);
        $this->validateSearchFields($fields, $criteria);
        $this->validateRanges($fields, $criteria);

        $recordIds = $criteria->getRecordIds();
        if (!$type->enabled() || $language === null || $recordIds === []) {
            return null;
        }

        if ($criteria->getTag() !== null && !$type->tagsEnabled()) {
            return null;
        }

        $query = $this->publishedQuery($type, $language, $criteria->getTag());
        if ($recordIds !== null) {
            $query = $query->whereIn('a.id', $recordIds);
        }
        $query = $this->applyScalarFilters($query, $fields, $criteria);
        $query = $this->applyRelationFilters($query, $fields, $criteria, $language);

        if ($query === null) {
            return null;
        }

        $query = $this->applyRelationPresence($query, $fields, $criteria);
        $query = $this->applySearch($query, $fields, $criteria, $language);
        return $this->applyRanges($query, $fields, $criteria);
    }

    /**
     * Selects visible record identifiers without counting or hydrating records
     *
     * @return list<int>
     */
    public function selectIds(
        string $typeCode,
        PublicLocaleResolution $locale,
        PublishedRecordCriteria $criteria,
        ?int $limit = null,
    ): array {
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Record limit must be positive.');
        }

        if (!$this->catalog->isAvailable()) {
            return [];
        }

        $type = $this->catalog->getType($typeCode);
        $language = $locale->getLocale();
        $fields = $this->catalog->getFieldsByCode($type);

        $this->validateFieldFilters($fields, $criteria);
        $this->validateRanges($fields, $criteria);
        $direction = $this->sortDirection($criteria);
        $sortColumn = $this->resolveSortExpression($fields, $criteria->getSortBy());

        $recordIds = $criteria->getRecordIds();
        if (!$type->enabled() || $language === null || $recordIds === []) {
            return [];
        }

        $query = $this->publishedScope($type, $language)->select(['a.id']);
        if ($recordIds !== null) {
            $query = $query->whereIn('a.id', $recordIds);
        }
        $query = $this->applyScalarFilters($query, $fields, $criteria);
        $query = $this->applyRelationFilters($query, $fields, $criteria, $language);

        if ($query === null) {
            return [];
        }

        $query = $this->applyRelationPresence($query, $fields, $criteria);
        $query = $this->applyRanges($query, $fields, $criteria);

        $query = $this->applySorting($query, $criteria, $sortColumn, $direction);
        $query = $query->orderBy('a.id', 'DESC');

        if ($limit !== null) {
            $query = $query->limit($limit);
        }

        return array_map(
            static fn(array $row): int => (int) $row['id'],
            $query->getArray(),
        );
    }

    /**
     * Hydrates explicitly selected records of several Content Types in shared batches
     *
     * @param array<string,list<int>> $recordIdsByType
     * @return array<string,list<PublishedRecord>>
     */
    public function recordsForTypes(array $recordIdsByType, PublicLocaleResolution $locale): array
    {
        $result = array_fill_keys(array_keys($recordIdsByType), []);

        if (!$this->catalog->isAvailable()) {
            return $result;
        }

        $language = $locale->getLocale();

        if ($language === null) {
            return $result;
        }

        $types = [];
        $missingIdsByType = [];
        foreach ($recordIdsByType as $typeCode => $recordIds) {
            $type = $this->catalog->getType($typeCode);
            $types[$type->id()] = $type;

            if (!$type->enabled()) {
                continue;
            }

            foreach ($recordIds as $recordId) {
                if (!is_int($recordId) || $recordId < 1) {
                    throw new InvalidArgumentException('Record identifiers must be positive integers.');
                }

                if ($this->hydrator->getHydratedRecord($type->id(), $language, $recordId, $locale->getDefaultLocale()) === null) {
                    $missingIdsByType[$type->id()][] = $recordId;
                }
            }

            $missingIdsByType[$type->id()] = array_values(array_unique($missingIdsByType[$type->id()] ?? []));
        }

        $rowsByType = $this->publishedRowsForTypes($types, $missingIdsByType, $language);
        $this->hydrator->hydrateRowsForTypes($types, $rowsByType, $locale);

        foreach ($recordIdsByType as $typeCode => $recordIds) {
            $type = $this->catalog->getType($typeCode);
            foreach (array_values(array_unique($recordIds)) as $recordId) {
                $record = $this->hydrator->getHydratedRecord($type->id(), $language, $recordId, $locale->getDefaultLocale());

                if ($record !== null) {
                    $result[$typeCode][] = $record;
                }
            }
        }

        return $result;
    }

    /**
     * Returns the newest visible records of one type except the current record
     *
     * @return list<PublishedRecord>
     */
    public function others(
        string $typeCode,
        int $id,
        PublicLocaleResolution $locale,
        int $limit = 5,
        ?string $tag = null,
        ?PublishedRecordProjection $projection = null,
    ): array {
        if ($limit < 1) {
            throw new InvalidArgumentException('Record limit must be positive.');
        }

        if (!$this->catalog->isAvailable()) {
            return [];
        }

        $type = $this->catalog->getType($typeCode);
        $fields = $projection === null ? null : $this->hydrator->projectionFields($type, $projection);
        $language = $locale->getLocale();

        if (!$type->enabled() || $language === null || ($tag !== null && !$type->tagsEnabled())) {
            return [];
        }

        $query = $this->publishedQuery($type, $language, $tag)->where('a.id !=', $id);

        $query = $query->orderBy('t.published_at', 'DESC')
            ->orderBy('a.id', 'DESC')
            ->limit($limit);

        return $this->hydrateListing($query, $type, $locale, $fields, $projection?->includesThumbnail() ?? false);
    }

    /**
     * Reports whether a record is visible in any active content locale
     */
    public function isPublicInAnyLocale(string $typeCode, int $id): bool
    {
        if (!$this->catalog->isAvailable()) {
            return false;
        }

        $type = $this->catalog->getType($typeCode);

        return $type->enabled() && $this->publishedScope($type)
            ->where('a.id', $id)
            ->countAllResults() > 0;
    }

    /**
     * Yields visible record candidates with their canonical URL and last update time
     *
     * @return iterable<PublishedRecordSitemapEntry>
     */
    public function sitemapEntries(PublicLocaleResolution $locale): iterable
    {
        $language = $locale->getLocale();

        if ($language === null || !$this->catalog->isAvailable()) {
            return;
        }

        foreach ($this->catalog->getTypes() as $type) {
            if (!$type->enabled()) {
                continue;
            }

            $query = $this->publishedScope($type, $language)
                ->select(['route.path'])
                ->selectRaw('GREATEST(a.updated_at, t.updated_at, route.updated_at) AS last_modified_at')
                ->whereRaw('route.path IS NOT NULL');
            foreach ($query->cursor() as $row) {
                yield new PublishedRecordSitemapEntry(
                    $this->urls->build($locale, $language, (string) $row['path']),
                    new DateTimeImmutable((string) $row['last_modified_at']),
                    $type->typeCode(),
                );
            }
        }
    }

    /**
     * Returns lightweight published references with one scalar label field
     *
     * @param list<int>|null $ids Restrict references to these record identifiers
     * @return list<PublishedRecordReference>
     */
    public function references(
        string $typeCode,
        PublicLocaleResolution $locale,
        ?string $labelField = null,
        ?string $sortField = null,
        ?string $groupField = null,
        ?array $ids = null,
    ): array {
        if ($ids === [] || !$this->catalog->isAvailable()) {
            return [];
        }

        $type = $this->catalog->getType($typeCode);
        $language = $locale->getLocale();
        $fields = $this->catalog->getFieldsByCode($type);
        $field = $labelField === null ? null : ($fields[$labelField] ?? null);

        if ($labelField !== null && ($field === null || $this->fieldTypes->get($field->getKind())->storage() === null)) {
            throw new InvalidArgumentException('Unknown reference label field: ' . $labelField);
        }

        if (!$type->enabled() || $language === null) {
            return [];
        }

        $query = $this->publishedScope($type, $language)
            ->select(['a.id', 't.title'])
            ->selectRaw('route.path AS canonical_path');
        if ($field !== null) {
            $query = $query->selectRaw('(' . $this->records->scalarFieldExpression($field->toModelDefinition()) . ') AS reference_label');
        }
        if ($ids !== null) {
            $query = $query->whereIn('a.id', $ids);
        }

        $query = $this->applyReferenceGrouping($query, $fields, $groupField);
        $query = $this->applyReferenceSorting($query, $fields, $sortField);

        $rows = $query->getArray();

        $references = [];
        foreach ($rows as $row) {
            $title = (string) $row['title'];
            $label = trim((string) ($row['reference_label'] ?? ''));
            $path = $row['canonical_path'];

            $this->visibleIds[$type->id()][$language][(int) $row['id']] = true;
            $references[] = new PublishedRecordReference(
                id: (int) $row['id'],
                title: $title,
                label: $label !== '' ? $label : $title,
                publicUrl: $path === null ? null : $this->urls->build($locale, $language, (string) $path),
                group: isset($row['reference_group']) ? (string) $row['reference_group'] : null,
            );
        }

        return $references;
    }

    /**
     * Selects published referencing source identifiers in relation order, indexed by field
     *
     * @param list<int> $sourceTypeIds
     * @param list<int> $fieldIds
     * @return array<int,list<int>>
     */
    public function referencingSourceIds(
        array $sourceTypeIds,
        array $fieldIds,
        int $targetId,
        string $language,
    ): array {
        $rows = $this->database->table('cms_content_record_relation relation')
            ->select(['a.id', 'relation.field_id'])
            ->joinOn('cms_content_record a', 'a.id', '=', 'relation.source_record_id')
            ->joinOn('cms_content_record_translation t', 't.record_id', '=', 'a.id')
            ->joinOn('cms_content_type type', 'type.id', '=', 'a.type_id')
            ->joinOn('system_language language', 'language.code', '=', 't.locale')
            ->whereIn('a.type_id', array_values(array_unique($sourceTypeIds)))
            ->whereIn('relation.field_id', $fieldIds)
            ->where('relation.target_record_id', $targetId)
            ->where('a.deleted_at', null)
            ->where('type.enabled', 1)
            ->where('type.deleted_at', null)
            ->where('language.enabled', 1)
            ->where('t.publication_state', CmsPublicationState::Published->value)
            ->where('t.published_at !=', null)
            ->where('t.published_at <=', date('Y-m-d H:i:s'))
            ->whereRaw("TRIM(t.title) <> ''")
            ->where('t.locale', $language)
            ->orderBy('relation.sort_order')
            ->orderBy('relation.id')
            ->getArray();

        $sourceIdsByField = [];
        foreach ($rows as $row) {
            $sourceIdsByField[(int) $row['field_id']][] = (int) $row['id'];
        }

        return $sourceIdsByField;
    }

    /**
     * Returns visible identifiers while reusing already hydrated records
     *
     * @param list<int> $recordIds
     * @return list<int>
     */
    public function visibleRecordIds(RecordModule $type, array $recordIds, string $language): array
    {
        $visibleIds = [];
        $uncheckedIds = [];
        foreach ($recordIds as $recordId) {
            if (isset($this->visibleIds[$type->id()][$language][$recordId]) || $this->hydrator->hasHydratedRecord($type->id(), $language, $recordId)) {
                $visibleIds[] = $recordId;
            } else {
                $uncheckedIds[] = $recordId;
            }
        }

        if ($uncheckedIds !== []) {
            $visibleRows = $this->publishedScope($type, $language)
                ->select(['a.id'])
                ->whereIn('a.id', $uncheckedIds)
                ->getArray();
            array_push(
                $visibleIds,
                ...array_map(static fn(array $row): int => (int) $row['id'], $visibleRows),
            );
        }

        return $visibleIds;
    }

    /**
     * Returns visible records while reusing records already hydrated in this reader scope
     *
     * @param list<int> $ids
     * @return list<PublishedRecord>
     */
    public function publishedRecordsByIds(
        RecordModule $type,
        array $ids,
        PublicLocaleResolution $locale,
    ): array {
        $language = $locale->getLocale() ?? throw new \LogicException('Missing public locale.');
        $missingIds = array_values(array_filter(
            $ids,
            fn(int $id): bool => $this->hydrator->getHydratedRecord($type->id(), $language, $id, $locale->getDefaultLocale()) === null,
        ));

        if ($missingIds !== []) {
            $rows = $this->publishedQuery($type, $language)->whereIn('a.id', $missingIds)->getArray();
            $this->hydrator->hydrate($type, array_map(PublishedRecordBaseRow::fromRow(...), $rows), $locale);
        }

        $records = [];
        foreach ($ids as $id) {
            $record = $this->hydrator->getHydratedRecord($type->id(), $language, $id, $locale->getDefaultLocale());

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Adds the optional scalar group projection to lightweight references
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applyReferenceGrouping(QueryBuilder $query, array $fields, ?string $groupField): QueryBuilder
    {
        if ($groupField !== null) {
            $groupDefinition = $fields[$groupField] ?? null;

            if ($groupDefinition === null || $this->fieldTypes->get($groupDefinition->getKind())->storage() === null) {
                throw new InvalidArgumentException('Unknown reference group field: ' . $groupField);
            }

            $groupExpression = $this->records->scalarFieldExpression($groupDefinition->toModelDefinition());

            if ($this->fieldTypes->get($groupDefinition->getKind())->storage() === 'option') {
                $groupExpression = '(SELECT field_option.code FROM cms_content_field_option field_option'
                    . ' WHERE field_option.id = (' . $groupExpression . '))';
            }

            $query = $query->selectRaw('(' . $groupExpression . ') AS reference_group');
        }

        return $query;
    }

    /**
     * Orders lightweight references by the requested scalar field or publication time
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applyReferenceSorting(QueryBuilder $query, array $fields, ?string $sortField): QueryBuilder
    {
        if ($sortField !== null) {
            $sortDefinition = $fields[$sortField] ?? null;

            if ($sortDefinition === null || $this->fieldTypes->get($sortDefinition->getKind())->storage() === null) {
                throw new InvalidArgumentException('Unknown reference sort field: ' . $sortField);
            }

            $query = $query
                ->selectRaw('(' . $this->records->scalarFieldExpression($sortDefinition->toModelDefinition()) . ') AS reference_sort')
                ->orderBy('reference_sort', 'ASC')
                ->orderBy('a.id', 'ASC');
        } else {
            $query = $query
                ->orderBy('t.published_at', 'DESC')
                ->orderBy('a.id', 'DESC');
        }

        return $query;
    }

    /**
     * Applies relation filters while reusing known target visibility
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applyRelationFilters(
        QueryBuilder $query,
        array $fields,
        PublishedRecordCriteria $criteria,
        string $language,
    ): ?QueryBuilder {
        foreach ($criteria->getRelations() as $code => $targets) {
            $field = $fields[$code];
            $ids = $this->normalizeRelationIds($targets);
            $targetType = $this->catalog->findEnabledType((int) $field->getRelationTargetTypeId());

            if ($targetType === null || $ids === []) {
                return null;
            }

            $visibleIds = $this->visibleRecordIds($targetType, $ids, $language);

            if ($visibleIds === []) {
                return null;
            }

            $query = $this->records->filterByRelation($query, $field->getId(), $visibleIds);
        }

        return $query;
    }

    /**
     * Applies the requested presence or absence of stored relation links
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applyRelationPresence(
        QueryBuilder $query,
        array $fields,
        PublishedRecordCriteria $criteria,
    ): QueryBuilder {
        foreach ($criteria->getRelationPresence() as $code => $present) {
            $query = $this->records->filterByRelationPresence($query, $fields[$code]->getId(), $present);
        }

        return $query;
    }

    /**
     * @param list<PublishedRecordFieldDefinition>|null $fields
     * @return list<PublishedRecord>
     */
    private function hydrateListing(
        QueryBuilder $query,
        RecordModule $type,
        PublicLocaleResolution $locale,
        ?array $fields,
        bool $includeThumbnail,
    ): array {
        $items = [];
        foreach (array_chunk($query->getArray(), self::HYDRATION_BATCH_SIZE) as $batch) {
            $rows = array_map(PublishedRecordBaseRow::fromRow(...), $batch);
            $records = $fields === null
                ? $this->hydrator->hydrate($type, $rows, $locale)
                : $this->hydrator->project($type, $rows, $locale, $fields, $includeThumbnail);
            if ($fields !== null) {
                foreach ($records as $record) {
                    $this->visibleIds[$type->id()][$record->getLocale()][$record->getId()] = true;
                }
            }
            array_push($items, ...$records);
        }

        return $items;
    }

    /**
     * Normalizes one or several relation targets without changing their order
     *
     * @param int|list<int> $targets
     * @return list<int>
     */
    private function normalizeRelationIds(int|array $targets): array
    {
        $ids = is_int($targets) ? [$targets] : $targets;
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('Relation targets must be positive record IDs.');
            }
        }

        return $ids;
    }

    /**
     * Applies validated scalar filters in their requested order
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applyScalarFilters(
        QueryBuilder $query,
        array $fields,
        PublishedRecordCriteria $criteria,
    ): QueryBuilder {
        foreach ($criteria->getFilters() as $code => $value) {
            $query = $this->records->filterByScalar($query, $fields[$code]->toModelDefinition(), $value);
        }

        return $query;
    }

    /**
     * Resolves a system sort key or a supported dynamic field expression
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function resolveSortExpression(array $fields, ?string $sortBy): string
    {
        return match ($sortBy) {
            null, 'publishedAt' => 't.published_at',
            'title' => 't.title',
            default => $this->sortFieldExpression($fields, $sortBy),
        };
    }

    /**
     * Rejects unknown scalar and relation filter fields
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function validateFieldFilters(array $fields, PublishedRecordCriteria $criteria): void
    {
        foreach ($criteria->getFilters() as $code => $value) {
            $field = $fields[$code] ?? null;

            if ($field === null || $this->fieldTypes->get($field->getKind())->storage() === null) {
                throw new InvalidArgumentException('Unknown scalar field filter: ' . $code);
            }
        }

        foreach ($criteria->getRelations() as $code => $targets) {
            if (($fields[$code] ?? null)?->getKind() !== 'relation') {
                throw new InvalidArgumentException('Unknown relation field: ' . $code);
            }
        }

        foreach ($criteria->getRelationPresence() as $code => $present) {
            if (($fields[$code] ?? null)?->getKind() !== 'relation' || !is_bool($present)) {
                throw new InvalidArgumentException('Unknown relation presence filter: ' . $code);
            }
        }
    }

    /**
     * Validates range field identities and bound names before publication checks
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function validateRanges(array $fields, PublishedRecordCriteria $criteria): void
    {
        foreach ($criteria->getRanges() as $code => $bounds) {
            if ($code !== 'publishedAt' && (
                !isset($fields[$code])
                || $this->fieldTypes->get($fields[$code]->getKind())->storage() === null
            )) {
                throw new InvalidArgumentException('Unknown range field: ' . $code);
            }

            foreach ($bounds as $bound) {
                if (!in_array($bound->getName(), ['from', 'to'], true)) {
                    throw new InvalidArgumentException('Range accepts only from and to bounds.');
                }
            }
        }
    }

    /**
     * Normalizes and validates the requested SQL sort direction
     */
    private function sortDirection(PublishedRecordCriteria $criteria): string
    {
        $direction = strtoupper($criteria->getSortDirection());

        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('Sort direction must be asc or desc.');
        }

        return $direction;
    }

    /**
     * Restricts search to supported scalar and relation fields
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function validateSearchFields(array $fields, PublishedRecordCriteria $criteria): void
    {
        foreach ($criteria->getSearchFields() as $code) {
            if (
                !isset($fields[$code])
                || !in_array($fields[$code]->getKind(), ['text', 'textarea', 'richtext', 'integer', 'decimal'], true)
            ) {
                throw new InvalidArgumentException('Unknown search field: ' . $code);
            }
        }

        foreach ($criteria->getSearchRelations() as $code) {
            if (($fields[$code] ?? null)?->getKind() !== 'relation') {
                throw new InvalidArgumentException('Unknown relation search field: ' . $code);
            }
        }
    }

    /**
     * Combines title, field and visible relation target matches
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applySearch(
        QueryBuilder $query,
        array $fields,
        PublishedRecordCriteria $criteria,
        string $language,
    ): QueryBuilder {
        $term = trim($criteria->getSearch() ?? '');

        if ($term === '') {
            return $query;
        }

        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
        $expressions = ['t.title LIKE ? ESCAPE \'!\''];
        $bindings = [$pattern];

        foreach ($criteria->getSearchFields() as $code) {
            $expression = '(' . $this->records->scalarFieldExpression($fields[$code]->toModelDefinition()) . ')';

            if (in_array($fields[$code]->getKind(), ['integer', 'decimal'], true)) {
                $expression = 'CAST(' . $expression . ' AS CHAR)';
            }

            $expressions[] = $expression . ' LIKE ? ESCAPE \'!\'';
            $bindings[] = $pattern;
        }

        foreach (array_unique($criteria->getSearchRelations()) as $code) {
            $field = $fields[$code];
            $targetType = $this->catalog->findEnabledType((int) $field->getRelationTargetTypeId());
            if ($targetType === null) {
                continue;
            }

            $targets = $this->publishedScope($targetType, $language)
                ->select(['a.id'])
                ->whereRaw("t.title LIKE ? ESCAPE '!'", [$pattern]);
            $sources = $this->database->table('cms_content_record_relation')
                ->distinct()
                ->select(['source_record_id'])
                ->where('field_id', $field->getId())
                ->whereInSubquery('target_record_id', $targets);

            // One row per source even when several related titles match
            $alias = 'matched_relation_' . $field->getId();
            $query = $query->joinSubqueryOn($sources, $alias, $alias . '.source_record_id', '=', 'a.id', 'LEFT');
            $expressions[] = $alias . '.source_record_id IS NOT NULL';
        }

        return $query->whereRaw('(' . implode(' OR ', $expressions) . ')', $bindings);
    }

    /**
     * Adds inclusive scalar and publication bounds in requested order
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function applyRanges(QueryBuilder $query, array $fields, PublishedRecordCriteria $criteria): QueryBuilder
    {
        foreach ($criteria->getRanges() as $code => $bounds) {
            $query = $code === 'publishedAt'
                ? $this->publicationRange($query, $bounds)
                : $this->records->filterByRange($query, $fields[$code]->toModelDefinition(), $this->modelRangeBounds($bounds));
        }

        return $query;
    }

    /**
     * Adds the requested sort expression and related-title tie-break
     */
    private function applySorting(
        QueryBuilder $query,
        PublishedRecordCriteria $criteria,
        string $sortColumn,
        string $direction,
    ): QueryBuilder {
        if ($criteria->getSortBy() !== null && !in_array($criteria->getSortBy(), ['publishedAt', 'title'], true)) {
            $query = $query->selectRaw($sortColumn . ' AS sort_value');
            $sortColumn = 'sort_value';
        }

        $query = $query->orderBy($sortColumn, $direction);

        if ($criteria->getSortBy() !== null && str_ends_with($criteria->getSortBy(), '.title')) {
            $query = $query->orderBy('t.title', $direction);
        }

        return $query;
    }

    /**
     * Accepts stored scalar fields and the first related title as sort keys
     *
     * @param array<string,PublishedRecordFieldDefinition> $fields
     */
    private function sortFieldExpression(array $fields, string $code): string
    {
        if (str_ends_with($code, '.title')) {
            $relationCode = substr($code, 0, -strlen('.title'));
            $relation = $fields[$relationCode] ?? null;

            if ($relation !== null && $relation->getKind() === 'relation') {
                return '(SELECT related_title.title FROM cms_content_record_relation related_link'
                    . ' JOIN cms_content_record_translation related_title ON related_title.record_id = related_link.target_record_id'
                    . ' AND related_title.locale = t.locale'
                    . ' WHERE related_link.source_record_id = a.id AND related_link.field_id = ' . $relation->getId()
                    . ' ORDER BY related_link.sort_order, related_link.id LIMIT 1)';
            }
        }

        $field = $fields[$code] ?? null;

        if (
            $field === null
            || !in_array($field->getKind(), ['text', 'integer', 'decimal', 'date', 'datetime', 'option'], true)
        ) {
            throw new InvalidArgumentException('Unsupported sort field: ' . $code);
        }

        return '(' . $this->records->scalarFieldExpression($field->toModelDefinition()) . ')';
    }

    /**
     * Adapts ordered typed bounds only at the unchanged RecordModel query boundary
     *
     * @param list<PublishedRecordRangeBound> $bounds
     * @return array{from?:string,to?:string}
     */
    private function modelRangeBounds(array $bounds): array
    {
        $result = [];
        foreach ($bounds as $bound) {
            $result[$bound->getName()] = $bound->getValue();
        }

        return $result;
    }

    /**
     * Applies inclusive publication time bounds to the visible translation
     *
     * @param list<PublishedRecordRangeBound> $bounds
     */
    private function publicationRange(QueryBuilder $query, array $bounds): QueryBuilder
    {
        foreach ($bounds as $bound) {
            $value = $bound->getValue();

            if (preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}(?:T[0-9]{2}:[0-9]{2})?$/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid publication time bound.');
            }

            $format = strlen($value) === 10 ? 'Y-m-d' : 'Y-m-d\TH:i';
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);

            if ($date === false || $date->format($format) !== $value) {
                throw new InvalidArgumentException('Invalid publication time bound.');
            }

            $normalized = str_replace('T', ' ', $value);

            if (strlen($value) === 10) {
                $normalized .= $bound->getName() === 'from' ? ' 00:00:00' : ' 23:59:59';
            } else {
                $normalized .= ':00';
            }

            $query = $query->where('t.published_at ' . ($bound->getName() === 'from' ? '>=' : '<='), $normalized);
        }

        return $query;
    }

    /**
     * Restricts the query to currently published and visible translations
     */
    private function publishedQuery(RecordModule $type, string $locale, ?string $tag = null): QueryBuilder
    {
        $displayColumns = [
            'a.recommended',
            'a.show_author',
            'a.sharing_enabled',
            'a.show_published_at',
            'a.show_thumbnail',
            'a.show_reading_time',
            'a.show_tags',
        ];
        $query = $this->publishedScope($type, $locale)
            ->select([
                'a.id',
                'a.author_name',
                ...$displayColumns,
                't.title',
                't.page_title',
                't.meta_description',
                't.keywords',
                't.published_at',
            ])
            ->selectRaw('t.id AS translation_id, t.updated_at AS translation_updated_at, route.path AS canonical_path');

        return $tag === null ? $query : $query->whereRaw(
            'EXISTS (SELECT 1 FROM cms_content_record_translation_tag tag WHERE tag.translation_id = t.id AND tag.name = ?)',
            [$tag],
        );
    }

    /**
     * Applies the publication, language, type and canonical route joins shared by public queries
     */
    private function publishedScope(RecordModule $type, ?string $locale = null): QueryBuilder
    {
        $query = $this->database->table('cms_content_record a')
            ->joinOn('cms_content_record_translation t', 't.record_id', '=', 'a.id')
            ->joinOn('cms_content_type type', 'type.id', '=', 'a.type_id')
            ->joinOn('system_language language', 'language.code', '=', 't.locale')
            ->joinRaw(
                'cms_route route',
                'route.entity_id = a.id AND route.module_code = ? AND route.locale = t.locale AND route.deleted_at IS NULL AND route.path <> ?',
                [$type->code(), ''],
                'LEFT',
            )
            ->where('a.type_id', $type->id())
            ->where('a.deleted_at', null)
            ->where('type.enabled', 1)
            ->where('type.deleted_at', null)
            ->where('language.enabled', 1)
            ->where('t.publication_state', CmsPublicationState::Published->value)
            ->where('t.published_at !=', null)
            ->where('t.published_at <=', date('Y-m-d H:i:s'))
            ->whereRaw("TRIM(t.title) <> ''");

        return $locale === null ? $query : $query->where('t.locale', $locale);
    }

    /**
     * Loads visible base rows and canonical routes for several Content Types
     *
     * @param array<int,RecordModule> $types
     * @param array<int,list<int>> $recordIdsByType
     * @return array<int,list<PublishedRecordBaseRow>>
     */
    private function publishedRowsForTypes(array $types, array $recordIdsByType, string $language): array
    {
        $recordIds = [];
        $requestedTypeIds = [];
        foreach ($recordIdsByType as $typeId => $typeRecordIds) {
            foreach ($typeRecordIds as $recordId) {
                $recordIds[] = $recordId;
                $requestedTypeIds[$recordId] = $typeId;
            }
        }

        if ($recordIds === []) {
            return [];
        }

        $displayColumns = [
            'a.recommended',
            'a.show_author',
            'a.sharing_enabled',
            'a.show_published_at',
            'a.show_thumbnail',
            'a.show_reading_time',
            'a.show_tags',
        ];
        $rows = $this->database->table('cms_content_record a')
            ->select([
                'a.id',
                'a.type_id',
                'a.author_name',
                ...$displayColumns,
                't.title',
                't.page_title',
                't.meta_description',
                't.keywords',
                't.published_at',
            ])
            ->selectRaw('t.id AS translation_id, t.updated_at AS translation_updated_at')
            ->joinOn('cms_content_record_translation t', 't.record_id', '=', 'a.id')
            ->joinOn('cms_content_type type', 'type.id', '=', 'a.type_id')
            ->joinOn('system_language language', 'language.code', '=', 't.locale')
            ->whereIn('a.id', array_values(array_unique($recordIds)))
            ->whereIn('a.type_id', array_keys($recordIdsByType))
            ->where('a.deleted_at', null)
            ->where('type.enabled', 1)
            ->where('type.deleted_at', null)
            ->where('language.enabled', 1)
            ->where('t.publication_state', CmsPublicationState::Published->value)
            ->where('t.published_at !=', null)
            ->where('t.published_at <=', date('Y-m-d H:i:s'))
            ->whereRaw("TRIM(t.title) <> ''")
            ->where('t.locale', $language)
            ->getArray();

        if ($rows === []) {
            return [];
        }

        $routes = [];
        $moduleCodes = array_values(array_map(
            static fn(RecordModule $type): string => $type->code(),
            $types,
        ));
        $routeRows = $this->database->table('cms_route')
            ->select(['module_code', 'entity_id', 'path'])
            ->where('locale', $language)
            ->whereIn('module_code', $moduleCodes)
            ->whereIn('entity_id', array_values(array_unique($recordIds)))
            ->where('deleted_at', null)
            ->where('path !=', '')
            ->getArray();
        foreach ($routeRows as $route) {
            $routes[(string) $route['module_code']][(int) $route['entity_id']] = (string) $route['path'];
        }

        $rowsByType = [];
        foreach ($rows as $row) {
            $recordId = (int) $row['id'];
            $typeId = (int) $row['type_id'];
            $type = $types[$typeId] ?? null;

            if ($type === null || ($requestedTypeIds[$recordId] ?? null) !== $typeId) {
                continue;
            }

            $row['canonical_path'] = $routes[$type->code()][$recordId] ?? null;
            $rowsByType[$typeId][] = PublishedRecordBaseRow::fromRow($row);
        }

        return $rowsByType;
    }
}
