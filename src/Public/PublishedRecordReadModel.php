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

use Lemonade\Admin\File\FileReadModel;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordCatalog;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordCriteria;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordHydrator;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordRangeBound;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordRelationRequest;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordRelations;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordSelector;
use Lemonade\Cms\Routing\Cms\PublicCmsUrlBuilder;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Cms\Routing\Module\PublicModuleStateResolverInterface;
use Lemonade\Framework\Database\Database;

/**
 * Provides publication-scoped read access to dynamic Content Types
 */
final readonly class PublishedRecordReadModel
{
    private PublishedRecordSelector $selector;

    private PublishedRecordRelations $relations;

    /**
     * Preserves reader construction while sharing catalog and hydrated records across read operations
     */
    public function __construct(
        Database $database,
        RecordModel $records,
        DefinitionModel $definitions,
        FieldTypeRegistry $fieldTypes,
        FileReadModel $files,
        PublicCmsUrlBuilder $urls,
        PublicModuleStateResolverInterface $modules,
    ) {
        $catalog = new PublishedRecordCatalog($records, $definitions, $modules);
        $hydrator = new PublishedRecordHydrator(
            database: $database,
            records: $records,
            fieldTypes: $fieldTypes,
            files: $files,
            urls: $urls,
            catalog: $catalog,
        );

        $this->selector = new PublishedRecordSelector(
            database: $database,
            records: $records,
            fieldTypes: $fieldTypes,
            urls: $urls,
            catalog: $catalog,
            hydrator: $hydrator,
        );

        $this->relations = new PublishedRecordRelations(
            records: $records,
            catalog: $catalog,
            selector: $this->selector,
        );
    }

    /**
     * Returns one visible record or null when the record is unavailable
     */
    public function record(string $typeCode, int $id, PublicLocaleResolution $locale): ?PublishedRecord
    {
        return $this->selector->record($typeCode, $id, $locale);
    }

    /**
     * Returns a page of visible records filtered by field codes
     *
     * @param array<string,string> $filters Scalar field codes and values
     * @param array<string,int|list<int>> $relations Relation field codes and target record IDs
     * @param array<string,bool> $relationPresence Relation fields that must contain or lack a target
     * @param list<string> $searchFields Text field codes searched together with the title
     * @param list<string> $searchRelations Relation field codes whose visible target titles are searched
     * @param array<string,array{from?:string,to?:string}> $ranges Numeric, date or publication time bounds
     */
    public function collection(
        string $typeCode,
        PublicLocaleResolution $locale,
        array $filters = [],
        array $relations = [],
        int $page = 1,
        int $perPage = 25,
        ?string $tag = null,
        ?string $search = null,
        array $searchFields = [],
        array $searchRelations = [],
        array $ranges = [],
        ?string $sortBy = null,
        string $sortDirection = 'desc',
        array $relationPresence = [],
    ): PublishedRecordCollection {
        return $this->selector->collection(
            typeCode: $typeCode,
            locale: $locale,
            criteria: new PublishedRecordCriteria(
                filters: $filters,
                relations: $relations,
                relationPresence: $relationPresence,
                search: $search,
                searchFields: $searchFields,
                searchRelations: $searchRelations,
                ranges: PublishedRecordRangeBound::fromRanges($ranges),
                sortBy: $sortBy,
                sortDirection: $sortDirection,
                page: $page,
                perPage: $perPage,
                tag: $tag,
            ),
        );
    }

    /**
     * Selects visible record identifiers without counting or hydrating records
     *
     * @param array<string,string> $filters Scalar field codes and values
     * @param array<string,int|list<int>> $relations Relation field codes and target record IDs
     * @param array<string,bool> $relationPresence Relation fields that must contain or lack a target
     * @param array<string,array{from?:string,to?:string}> $ranges Numeric, date or publication time bounds
     * @return list<int>
     */
    public function selectIds(
        string $typeCode,
        PublicLocaleResolution $locale,
        array $filters = [],
        array $relations = [],
        array $relationPresence = [],
        array $ranges = [],
        ?string $sortBy = null,
        string $sortDirection = 'desc',
        ?int $limit = null,
    ): array {
        return $this->selector->selectIds(
            typeCode: $typeCode,
            locale: $locale,
            criteria: new PublishedRecordCriteria(
                filters: $filters,
                relations: $relations,
                relationPresence: $relationPresence,
                ranges: PublishedRecordRangeBound::fromRanges($ranges),
                sortBy: $sortBy,
                sortDirection: $sortDirection,
            ),
            limit: $limit,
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
        return $this->selector->recordsForTypes($recordIdsByType, $locale);
    }

    /**
     * Selects visible source identifiers of several types that reference one target
     *
     * @param array<string,string> $relationFieldsByType
     * @return array<string,list<int>>
     */
    public function referencingIdsForTypes(
        array $relationFieldsByType,
        int $targetId,
        PublicLocaleResolution $locale,
    ): array {
        return $this->relations->referencingIdsForTypes($relationFieldsByType, $targetId, $locale);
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
    ): array {
        return $this->selector->others($typeCode, $id, $locale, $limit, $tag);
    }

    /**
     * Reports whether a record is visible in any active content locale
     */
    public function isPublicInAnyLocale(string $typeCode, int $id): bool
    {
        return $this->selector->isPublicInAnyLocale($typeCode, $id);
    }

    /**
     * Returns visible targets of one source relation in stored order
     *
     * @return list<PublishedRecord>
     */
    public function related(
        string $sourceTypeCode,
        int $sourceId,
        string $fieldCode,
        PublicLocaleResolution $locale,
    ): array {
        return $this->relations->related($sourceTypeCode, $sourceId, $fieldCode, $locale);
    }

    /**
     * Returns visible targets for every requested source identifier
     *
     * @param list<int> $sourceIds
     * @return array<int,list<PublishedRecord>>
     */
    public function relatedForRecords(
        string $sourceTypeCode,
        array $sourceIds,
        string $fieldCode,
        PublicLocaleResolution $locale,
    ): array {
        return $this->relations->relatedForRecords($sourceTypeCode, $sourceIds, $fieldCode, $locale);
    }

    /**
     * Returns visible target identifiers without hydrating target records
     *
     * @param list<int> $sourceIds
     * @return array<int,list<int>>
     */
    public function relatedIdsForRecords(
        string $sourceTypeCode,
        array $sourceIds,
        string $fieldCode,
        PublicLocaleResolution $locale,
    ): array {
        return $this->relations->relatedIdsForRecords($sourceTypeCode, $sourceIds, $fieldCode, $locale);
    }

    /**
     * Returns visible relation target identifiers for several fields in one relation query
     *
     * @param list<int> $sourceIds
     * @param list<string> $fieldCodes
     * @return array<string,array<int,list<int>>>
     */
    public function relatedFieldIdsForRecords(
        string $sourceTypeCode,
        array $sourceIds,
        array $fieldCodes,
        PublicLocaleResolution $locale,
    ): array {
        return $this->relations->relatedFieldIdsForRecords($sourceTypeCode, $sourceIds, $fieldCodes, $locale);
    }

    /**
     * Returns visible relation target identifiers for several Content Types in shared batches
     *
     * @param array<string,array{recordIds:list<int>,fieldCodes:list<string>}> $recordSets
     * @return array<string,array<string,array<int,list<int>>>>
     */
    public function relatedFieldIdsForRecordSets(
        array $recordSets,
        PublicLocaleResolution $locale,
    ): array {
        $requests = [];
        foreach ($recordSets as $typeCode => $recordSet) {
            $requests[] = new PublishedRecordRelationRequest(
                $typeCode,
                $recordSet['recordIds'],
                $recordSet['fieldCodes'],
            );
        }

        return $this->relations->relatedFieldIdsForRecordSets($requests, $locale);
    }

    /**
     * Returns visible relation targets grouped by field and source identifier
     *
     * @param list<int> $sourceIds
     * @param list<string> $fieldCodes
     * @return array<string,array<int,list<PublishedRecord>>>
     */
    public function relatedFieldsForRecords(
        string $sourceTypeCode,
        array $sourceIds,
        array $fieldCodes,
        PublicLocaleResolution $locale,
    ): array {
        return $this->relations->relatedFieldsForRecords($sourceTypeCode, $sourceIds, $fieldCodes, $locale);
    }

    /**
     * Returns a page of published sources that reference one target
     */
    public function referencing(
        string $sourceTypeCode,
        string $fieldCode,
        int $targetId,
        PublicLocaleResolution $locale,
        int $page = 1,
        int $perPage = 25,
    ): PublishedRecordCollection {
        return $this->relations->referencing($sourceTypeCode, $fieldCode, $targetId, $locale, $page, $perPage);
    }

    /**
     * Yields visible record candidates with their canonical URL and last update time
     *
     * @return iterable<PublishedRecordSitemapEntry>
     */
    public function sitemapEntries(PublicLocaleResolution $locale): iterable
    {
        yield from $this->selector->sitemapEntries($locale);
    }

    /**
     * Returns lightweight published references with one scalar label field
     *
     * @return list<PublishedRecordReference>
     */
    public function references(
        string $typeCode,
        PublicLocaleResolution $locale,
        string $labelField,
        ?string $sortField = null,
        ?string $groupField = null,
    ): array {
        return $this->selector->references($typeCode, $locale, $labelField, $sortField, $groupField);
    }
}
