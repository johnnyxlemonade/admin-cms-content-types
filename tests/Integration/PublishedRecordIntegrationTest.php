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

namespace Lemonade\Cms\ContentTypes\Tests\Integration;

use InvalidArgumentException;
use Lemonade\Admin\Audit\AuditLogService;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordProjection;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the public facade against stored publication and field data
 */
final class PublishedRecordIntegrationTest extends TestCase
{
    private ?ContentTypesIntegrationEnvironment $environment = null;

    /**
     * Starts each scenario with a fresh dedicated schema and technical services
     */
    protected function setUp(): void
    {
        parent::setUp();

        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);

        $this->environment = new ContentTypesIntegrationEnvironment($translator);
        $this->environment->migrate();
    }

    /**
     * Removes this scenario's schema and releases its database connection
     */
    protected function tearDown(): void
    {
        if (isset($this->environment)) {
            $this->environment->close();
        }

        parent::tearDown();
    }

    /**
     * Returns typed fields and applies scalar search, ranges and sorting
     */
    public function testReadsPublishedFieldsAndFilteredCollections(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $textFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Text',
            'code' => 'text',
            'kind' => 'text',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
        ]);
        $selectFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Select',
            'code' => 'select',
            'kind' => 'select',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $definitions->saveOptions($selectFieldId, [
            ['code' => 'first', 'name' => 'First'],
            ['code' => 'second', 'name' => 'Second'],
        ]);

        $id = $lifecycle->createDraft(7, 'cs');

        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $textFieldId => 'Text',
            'field_' . $integerFieldId => '4',
            'field_' . $selectFieldId => 'first',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');

        $cards = $public->items('integration', $publicCs, new PublishedRecordProjection(['select']), limit: 1);
        self::assertCount(1, $cards);
        self::assertSame(['select'], array_keys($cards[0]->getFields()));
        self::assertSame('first', $cards[0]->getField('select')->getValue());
        self::assertSame([], $public->items('integration', PublicLocaleResolution::route('cs', 'en', '')));
        self::assertSame([], $public->items('integration', $publicCs, ranges: ['integer' => ['from' => '5']]));
        $references = $public->references('integration', $publicCs, ids: [$id]);
        self::assertSame('Integration record', $references[0]->getLabel());
        self::assertSame([], $public->references('integration', $publicCs, ids: []));
        self::assertSame([], $public->references('integration', $publicCs, ids: [$id + 1]));

        $publicRecord = $public->record('integration', $id, $publicCs);

        self::assertNotNull($publicRecord);
        self::assertSame('Integration record', $publicRecord->getTitle());
        self::assertInstanceOf(\DateTimeImmutable::class, $publicRecord->getUpdatedAt());
        self::assertTrue($publicRecord->isAuthorShown());
        self::assertNotNull($publicRecord->getPublicUrl());
        self::assertSame('Text', $publicRecord->getField('text')->getValue());

        $searched = $public->collection(
            'integration',
            $publicCs,
            search: 'Text',
            searchFields: ['text'],
            ranges: ['integer' => ['from' => '-100', 'to' => '100']],
            sortBy: 'integer',
            sortDirection: 'asc',
            projection: new PublishedRecordProjection(['integer']),
        );

        self::assertSame(1, $searched->getTotal());
        self::assertSame(['integer'], array_keys($searched->getItems()[0]->getFields()));
        self::assertSame($publicRecord, $public->record('integration', $id, $publicCs));
        self::assertSame([$id], array_map(static fn($item): int => $item->getId(), $searched->getItems()));

        try {
            $publicRecord->getField('missing');
            self::fail('Unknown field code was accepted.');
        } catch (InvalidArgumentException) {
            // Unknown field codes indicate an invalid application contract
        }
    }

    /**
     * Honors module availability and per-locale publication state
     */
    public function testHidesUnavailableModuleAndUnpublishedTranslations(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);

        $id = $lifecycle->createDraft(7, 'cs');
        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');
        $publicEn = PublicLocaleResolution::route('cs', 'en', '');

        $publicRecord = $public->record('integration', $id, $publicCs);

        self::assertNotNull($publicRecord);

        $translation = ['locale' => 'en', 'title' => 'English draft'];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($translation), RecordData::fromEditor($translation));
        $disabledPublic = $this->getEnvironment()->createPublicReader(false);

        self::assertSame(['cs' => $publicRecord->getPublicUrl()], $public->languageAlternatives('integration', $id, $publicEn));
        self::assertSame([], $disabledPublic->languageAlternatives('integration', $id, $publicCs));
        self::assertSame([], iterator_to_array($disabledPublic->sitemapEntries($publicCs)));
        self::assertNull($disabledPublic->record('integration', $id, $publicCs));
        self::assertSame([], $disabledPublic->collection('integration', $publicCs)->getItems());
        self::assertSame([], $disabledPublic->others('integration', $id, $publicCs));
        self::assertFalse($disabledPublic->isPublicInAnyLocale('integration', $id));
        self::assertNull($public->record('integration', $id, $publicEn));
    }

    /**
     * Selects filtered IDs and retains hydrated object identities across type groups
     */
    public function testSelectsIdsAndHydratesMultipleTypes(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);

        $textFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Text',
            'code' => 'text',
            'kind' => 'text',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
        ]);
        $selectFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Select',
            'code' => 'select',
            'kind' => 'select',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $definitions->saveOptions($selectFieldId, [
            ['code' => 'first', 'name' => 'First'],
            ['code' => 'second', 'name' => 'Second'],
        ]);

        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $textFieldId => 'Text',
            'field_' . $integerFieldId => '4',
            'field_' . $selectFieldId => 'first',
        ];

        $input += ['field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId]];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');

        $publicRecord = $public->record('integration', $id, $publicCs);

        self::assertNotNull($publicRecord);
        self::assertSame(
            [$id],
            $public->selectIds(
                'integration',
                $publicCs,
                filters: ['select' => 'first'],
                relations: ['related' => $secondTargetId],
                sortBy: 'integer',
                sortDirection: 'asc',
                limit: 1,
            ),
        );
        $recordSets = $public->recordsForTypes(
            [
                'integration' => [$id],
                'other' => [$targetId, $secondTargetId],
            ],
            $publicCs,
        );

        self::assertSame([$id], array_map(static fn($record): int => $record->getId(), $recordSets['integration']));
        self::assertSame([$secondTargetId], array_map(static fn($record): int => $record->getId(), $recordSets['other']));
        self::assertSame($publicRecord, $recordSets['integration'][0]);
    }

    /**
     * Applies relation criteria and rejects unsupported public filters
     */
    public function testFiltersRelationPresenceAndSearchAndRejectsInvalidFilters(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);

        $textFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Text',
            'code' => 'text',
            'kind' => 'text',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
        ]);
        $selectFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Select',
            'code' => 'select',
            'kind' => 'select',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $definitions->saveOptions($selectFieldId, [
            ['code' => 'first', 'name' => 'First'],
            ['code' => 'second', 'name' => 'Second'],
        ]);

        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $textFieldId => 'Text',
            'field_' . $integerFieldId => '4',
            'field_' . $selectFieldId => 'first',
        ];

        $input += ['field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId]];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');

        $definitions->saveField($typeId, null, [
            'name' => 'Sections',
            'code' => 'sections',
            'kind' => 'repeater',
            'row_id' => $rowId,
        ]);

        try {
            $public->record('unknown_type', $id, $publicCs);
            self::fail('Unknown Content Type accepted.');
        } catch (InvalidArgumentException) {
            // Unknown codes indicate an invalid application contract.
        }

        try {
            $public->related('integration', $id, 'unknown_relation', $publicCs);
            self::fail('Unknown relation field accepted.');
        } catch (InvalidArgumentException) {
            // Unknown codes indicate an invalid application contract.
        }
        self::assertSame(
            1,
            $public->collection(
                'integration',
                $publicCs,
                filters: ['select' => 'first'],
                relations: ['related' => [$secondTargetId, $targetId]],
            )->getTotal(),
        );

        self::assertSame(1, $public->collection('integration', $publicCs, relationPresence: ['related' => true])->getTotal());
        self::assertSame(0, $public->collection('integration', $publicCs, relationPresence: ['related' => false])->getTotal());

        $storedRelations = $database->table('cms_content_record_relation')
            ->where('source_record_id', $id)->where('field_id', $relationFieldId)->getArray();
        $database->table('cms_content_record_relation')
            ->where('source_record_id', $id)->where('field_id', $relationFieldId)->delete();

        self::assertSame(1, $public->collection('integration', $publicCs, relationPresence: ['related' => false])->getTotal());
        self::assertSame(0, $public->collection('integration', $publicCs, relationPresence: ['related' => true])->getTotal());

        foreach ($storedRelations as $relation) {
            unset($relation['id']);
            $database->table('cms_content_record_relation')->insert($relation);
        }

        self::assertSame(
            [$id],
            array_map(
                static fn($item): int => $item->getId(),
                $public->collection('integration', $publicCs, search: 'Cílový', searchRelations: ['related'])->getItems(),
            ),
        );

        $matches = $public->summaries(
            'integration',
            $publicCs,
            fields: ['text', 'integer', 'select'],
            search: 'Cílový',
            searchRelations: ['related'],
        );
        self::assertCount(1, $matches);
        self::assertSame($id, $matches[0]->getId());
        self::assertSame('Text', $matches[0]->getFields()['text']->getValue());
        self::assertSame(4, $matches[0]->getFields()['integer']->getValue());
        self::assertSame('first', $matches[0]->getFields()['select']->getValue());

        $targetLifecycle->save(7, $targetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));
        self::assertCount(1, $public->summaries('integration', $publicCs, search: 'Cílový', searchRelations: ['related']));
        $database->table('cms_content_record_translation')->whereIn('record_id', [$targetId, $secondTargetId])
            ->update(['publication_state' => 1]);
        self::assertSame([], $public->summaries('integration', $publicCs, search: 'Cílový', searchRelations: ['related']));
        $database->table('cms_content_record_translation')->where('record_id', $secondTargetId)
            ->update(['publication_state' => 2]);

        self::assertSame(
            [$id],
            array_map(
                static fn($item): int => $item->getId(),
                $public->collection('integration', $publicCs, sortBy: 'related.title')->getItems(),
            ),
        );

        self::assertSame(
            [],
            $public->collection('integration', $publicCs, relations: ['related' => $secondTargetId], page: 2, perPage: 1)->getItems(),
        );

        try {
            $public->collection('integration', $publicCs, filters: ['select' => 'unknown']);
            self::fail('Invalid public filter accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid option field filter.', $exception->getMessage());
        }

        try {
            $public->collection('integration', $publicCs, filters: ['sections' => 'unsupported']);
            self::fail('Repeater filter accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unknown scalar field filter: sections', $exception->getMessage());
        }
    }

    /**
     * Honors publication windows, active locales and optional canonical routes
     */
    public function testAppliesPublicationVisibilityAndOptionalRoutes(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);

        $textFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Text',
            'code' => 'text',
            'kind' => 'text',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
        ]);
        $selectFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Select',
            'code' => 'select',
            'kind' => 'select',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $definitions->saveOptions($selectFieldId, [
            ['code' => 'first', 'name' => 'First'],
            ['code' => 'second', 'name' => 'Second'],
        ]);

        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $textFieldId => 'Text',
            'field_' . $integerFieldId => '4',
            'field_' . $selectFieldId => 'first',
        ];

        $input += ['field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId]];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');
        $publicEn = PublicLocaleResolution::route('cs', 'en', '');
        $secondPublished = [
            'locale' => 'cs',
            'title' => 'Druhý cíl',
            'publication_state' => '2',
        ];
        $this->getEnvironment()->createLifecycle($otherModule, new AuditLogService($database))->save(
            7,
            $targetId,
            CmsContentInput::fromEditor($secondPublished),
            RecordData::fromEditor($secondPublished),
        );

        self::assertSame(
            [$secondTargetId, $targetId],
            array_map(static fn($record): int => $record->getId(), $public->related('integration', $id, 'related', $publicCs)),
        );
        $database->table('cms_content_record_translation')->where('record_id', $targetId)->where('locale', 'cs')
            ->set(['published_at' => '2026-01-01 00:00:00'])->update();
        $database->table('cms_content_record_translation')->where('record_id', $secondTargetId)->where('locale', 'cs')
            ->set(['published_at' => '2026-01-02 00:00:00'])->update();

        self::assertSame(
            [$targetId],
            array_map(
                static fn($record): int => $record->getId(),
                $public->others('other', $secondTargetId, $publicCs, limit: 1),
            ),
        );

        self::assertSame([], $public->others('other', $secondTargetId, $publicCs, limit: 1, tag: 'unavailable'));
        self::assertTrue($public->isPublicInAnyLocale('other', $targetId));

        $database->table('cms_content_record_translation')->where('record_id', $targetId)->where('locale', 'cs')
            ->set(['published_at' => '2099-01-01 00:00:00'])->update();
        $public = $this->getEnvironment()->createPublicReader();

        self::assertSame(
            [$secondTargetId],
            array_map(static fn($record): int => $record->getId(), $public->related('integration', $id, 'related', $publicCs)),
        );
        $database->table('cms_content_record_translation')->where('record_id', $targetId)->where('locale', 'cs')
            ->set(['published_at' => '2026-01-01 00:00:00'])->update();
        $englishTarget = [
            'locale' => 'en',
            'title' => 'English target',
            'publication_state' => '2',
        ];
        $this->getEnvironment()->createLifecycle($otherModule, new AuditLogService($database))->save(
            7,
            $secondTargetId,
            CmsContentInput::fromEditor($englishTarget),
            RecordData::fromEditor($englishTarget),
        );

        self::assertSame('English target', $public->record('other', $secondTargetId, $publicEn)?->getTitle());

        $database->table('system_language')->where('code', 'en')->set(['enabled' => 0])->update();

        self::assertNull($public->record('other', $secondTargetId, $publicEn));

        $database->table('system_language')->where('code', 'en')->set(['enabled' => 1])->update();
        $database->table('cms_route')->where('module_code', $otherModule->code())->where('entity_id', $secondTargetId)->delete();
        $public = $this->getEnvironment()->createPublicReader();

        self::assertNull($public->record('other', $secondTargetId, $publicCs)?->getPublicUrl());
    }

    /**
     * Omits disabled types and soft-deleted roots from all public projections
     */
    public function testHidesDisabledTypesAndDeletedRoots(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);

        $id = $lifecycle->createDraft(7, 'cs');
        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');

        $publicRecord = $public->record('integration', $id, $publicCs);

        self::assertNotNull($publicRecord);

        $definitions->updateType($typeId, ['enabled' => 0], (int) $this->row($definitions->type($typeId))['revision']);
        $public = $this->getEnvironment()->createPublicReader();

        self::assertNull($public->record('integration', $id, $publicCs));
        self::assertSame([], $public->collection('integration', $publicCs)->getItems());
        self::assertSame([], iterator_to_array($public->sitemapEntries($publicCs)));

        $definitions->updateType($typeId, ['enabled' => 1], (int) $this->row($definitions->type($typeId))['revision']);
        $lifecycle->delete(7, $id);
        $public = $this->getEnvironment()->createPublicReader();

        self::assertNull($public->record('integration', $id, $publicCs));
        self::assertSame([], $public->collection('integration', $publicCs)->getItems());
        self::assertSame([], iterator_to_array($public->sitemapEntries($publicCs)));
    }

    /**
     * Requires the database row being asserted
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    private function row(?array $row): array
    {
        self::assertNotNull($row);

        return $row;
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
