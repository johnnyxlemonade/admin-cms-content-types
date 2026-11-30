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

use Lemonade\Admin\File\FileMetadata;
use Lemonade\Admin\File\FileReadModel;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecord;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordProjection;
use Lemonade\Cms\ContentTypes\Public\RepeatedFieldItem;
use Lemonade\Cms\ContentTypes\Record\RecordFieldValue;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\Routing\Cms\PublicCmsUrlBuilder;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Database\Database;

/**
 * Hydrates published base rows into reusable records with batched values and media
 *
 * @internal
 */
final class PublishedRecordHydrator
{
    /**
     * @var array<int,array<string,array<int,array<string,PublishedRecord>>>>
     */
    private array $hydratedRecords = [];

    /**
     * Receives value and media readers for hydration of already selected rows
     */
    public function __construct(
        private readonly Database $database,
        private readonly RecordModel $records,
        private readonly FieldTypeRegistry $fieldTypes,
        private readonly FileReadModel $files,
        private readonly PublicCmsUrlBuilder $urls,
        private readonly PublishedRecordCatalog $catalog,
    ) {}

    /**
     * Returns an already hydrated record without issuing a query
     */
    public function getHydratedRecord(int $typeId, string $language, int $recordId, string $defaultLocale): ?PublishedRecord
    {
        return $this->hydratedRecords[$typeId][$language][$recordId][$defaultLocale] ?? null;
    }

    public function hasHydratedRecord(int $typeId, string $language, int $recordId): bool
    {
        return isset($this->hydratedRecords[$typeId][$language][$recordId]);
    }

    /**
     * Hydrates visible records with scalar values, media and tags in batches
     *
     * @param list<PublishedRecordBaseRow> $rows
     * @return list<PublishedRecord>
     */
    public function hydrate(
        RecordModule $type,
        array $rows,
        PublicLocaleResolution $locale,
    ): array {
        if ($rows === []) {
            return [];
        }

        $language = $locale->getLocale() ?? throw new \LogicException('Missing public locale.');
        $defaultLocale = $locale->getDefaultLocale();
        $requestedRows = $rows;
        $rows = array_values(array_filter(
            $rows,
            fn(PublishedRecordBaseRow $row): bool => !isset($this->hydratedRecords[$type->id()][$language][$row->getId()][$defaultLocale]),
        ));

        if ($rows === []) {
            return array_map(
                fn(PublishedRecordBaseRow $row): PublishedRecord => $this->hydratedRecords[$type->id()][$language][$row->getId()][$defaultLocale],
                $requestedRows,
            );
        }

        $this->hydrateRowsForTypes([$type->id() => $type], [$type->id() => $rows], $locale);

        return array_map(
            fn(PublishedRecordBaseRow $row): PublishedRecord => $this->hydratedRecords[$type->id()][$language][$row->getId()][$defaultLocale],
            $requestedRows,
        );
    }

    /**
     * @return list<PublishedRecordFieldDefinition>
     */
    public function projectionFields(RecordModule $type, PublishedRecordProjection $projection): array
    {
        $definitions = $this->catalog->getFieldsByCode($type);
        $fields = [];
        foreach (array_unique($projection->getFields()) as $code) {
            $field = $definitions[$code] ?? null;
            if ($field === null || $field->isArchived() || $this->fieldTypes->get($field->getKind())->storage() === null) {
                throw new \InvalidArgumentException('Unknown scalar projection field: ' . $code);
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Builds listing records independently of the complete detail record cache
     *
     * @param list<PublishedRecordBaseRow> $rows
     * @param list<PublishedRecordFieldDefinition> $fields
     * @return list<PublishedRecord>
     */
    public function project(
        RecordModule $type,
        array $rows,
        PublicLocaleResolution $locale,
        array $fields,
        bool $includeThumbnail,
    ): array {
        $language = $locale->getLocale() ?? throw new \LogicException('Missing public locale.');
        $ids = [$type->id() => array_map(static fn(PublishedRecordBaseRow $row): int => $row->getId(), $rows)];
        $values = $fields === [] ? [] : $this->loadFieldValues($ids, $language, [$type->id() => $fields]);
        $usages = $includeThumbnail && $type->thumbnailEnabled()
            ? ['thumbnail' => new PublishedRecordMediaUsage(['image'], 'thumbnail', null)]
            : [];
        $media = [];
        if ($usages !== []) {
            $thumbnailIds = [];
            foreach ($rows as $row) {
                if ($row->isThumbnailShown()) {
                    $thumbnailIds[] = $row->getId();
                }
            }
            if ($thumbnailIds !== []) {
                $media = $this->loadMedia([$type->id() => $type], [$type->id() => $thumbnailIds], [$type->id() => $usages]);
            }
        }

        return array_map(fn(PublishedRecordBaseRow $row): PublishedRecord => $this->createRecord(
            type: $type,
            row: $row,
            locale: $locale,
            values: $values[$row->getId()] ?? [],
            typeRepeaters: [],
            repeaterItems: [],
            media: $media[$row->getId()] ?? [],
            mediaUsages: $usages,
            tags: [],
        ), $rows);
    }

    /**
     * Hydrates prepared base rows with values, repeaters, media and tags in shared batches
     *
     * @param array<int,RecordModule> $types
     * @param array<int,list<PublishedRecordBaseRow>> $rowsByType
     */
    public function hydrateRowsForTypes(
        array $types,
        array $rowsByType,
        PublicLocaleResolution $locale,
    ): void {
        if ($rowsByType === []) {
            return;
        }

        $language = $locale->getLocale() ?? throw new \LogicException('Missing public locale.');
        $recordIdsByType = $this->recordIdsByType($rowsByType);

        if ($recordIdsByType === []) {
            return;
        }

        $fieldsByType = $this->catalog->getFieldsForTypes(array_keys($recordIdsByType));
        $repeatersByType = $this->repeaterDefinitionsByType($fieldsByType);
        $values = $this->loadFieldValues($recordIdsByType, $language, $fieldsByType);
        $repeaterItems = $this->loadRepeaterItems($recordIdsByType, $language, $repeatersByType);

        $mediaUsagesByType = [];
        foreach ($recordIdsByType as $typeId => $recordIds) {
            $mediaUsagesByType[$typeId] = $this->mediaUsages($types[$typeId]);
        }

        $media = $this->loadMedia($types, $recordIdsByType, $mediaUsagesByType);
        $tags = $this->loadTags($types, $rowsByType);

        foreach ($rowsByType as $typeId => $rows) {
            foreach ($rows as $row) {
                $recordId = $row->getId();
                $this->hydratedRecords[$typeId][$language][$recordId][$locale->getDefaultLocale()] = $this->createRecord(
                    type: $types[$typeId],
                    row: $row,
                    locale: $locale,
                    values: $values[$recordId] ?? [],
                    typeRepeaters: $repeatersByType[$typeId],
                    repeaterItems: $repeaterItems[$recordId] ?? [],
                    media: $media[$recordId] ?? [],
                    mediaUsages: $mediaUsagesByType[$typeId],
                    tags: $tags[$row->getTranslationId()] ?? [],
                );
            }
        }
    }

    /**
     * Groups identifiers of nonempty row batches without changing their order
     *
     * @param array<int,list<PublishedRecordBaseRow>> $rowsByType
     * @return array<int,list<int>>
     */
    private function recordIdsByType(array $rowsByType): array
    {
        $recordIdsByType = [];
        foreach ($rowsByType as $typeId => $rows) {
            if ($rows !== []) {
                $recordIdsByType[$typeId] = array_map(static fn(PublishedRecordBaseRow $row): int => $row->getId(), $rows);
            }
        }

        return $recordIdsByType;
    }

    /**
     * Prepares active repeater definitions for both batch loading and record construction
     *
     * @param array<int,list<PublishedRecordFieldDefinition>> $fieldsByType
     * @return array<int,list<PublishedRecordFieldDefinition>>
     */
    private function repeaterDefinitionsByType(array $fieldsByType): array
    {
        return array_map(
            static fn(array $fields): array => array_values(array_filter(
                $fields,
                static fn(PublishedRecordFieldDefinition $field): bool => $field->getKind() === 'repeater' && !$field->isArchived(),
            )),
            $fieldsByType,
        );
    }

    /**
     * Loads typed values using legacy definitions only at the RecordModel boundary
     *
     * @param array<int,list<int>> $recordIdsByType
     * @param array<int,list<PublishedRecordFieldDefinition>> $fieldsByType
     * @return array<int,list<RecordFieldValue>>
     */
    private function loadFieldValues(array $recordIdsByType, string $language, array $fieldsByType): array
    {
        return $this->records->fieldValuesForTypes(
            $recordIdsByType,
            $language,
            array_map(
                static fn(array $fields): array => array_map(
                    static fn(PublishedRecordFieldDefinition $field): array => $field->toModelDefinition(),
                    $fields,
                ),
                $fieldsByType,
            ),
        );
    }

    /**
     * Loads ordered repeater items for the shared batch of record identifiers
     *
     * @param array<int,list<int>> $recordIdsByType
     * @param array<int,list<PublishedRecordFieldDefinition>> $repeatersByType
     * @return array<int,array<int,list<RepeatedFieldItem>>>
     */
    private function loadRepeaterItems(array $recordIdsByType, string $language, array $repeatersByType): array
    {
        $recordIds = array_values(array_unique(array_merge(...array_values($recordIdsByType))));
        $repeaterDefinitions = array_merge(...array_values($repeatersByType));

        return $this->records->repeaterItemsForRecords(
            $recordIds,
            $language,
            array_map(static fn(PublishedRecordFieldDefinition $field): array => $field->toModelDefinition(), $repeaterDefinitions),
        );
    }

    /**
     * Loads usable media in type batches and indexes files by record and storage usage
     *
     * @param array<int,RecordModule> $types
     * @param array<int,list<int>> $recordIdsByType
     * @param array<int,array<string,PublishedRecordMediaUsage>> $usagesByType
     * @return array<int,array<string,list<FileMetadata>>>
     */
    private function loadMedia(array $types, array $recordIdsByType, array $usagesByType): array
    {
        $media = [];
        foreach ($recordIdsByType as $typeId => $typeRecordIds) {
            $type = $types[$typeId];
            $usages = $usagesByType[$typeId];
            foreach ($this->files->listForEntitiesUsages($type->code(), $typeRecordIds, array_keys($usages)) as $file) {
                $usage = $usages[$file->usage()];

                if (!$usage->acceptsKind($file->kind())) {
                    continue;
                }

                if ($file->kind() === 'image' && ($file->assetId() === null || $file->sourceVersion() === null)) {
                    continue;
                }

                if ($file->kind() === 'file' && $file->storagePath() === null) {
                    continue;
                }

                $media[$file->entityId()][$file->usage()][] = $file;
            }
        }

        return $media;
    }

    /**
     * Loads ordered tags only for translations of types with tags enabled
     *
     * @param array<int,RecordModule> $types
     * @param array<int,list<PublishedRecordBaseRow>> $rowsByType
     * @return array<int,list<string>>
     */
    private function loadTags(array $types, array $rowsByType): array
    {
        $translationIds = [];
        foreach ($rowsByType as $typeId => $rows) {
            if (!$types[$typeId]->tagsEnabled()) {
                continue;
            }

            array_push(
                $translationIds,
                ...array_map(static fn(PublishedRecordBaseRow $row): int => $row->getTranslationId(), $rows),
            );
        }

        $tags = [];

        if ($translationIds !== []) {
            $tagRows = $this->database->table('cms_content_record_translation_tag tag')
                ->select(['tag.translation_id', 'tag.name'])
                ->whereIn('tag.translation_id', $translationIds)
                ->orderBy('tag.translation_id')
                ->orderBy('tag.sort_order')
                ->orderBy('tag.id')
                ->getArray();
            foreach ($tagRows as $tag) {
                $tags[(int) $tag['translation_id']][] = (string) $tag['name'];
            }
        }

        return $tags;
    }

    /**
     * Builds one public record from its selected row and prepared batch data
     *
     * @param list<RecordFieldValue> $values
     * @param list<PublishedRecordFieldDefinition> $typeRepeaters
     * @param array<int,list<RepeatedFieldItem>> $repeaterItems
     * @param array<string,list<FileMetadata>> $media
     * @param array<string,PublishedRecordMediaUsage> $mediaUsages
     * @param list<string> $tags
     */
    private function createRecord(
        RecordModule $type,
        PublishedRecordBaseRow $row,
        PublicLocaleResolution $locale,
        array $values,
        array $typeRepeaters,
        array $repeaterItems,
        array $media,
        array $mediaUsages,
        array $tags,
    ): PublishedRecord {
        $language = $locale->getLocale() ?? throw new \LogicException('Missing public locale.');

        $recordFields = [];
        foreach ($values as $field) {
            $recordFields[$field->getCode()] = $field;
        }

        $repeatedFields = [];
        foreach ($typeRepeaters as $definition) {
            $repeatedFields[$definition->getCode()] = $repeaterItems[$definition->getId()] ?? [];
        }

        $path = $row->getCanonicalPath();
        $url = $path === null ? null : $this->urls->build($locale, $language, $path);

        $systemFiles = [];
        $fieldFiles = [];
        foreach ($media as $usageName => $files) {
            $usage = $mediaUsages[$usageName];
            $fieldCode = $usage->getFieldCode();
            $systemUsage = $usage->getSystemUsage();

            if ($fieldCode !== null) {
                $fieldFiles[$fieldCode] = $files;
            } elseif ($systemUsage !== null) {
                $systemFiles[$systemUsage] = $files;
            }
        }

        return new PublishedRecord(
            id: $row->getId(),
            typeCode: $type->typeCode(),
            locale: $language,
            title: $row->getTitle(),
            publishedAt: $row->getPublishedAt(),
            updatedAt: $row->getUpdatedAt(),
            publicUrl: $url,
            fields: $recordFields,
            repeatedFields: $repeatedFields,
            thumbnail: $systemFiles['thumbnail'][0] ?? null,
            gallery: $systemFiles['gallery'] ?? [],
            attachments: $systemFiles['attachment'] ?? [],
            fieldFiles: $fieldFiles,
            tags: $tags,
            pageTitle: $row->getPageTitle(),
            metaDescription: $row->getMetaDescription(),
            authorName: $row->getAuthorName(),
            recommended: $row->isRecommended(),
            showAuthor: $row->isAuthorShown(),
            sharingEnabled: $row->isSharingEnabled(),
            showPublishedAt: $row->isPublishedAtShown(),
            showThumbnail: $row->isThumbnailShown(),
            showReadingTime: $row->isReadingTimeShown(),
            showTags: $row->areTagsShown(),
            keywords: $row->getKeywords(),
        );
    }

    /**
     * Maps allowed storage usages to explicit system or field destinations
     *
     * @return array<string,PublishedRecordMediaUsage>
     */
    private function mediaUsages(RecordModule $type): array
    {
        $usages = [];

        if ($type->thumbnailEnabled()) {
            $usages['thumbnail'] = new PublishedRecordMediaUsage(['image'], 'thumbnail', null);
        }

        if ($type->galleryEnabled()) {
            $usages['gallery'] = new PublishedRecordMediaUsage(['image'], 'gallery', null);
        }

        if ($type->attachmentsEnabled()) {
            $usages['attachment'] = new PublishedRecordMediaUsage(['file', 'image'], 'attachment', null);
        }

        foreach ($this->catalog->getFields($type) as $field) {
            $definition = $this->fieldTypes->mediaDefinition($type->code(), $field->toModelDefinition());

            if ($definition !== null) {
                $usages[$definition->usage()] = new PublishedRecordMediaUsage([$definition->kind()], null, $field->getCode());
            }
        }

        return $usages;
    }
}
