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

use Lemonade\Admin\Audit\AuditLogService;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Database\Instrumentation\Internal\DatabaseMeasurements;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies visible public links, batch selection and request-local reuse
 */
final class PublishedRecordRelationsIntegrationTest extends TestCase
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
     * Filters unavailable targets and foreign sources while preserving stored link order
     */
    public function testReturnsOnlyVisibleRelatedAndReferencingRecords(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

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

        self::assertNull($public->record('other', $targetId, $publicCs));
        self::assertSame(
            [$secondTargetId],
            array_map(static fn($record): int => $record->getId(), $public->related('integration', $id, 'related', $publicCs)),
        );

        self::assertSame([$secondTargetId], $public->relatedIdsForRecords('integration', [$id], 'related', $publicCs)[$id]);
        self::assertSame(
            ['integration' => [$id]],
            $public->referencingIdsForTypes(['integration' => 'related'], $secondTargetId, $publicCs),
        );

        self::assertSame([], $public->relatedForRecords('integration', [$targetId], 'related', $publicCs)[$targetId]);
        self::assertSame('Cílový záznam', $recordModel->relationRowsForSources([$id], [$relationFieldId], 'en')[0]['title']);
        self::assertSame(1, $public->referencing('integration', 'related', $secondTargetId, $publicCs)->getTotal());
        self::assertSame(0, $public->referencing('integration', 'related', $targetId, $publicCs)->getTotal());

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

        $recordModel->saveRelations(
            sourceId: $id,
            sourceTypeId: $typeId,
            relations: [$relationFieldId => ['targetTypeId' => $otherTypeId, 'ids' => [$targetId, $secondTargetId]]],
        );

        self::assertSame(
            [$targetId, $secondTargetId],
            array_map(static fn($record): int => $record->getId(), $public->related('integration', $id, 'related', $publicCs)),
        );
    }

    /**
     * Keeps explicit empty slots and field grouping for every requested source
     */
    public function testMapsRelationFieldsAcrossRequestedRecordSets(): void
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
        $singleFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Primary',
                'code' => 'primary',
                'kind' => 'relation',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 101,
                'css_class' => 'relation-picker',
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $baseRelationInput = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];
        $relations = [
            'field_' . $singleFieldId . '_present' => '1',
            'field_' . $singleFieldId => (string) $targetId,
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ] + $baseRelationInput;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($relations), RecordData::fromEditor($relations));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');

        self::assertSame(
            [$secondTargetId],
            $public->relatedFieldIdsForRecordSets(
                [
                    'integration' => [
                        'recordIds' => [$id],
                        'fieldCodes' => ['related'],
                    ],
                ],
                $publicCs,
            )['integration']['related'][$id],
        );

        $actual = $public->relatedFieldIdsForRecordSets([
            'integration' => ['recordIds' => [$id, $targetId], 'fieldCodes' => ['related', 'primary']],
        ], $publicCs);

        self::assertSame([
            'integration' => [
                'related' => [$id => [$secondTargetId], $targetId => []],
                'primary' => [$id => [], $targetId => []],
            ],
        ], $actual);
    }

    /**
     * Loads reciprocal relations in no more queries than one source batch
     */
    public function testBatchRelationsDoNotExceedSingleSourceQueryCount(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $instrumentation = $this->getEnvironment()->getInstrumentation();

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
        $otherRow = $definitions->saveRow($otherTypeId, null, 0);
        $selfField = $definitions->saveField(
            $otherTypeId,
            null,
            [
                'name' => 'Related',
                'code' => 'related',
                'kind' => 'relation',
                'row_id' => $otherRow,
                'required' => 0,
                'localized' => 0,
                'sort_order' => 0,
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $extraTarget = $targetLifecycle->createDraft(7, 'cs');

        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');

        $recordModel->saveRelations(
            sourceId: $secondTargetId,
            sourceTypeId: $otherTypeId,
            relations: [$selfField => ['targetTypeId' => $otherTypeId, 'ids' => [$extraTarget]]],
        );
        $publishedExtra = [
            'locale' => 'cs',
            'title' => 'Extra target',
            'publication_state' => '2',
        ];
        $this->getEnvironment()->createLifecycle($otherModule, new AuditLogService($database))->save(
            7,
            $extraTarget,
            CmsContentInput::fromEditor($publishedExtra),
            RecordData::fromEditor($publishedExtra),
        );
        $recordModel->saveRelations(
            sourceId: $extraTarget,
            sourceTypeId: $otherTypeId,
            relations: [$selfField => ['targetTypeId' => $otherTypeId, 'ids' => [$secondTargetId]]],
        );
        $singlePublic = $this->getEnvironment()->createPublicReader();
        $batchPublic = $this->getEnvironment()->createPublicReader();
        $singleQueryCount = $instrumentation->collect(static function (DatabaseMeasurements $measurements) use (
            $singlePublic,
            $secondTargetId,
            $publicCs,
        ): int {
            $singlePublic->relatedForRecords('other', [$secondTargetId], 'related', $publicCs);

            return $measurements->queryCount();
        });
        $batchQueryCount = $instrumentation->collect(static function (DatabaseMeasurements $measurements) use (
            $batchPublic,
            $secondTargetId,
            $extraTarget,
            $publicCs,
        ): int {
            $related = $batchPublic->relatedForRecords('other', [$secondTargetId, $extraTarget], 'related', $publicCs);

            self::assertSame([$extraTarget], array_map(static fn($record): int => $record->getId(), $related[$secondTargetId]));
            self::assertSame([$secondTargetId], array_map(static fn($record): int => $record->getId(), $related[$extraTarget]));

            return $measurements->queryCount();
        });

        self::assertLessThanOrEqual($singleQueryCount, $batchQueryCount);
        self::assertSame(
            [$extraTarget],
            array_map(
                static fn(array $row): int => (int) $row['id'],
                $recordModel->relationRowsForSources([$secondTargetId], [$selfField], 'cs'),
            ),
        );
    }

    /**
     * Fetches links for different source types in one SQL query
     */
    public function testLoadsMultipleSourceFieldsInOneQuery(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $instrumentation = $this->getEnvironment()->getInstrumentation();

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
        $singleFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Primary',
                'code' => 'primary',
                'kind' => 'relation',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 101,
                'css_class' => 'relation-picker',
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $baseRelationInput = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];
        $relations = [
            'field_' . $singleFieldId . '_present' => '1',
            'field_' . $singleFieldId => (string) $targetId,
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ] + $baseRelationInput;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($relations), RecordData::fromEditor($relations));
        $otherRow = $definitions->saveRow($otherTypeId, null, 0);
        $selfField = $definitions->saveField(
            $otherTypeId,
            null,
            [
                'name' => 'Related',
                'code' => 'related',
                'kind' => 'relation',
                'row_id' => $otherRow,
                'required' => 0,
                'localized' => 0,
                'sort_order' => 0,
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $extraTarget = $targetLifecycle->createDraft(7, 'cs');
        $recordModel->saveRelations(
            sourceId: $secondTargetId,
            sourceTypeId: $otherTypeId,
            relations: [$selfField => ['targetTypeId' => $otherTypeId, 'ids' => [$extraTarget]]],
        );
        $instrumentation->collect(static function (DatabaseMeasurements $measurements) use (
            $recordModel,
            $id,
            $secondTargetId,
            $singleFieldId,
            $selfField,
        ): void {
            $rows = $recordModel->relationRowsForSources([$id, $secondTargetId], [$singleFieldId, $selfField], 'cs');

            self::assertCount(2, $rows);
            self::assertSame(1, $measurements->queryCount());
        });
    }

    /**
     * Reuses loaded records while still checking unpublished relation targets
     */
    public function testReusesHydratedRecordsWithoutSkippingUnknownTargetVisibility(): void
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

        $instrumentation = $this->getEnvironment()->getInstrumentation();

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

        $recordSets = $public->recordsForTypes(['integration' => [$id], 'other' => [$secondTargetId]], $publicCs);
        $instrumentation->collect(static function (DatabaseMeasurements $measurements) use (
            $public,
            $recordSets,
            $id,
            $secondTargetId,
            $publicCs,
        ): void {
            self::assertSame(
                $recordSets,
                $public->recordsForTypes(
                    [
                        'integration' => [$id],
                        'other' => [$secondTargetId],
                    ],
                    $publicCs,
                ),
            );

            self::assertSame(0, $measurements->queryCount());
            self::assertSame([$secondTargetId], $public->relatedIdsForRecords('integration', [$id], 'related', $publicCs)[$id]);

            // The stored links include an unpublished target whose visibility must still be queried
            self::assertSame(2, $measurements->queryCount());
        });
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
