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
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecord;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordCollection;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;

/**
 * Reads published relation targets and referencing sources in stored order
 *
 * @internal
 */
final readonly class PublishedRecordRelations
{
    /**
     * Shares the publication selector for source and target visibility
     */
    public function __construct(
        private RecordModel $records,
        private PublishedRecordCatalog $catalog,
        private PublishedRecordSelector $selector,
    ) {}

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
        return $this->relatedForRecords($sourceTypeCode, [$sourceId], $fieldCode, $locale)[$sourceId] ?? [];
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
        return $this->relatedFieldsForRecords(
            $sourceTypeCode,
            $sourceIds,
            [$fieldCode],
            $locale,
        )[$fieldCode];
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
        return $this->relatedFieldIdsForRecords(
            $sourceTypeCode,
            $sourceIds,
            [$fieldCode],
            $locale,
        )[$fieldCode];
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
        return $this->relatedFieldIdsForRecordSets([
            new PublishedRecordRelationRequest($sourceTypeCode, $sourceIds, $fieldCodes),
        ], $locale)[$sourceTypeCode];
    }

    /**
     * Returns visible relation target identifiers for several Content Types in shared batches
     *
     * @param list<PublishedRecordRelationRequest> $requests
     * @return array<string,array<string,array<int,list<int>>>>
     */
    public function relatedFieldIdsForRecordSets(
        array $requests,
        PublicLocaleResolution $locale,
    ): array {
        $result = $this->emptyRelatedIds($requests);

        if (!$this->catalog->isAvailable()) {
            return $result;
        }

        $language = $locale->getLocale();

        if ($language === null) {
            return $result;
        }

        $relationDefinitions = [];
        $visibleSourceIds = [];
        foreach ($requests as $request) {
            $typeCode = $request->getTypeCode();
            $sourceType = $this->catalog->getType($typeCode);

            if (!$sourceType->enabled() || $request->getRecordIds() === []) {
                continue;
            }

            array_push(
                $visibleSourceIds,
                ...$this->selector->visibleRecordIds($sourceType, $request->getRecordIds(), $language),
            );

            foreach ($request->getFieldCodes() as $fieldCode) {
                $field = $this->catalog->getRelationDefinition($sourceType, $fieldCode);
                $relationDefinitions[$field->getFieldId()] = $field;
            }
        }

        if ($visibleSourceIds === [] || $relationDefinitions === []) {
            return $result;
        }

        $links = $this->loadRelationLinks(
            array_values(array_unique($visibleSourceIds)),
            array_keys($relationDefinitions),
            $language,
        );

        $visibleTargets = $this->visibleTargetIdsByType($links, $relationDefinitions, $language);

        return $this->mapVisibleLinks($result, $links, $relationDefinitions, $visibleTargets);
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
        $result = [];
        foreach ($fieldCodes as $fieldCode) {
            $result[$fieldCode] = array_fill_keys($sourceIds, []);
        }

        if (!$this->catalog->isAvailable()) {
            return $result;
        }

        $sourceType = $this->catalog->getType($sourceTypeCode);
        $relationDefinitions = [];
        foreach ($fieldCodes as $fieldCode) {
            $field = $this->catalog->getRelationDefinition($sourceType, $fieldCode);
            $relationDefinitions[$field->getFieldId()] = $field;
        }

        $language = $locale->getLocale();

        if (!$sourceType->enabled() || $language === null || $sourceIds === [] || $relationDefinitions === []) {
            return $result;
        }

        $visibleSourceIds = $this->selector->visibleRecordIds($sourceType, $sourceIds, $language);

        if ($visibleSourceIds === []) {
            return $result;
        }

        $links = $this->loadRelationLinks($visibleSourceIds, array_keys($relationDefinitions), $language);

        if ($links === []) {
            return $result;
        }

        return $this->hydrateRelatedFields($result, $relationDefinitions, $links, $locale);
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
        return $this->selector->collection(
            $sourceTypeCode,
            $locale,
            new PublishedRecordCriteria(relations: [$fieldCode => $targetId], page: $page, perPage: $perPage),
        );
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
        if ($targetId < 1) {
            throw new InvalidArgumentException('Relation target must be a positive record ID.');
        }

        $result = array_fill_keys(array_keys($relationFieldsByType), []);

        if (!$this->catalog->isAvailable()) {
            return $result;
        }

        $language = $locale->getLocale();

        if ($language === null) {
            return $result;
        }

        $candidates = [];
        $targetTypes = [];
        foreach ($relationFieldsByType as $typeCode => $fieldCode) {
            $sourceType = $this->catalog->getType($typeCode);
            $field = $this->catalog->getRelationDefinition($sourceType, $fieldCode);
            $targetType = $this->catalog->findEnabledType($field->getTargetTypeId());

            if (!$sourceType->enabled() || $targetType === null) {
                continue;
            }

            $candidates[] = [
                'sourceTypeCode' => $typeCode,
                'sourceTypeId' => $sourceType->id(),
                'fieldId' => $field->getFieldId(),
                'targetTypeId' => $targetType->id(),
            ];
            $targetTypes[$targetType->id()] = $targetType;
        }

        $visibleTargetTypes = [];
        foreach ($targetTypes as $targetTypeId => $targetType) {
            if ($this->selector->visibleRecordIds(
                type: $targetType,
                recordIds: [$targetId],
                language: $language,
            ) !== []) {
                $visibleTargetTypes[$targetTypeId] = true;
            }
        }

        $sourceTypeCodesByFieldId = [];
        $sourceTypeIds = [];
        foreach ($candidates as $candidate) {
            if (!isset($visibleTargetTypes[$candidate['targetTypeId']])) {
                continue;
            }
            $sourceTypeCodesByFieldId[$candidate['fieldId']] = $candidate['sourceTypeCode'];
            $sourceTypeIds[$candidate['sourceTypeId']] = true;
        }
        if ($sourceTypeCodesByFieldId === []) {
            return $result;
        }

        $sourceIdsByField = $this->selector->referencingSourceIds(
            sourceTypeIds: array_map(intval(...), array_keys($sourceTypeIds)),
            fieldIds: array_map(intval(...), array_keys($sourceTypeCodesByFieldId)),
            targetId: $targetId,
            language: $language,
        );
        foreach ($sourceIdsByField as $fieldId => $sourceIds) {
            $typeCode = $sourceTypeCodesByFieldId[$fieldId] ?? null;

            if ($typeCode !== null) {
                array_push($result[$typeCode], ...$sourceIds);
            }
        }

        return $result;
    }

    /**
     * Loads stored links and converts them at the RecordModel boundary
     *
     * @param list<int> $sourceIds
     * @param list<int> $fieldIds
     * @return list<PublishedRecordRelationLink>
     */
    private function loadRelationLinks(array $sourceIds, array $fieldIds, string $language): array
    {
        return array_map(
            PublishedRecordRelationLink::fromRow(...),
            $this->records->relationRowsForSources($sourceIds, $fieldIds, $language),
        );
    }

    /**
     * Hydrates visible targets in shared type batches and preserves source and link order
     *
     * @param array<string,array<int,list<PublishedRecord>>> $result
     * @param array<int,PublishedRecordRelationDefinition> $relationDefinitions
     * @param list<PublishedRecordRelationLink> $links
     * @return array<string,array<int,list<PublishedRecord>>>
     */
    private function hydrateRelatedFields(
        array $result,
        array $relationDefinitions,
        array $links,
        PublicLocaleResolution $locale,
    ): array {
        $targetTypes = [];
        $resolvedTargetTypeIds = [];
        foreach ($relationDefinitions as $field) {
            $targetTypeId = $field->getTargetTypeId();
            if (isset($resolvedTargetTypeIds[$targetTypeId])) {
                continue;
            }
            $resolvedTargetTypeIds[$targetTypeId] = true;
            $targetType = $this->catalog->findEnabledType($targetTypeId);
            if ($targetType !== null) {
                $targetTypes[$targetType->id()] = $targetType;
            }
        }

        $targetIdsByType = [];
        foreach ($links as $link) {
            $field = $relationDefinitions[$link->getFieldId()] ?? null;
            if ($field !== null && isset($targetTypes[$field->getTargetTypeId()])) {
                $targetType = $targetTypes[$field->getTargetTypeId()];
                $targetIdsByType[$targetType->typeCode()][$link->getTargetId()] = true;
            }
        }

        $requestedIdsByType = [];
        foreach ($targetIdsByType as $typeCode => $targetIds) {
            $requestedIdsByType[$typeCode] = array_map(intval(...), array_keys($targetIds));
        }
        $recordsByType = $this->selector->recordsForTypes(
            recordIdsByType: $requestedIdsByType,
            locale: $locale,
        );
        $targetsByType = [];
        foreach ($targetTypes as $targetTypeId => $targetType) {
            foreach ($recordsByType[$targetType->typeCode()] ?? [] as $target) {
                $targetsByType[$targetTypeId][$target->getId()] = $target;
            }
        }

        foreach ($links as $link) {
            $field = $relationDefinitions[$link->getFieldId()] ?? null;
            if ($field === null) {
                continue;
            }
            $target = $targetsByType[$field->getTargetTypeId()][$link->getTargetId()] ?? null;
            if ($target !== null) {
                $result[$field->getFieldCode()][$link->getSourceId()][] = $target;
            }
        }

        return $result;
    }

    /**
     * Preserves an empty result for every requested type, relation field and source
     *
     * @param list<PublishedRecordRelationRequest> $requests
     * @return array<string,array<string,array<int,list<int>>>>
     */
    private function emptyRelatedIds(array $requests): array
    {
        $result = [];
        foreach ($requests as $request) {
            $typeCode = $request->getTypeCode();
            foreach ($request->getFieldCodes() as $fieldCode) {
                $result[$typeCode][$fieldCode] = array_fill_keys($request->getRecordIds(), []);
            }
        }

        return $result;
    }

    /**
     * Resolves visible targets once per target type for the loaded relation links
     *
     * @param list<PublishedRecordRelationLink> $links
     * @param array<int,PublishedRecordRelationDefinition> $relationDefinitions
     * @return array<int,array<int,true>>
     */
    private function visibleTargetIdsByType(
        array $links,
        array $relationDefinitions,
        string $language,
    ): array {
        $targetIdsByType = [];
        foreach ($links as $link) {
            $field = $relationDefinitions[$link->getFieldId()] ?? null;

            if ($field !== null) {
                $targetIdsByType[$field->getTargetTypeId()][] = $link->getTargetId();
            }
        }

        $visibleTargets = [];
        foreach ($targetIdsByType as $targetTypeId => $targetIds) {
            $targetType = $this->catalog->findEnabledType($targetTypeId);

            if ($targetType === null) {
                continue;
            }

            $visibleTargets[$targetTypeId] = array_fill_keys(
                $this->selector->visibleRecordIds($targetType, array_values(array_unique($targetIds)), $language),
                true,
            );
        }

        return $visibleTargets;
    }

    /**
     * Appends visible links to the requested result in stored relation order
     *
     * @param array<string,array<string,array<int,list<int>>>> $result
     * @param list<PublishedRecordRelationLink> $links
     * @param array<int,PublishedRecordRelationDefinition> $relationDefinitions
     * @param array<int,array<int,true>> $visibleTargets
     * @return array<string,array<string,array<int,list<int>>>>
     */
    private function mapVisibleLinks(
        array $result,
        array $links,
        array $relationDefinitions,
        array $visibleTargets,
    ): array {
        foreach ($links as $link) {
            $field = $relationDefinitions[$link->getFieldId()] ?? null;

            if ($field === null) {
                continue;
            }

            $targetId = $link->getTargetId();

            if (isset($visibleTargets[$field->getTargetTypeId()][$targetId])) {
                $result[$field->getSourceTypeCode()][$field->getFieldCode()][$link->getSourceId()][] = $targetId;
            }
        }

        return $result;
    }
}
