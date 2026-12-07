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
use Lemonade\Admin\Auth\AdminPrincipalInterface;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Admin\Auth\LocalAdminPrincipal;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Admin\Event\DomainEventDispatcher;
use Lemonade\Admin\Event\TransactionalEventProcessor;
use Lemonade\Admin\Identity\LocalActorGuard;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\ContentTypes\DefinitionService;
use Lemonade\Cms\ContentTypes\DefinitionValidation;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\Exception\DatabaseException;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Verifies relation persistence, validation and transactional integrity
 */
final class RecordRelationIntegrationTest extends TestCase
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
     * Enforces link uniqueness and both typed record identities
     */
    public function testDatabaseRejectsInvalidRelationIdentity(): void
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
        $link = [
            'source_record_id' => $id,
            'source_type_id' => $typeId,
            'field_id' => $relationFieldId,
            'target_record_id' => $targetId,
            'target_type_id' => $otherTypeId,
            'sort_order' => 0,
        ];
        $database->table('cms_content_record_relation')->insert($link);

        self::assertSame(
            $link['target_record_id'],
            (int) $this->row($database->table('cms_content_record_relation')->where('field_id', $relationFieldId)->first())['target_record_id'],
        );

        foreach ([
            $link,
            [
                'target_record_id' => $id,
                'target_type_id' => $typeId,
            ] + array_diff_key($link, ['target_record_id' => true, 'target_type_id' => true]),
            ['source_type_id' => $otherTypeId] + $link,
        ] as $invalidLink) {
            try {
                $database->table('cms_content_record_relation')->insert($invalidLink);
                self::fail('Invalid relation accepted by database.');
            } catch (DatabaseException) {
                // Uniqueness and composite foreign keys protect the stored relation.
            }
        }
    }

    /**
     * Validates required relations and loads ordered links with locale fallback
     */
    public function testSavesRequiredSingleAndOrderedMultipleRelations(): void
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

        try {

            $relationLifecycle->save(
                7,
                $id,
                CmsContentInput::fromEditor($baseRelationInput),
                RecordData::fromEditor($baseRelationInput),
            );
            self::fail('Published record accepted without its required relation.');
        } catch (DefinitionValidationException $exception) {
            self::assertArrayHasKey('field_' . $singleFieldId, $exception->errors());
        }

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
        $this->getEnvironment()->createLifecycle($otherModule, new AuditLogService($database))->save(
            7,
            $secondTargetId,
            CmsContentInput::fromEditor($publishedTarget),
            RecordData::fromEditor($publishedTarget),
        );
        $recordModel = new RecordModel($database, $fieldTypes);

        self::assertSame([$targetId], $this->relationIds($recordModel, $id, $singleFieldId));
        self::assertSame([$secondTargetId, $targetId], $this->relationIds($recordModel, $id, $relationFieldId));
        self::assertSame(
            [$secondTargetId, $targetId],
            array_map(
                static fn(array $row): int => (int) $row['id'],
                $recordModel->relationRowsForSources([$id], [$relationFieldId], 'cs'),
            ),
        );
        $batchRows = $recordModel->relationRowsForSources([$id], [$relationFieldId, $singleFieldId], 'en');

        self::assertCount(3, $batchRows);
        self::assertSame($secondTargetId, (int) $batchRows[0]['id']);
        self::assertSame($id, (int) $batchRows[0]['source_record_id']);
    }

    /**
     * Keeps shared ordered links across translations and rejects malformed assignments
     */
    public function testPreservesSharedRelationsAndRejectsInvalidTargets(): void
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

        self::assertArrayHasKey(
            $relationFieldId,
            $definitions->fieldUsage(
                valueFieldIds: [],
                relationFieldIds: [],
                multipleRelationFieldIds: [$relationFieldId],
                repeaterFieldIds: [],
            )['multiple_relations'],
        );

        $reordered = ['field_' . $relationFieldId => [(string) $targetId, (string) $secondTargetId]] + $relations;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($reordered), RecordData::fromEditor($reordered));

        self::assertSame([$targetId, $secondTargetId], $this->relationIds($recordModel, $id, $relationFieldId));

        $translation = ['locale' => 'en', 'title' => 'English draft'];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($translation), RecordData::fromEditor($translation));

        self::assertSame([$targetId, $secondTargetId], $this->relationIds($recordModel, $id, $relationFieldId));

        try {
            $clearFromTranslation = [
                'field_' . $singleFieldId . '_present' => '1',
                'field_' . $singleFieldId => '',
            ] + $translation;

            $relationLifecycle->save(
                7,
                $id,
                CmsContentInput::fromEditor($clearFromTranslation),
                RecordData::fromEditor($clearFromTranslation),
            );
            self::fail('Draft translation cleared a required shared relation of published content.');
        } catch (DefinitionValidationException) {
            self::assertSame([$targetId], $this->relationIds($recordModel, $id, $singleFieldId));
        }

        foreach ([
            ['field_' . $relationFieldId => [(string) $targetId, (string) $targetId]],
            ['field_' . $relationFieldId => [(string) $targetId, (string) $id]],
            ['field_' . $relationFieldId => ['invalid']],
            ['field_' . $relationFieldId . '_present' => '0'],
            ['field_' . $singleFieldId => [(string) $targetId, (string) $secondTargetId]],
            ['field_' . $singleFieldId => '99999999'],
        ] as $invalid) {
            try {
                $payload = $invalid + $reordered;

                $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($payload), RecordData::fromEditor($payload));
                self::fail('Invalid relation accepted.');
            } catch (DefinitionValidationException) {
                self::assertSame([$targetId, $secondTargetId], $this->relationIds($recordModel, $id, $relationFieldId));
            }
        }

        $emptyMultiple = ['field_' . $relationFieldId => null] + $reordered;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($emptyMultiple), RecordData::fromEditor($emptyMultiple));

        self::assertSame([], $this->relationIds($recordModel, $id, $relationFieldId));
        self::assertArrayNotHasKey(
            $relationFieldId,
            $definitions->fieldUsage(
                valueFieldIds: [],
                relationFieldIds: [],
                multipleRelationFieldIds: [$relationFieldId],
                repeaterFieldIds: [],
            )['multiple_relations'],
        );
    }

    /**
     * Rolls back earlier scalar writes when relation insertion fails
     */
    public function testRollsBackScalarAndRelationChangesWhenInsertFails(): void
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

        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
        ]);
        $fieldIdsByKind = ['integer' => $integerFieldId];

        $emptyMultiple = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $integerFieldId => '4',
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => null,
        ];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($emptyMultiple), RecordData::fromEditor($emptyMultiple));

        $beforeFailedWrite = $this->snapshot($database);
        $database->statement("CREATE TRIGGER relation_reject_test BEFORE INSERT ON cms_content_record_relation FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced rollback'");

        try {
            $rollbackInput = [
                'field_' . $relationFieldId => [(string) $secondTargetId],
                'field_' . $fieldIdsByKind['integer'] => '42',
            ] + $emptyMultiple;

            $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($rollbackInput), RecordData::fromEditor($rollbackInput));
            self::fail('Failed relation insert committed scalar content.');
        } catch (DatabaseException) {
            self::assertSame($beforeFailedWrite, $this->snapshot($database));
            self::assertSame([], $this->relationIds($recordModel, $id, $relationFieldId));
        } finally {
            $database->statement('DROP TRIGGER relation_reject_test');
        }
    }

    /**
     * Preserves links when target authorization or scalar validation fails
     */
    public function testRejectsUnauthorizedTargetsAndInvalidScalarChanges(): void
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

        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
        ]);
        $fieldIdsByKind = ['integer' => $integerFieldId];

        $withoutPermission = $this->getEnvironment()->createAuthorization(null);
        $emptyMultiple = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $integerFieldId => '4',
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => null,
        ];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($emptyMultiple), RecordData::fromEditor($emptyMultiple));

        $deniedLifecycle = $this->getEnvironment()->createLifecycle($module, new AuditLogService($database), $withoutPermission);
        $addTarget = ['field_' . $relationFieldId => [(string) $secondTargetId]] + $emptyMultiple;

        try {
            $deniedLifecycle->save(7, $id, CmsContentInput::fromEditor($addTarget), RecordData::fromEditor($addTarget));
            self::fail('Target without view permission accepted.');
        } catch (DefinitionValidationException) {
            self::assertSame([], $this->relationIds($recordModel, $id, $relationFieldId));
        }

        $invalidScalar = ['field_' . $fieldIdsByKind['integer'] => '1.5'] + $addTarget;

        try {

            $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($invalidScalar), RecordData::fromEditor($invalidScalar));
            self::fail('Invalid scalar value accepted with relation change.');
        } catch (DefinitionValidationException) {
            self::assertSame([], $this->relationIds($recordModel, $id, $relationFieldId));
        }

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($addTarget), RecordData::fromEditor($addTarget));

        $scalarValues = $recordModel->fieldValuesForTypes(
            recordIdsByType: [$typeId => [$id]],
            locale: 'cs',
            fieldsByType: [$typeId => $definitions->fields($typeId)],
        );

        self::assertNotContains('relation', array_map(static fn($value): string => $value->getKind(), $scalarValues[$id]));
    }

    /**
     * Keeps historical links while preventing new deleted targets and required clearing
     */
    public function testPreservesStoredLinksWhenTargetsOrFieldsAreArchived(): void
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

        $addTarget = ['field_' . $relationFieldId => [(string) $secondTargetId]] + $relations;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($addTarget), RecordData::fromEditor($addTarget));

        $this->getEnvironment()->createLifecycle($otherModule, new AuditLogService($database))->delete(7, $targetId);

        self::assertSame([$targetId], $this->relationIds($recordModel, $id, $singleFieldId));

        try {
            $deletedTargetInput = ['field_' . $relationFieldId => [(string) $targetId]] + $addTarget;

            $relationLifecycle->save(
                7,
                $id,
                CmsContentInput::fromEditor($deletedTargetInput),
                RecordData::fromEditor($deletedTargetInput),
            );
            self::fail('New link to a deleted target accepted.');
        } catch (DefinitionValidationException) {
            self::assertSame([$secondTargetId], $this->relationIds($recordModel, $id, $relationFieldId));
        }
        try {
            $clearedRequired = ['field_' . $singleFieldId => ''] + $addTarget;

            $relationLifecycle->save(
                7,
                $id,
                CmsContentInput::fromEditor($clearedRequired),
                RecordData::fromEditor($clearedRequired),
            );
            self::fail('Published record accepted with an empty required relation.');
        } catch (DefinitionValidationException) {
            self::assertSame([$targetId], $this->relationIds($recordModel, $id, $singleFieldId));
        }

        $definitions->saveField($typeId, $relationFieldId, ['archived_at' => '2026-01-01 00:00:00']);

        self::assertSame([$secondTargetId], $this->relationIds($recordModel, $id, $relationFieldId));

        $lifecycle->delete(7, $id);

        self::assertSame([$targetId], $this->relationIds($recordModel, $id, $singleFieldId));
    }

    /**
     * Rejects self links and records outside the declared target type
     */
    public function testRejectsSelfAndForeignTypeTargets(): void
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

        foreach ([$secondTargetId, $id] as $invalidTarget) {
            try {
                $invalidSelfRelation = [
                    'locale' => 'cs',
                    'title' => 'Cílový záznam',
                    'publication_state' => '2',
                    'field_' . $selfField . '_present' => '1',
                    'field_' . $selfField => (string) $invalidTarget,
                ];
                $this->getEnvironment()->createLifecycle(
                    $otherModule,
                    new AuditLogService($database),
                    $allowTargets,
                )->save(
                    7,
                    $secondTargetId,
                    CmsContentInput::fromEditor($invalidSelfRelation),
                    RecordData::fromEditor($invalidSelfRelation),
                );
                self::fail('Self or wrong-type relation accepted.');
            } catch (DefinitionValidationException) {
                self::assertSame([], $this->relationIds($recordModel, $secondTargetId, $selfField));
            }
        }
    }

    /**
     * Validates definition multiplicity against stored links without dropping them
     */
    public function testChangesMultiplicityWithoutDiscardingLinks(): void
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

        $validation = $this->getEnvironment()->getValidation();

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

        $extraTarget = $targetLifecycle->createDraft(7, 'cs');
        $recordModel->saveRelations(
            sourceId: $secondTargetId,
            sourceTypeId: $otherTypeId,
            relations: [$selfField => ['targetTypeId' => $otherTypeId, 'ids' => [$extraTarget]]],
        );
        $definitions->updateType(
            $otherTypeId,
            ['description' => 'Other content'],
            (int) $this->row($definitions->type($otherTypeId))['revision'],
        );
        $managementPrincipal = new class implements CurrentPrincipalProviderInterface {
            public function currentPrincipal(): AdminPrincipalInterface
            {
                return new LocalAdminPrincipal(new AuthenticatedUser(7, 'admin@example.test'));
            }

            public function currentUser(): AuthenticatedUser
            {
                return new AuthenticatedUser(7, 'admin@example.test');
            }
        };
        $management = new DefinitionService(
            $definitions,
            new DefinitionValidation($fieldTypes, $validation),
            $fieldTypes,
            new TransactionalEventProcessor(
                $database,
                new AuditLogService($database),
                new DomainEventDispatcher(new NullLogger()),
            ),
            new LocalActorGuard($managementPrincipal),
            new AuthorizationService($managementPrincipal, $database),
        );
        $setMultiplicity = static function (int $multiple) use ($management, $otherTypeId): void {
            $input = $management->detail($otherTypeId);
            $definition = json_decode((string) $input['definition'], true, 512, JSON_THROW_ON_ERROR);
            $definition['fields'][0]['relation_multiple'] = $multiple;
            $input['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);
            $management->save($otherTypeId, $input);
        };
        $setMultiplicity(1);

        self::assertSame([$extraTarget], $this->relationIds($recordModel, $secondTargetId, $selfField));

        $recordModel->saveRelations(
            sourceId: $secondTargetId,
            sourceTypeId: $otherTypeId,
            relations: [$selfField => ['targetTypeId' => $otherTypeId, 'ids' => [$extraTarget, $targetId]]],
        );

        try {
            $setMultiplicity(0);
            self::fail('Multiple-to-single change discarded links.');
        } catch (DefinitionValidationException) {
            self::assertSame([$extraTarget, $targetId], $this->relationIds($recordModel, $secondTargetId, $selfField));
        }

        $recordModel->saveRelations(
            sourceId: $secondTargetId,
            sourceTypeId: $otherTypeId,
            relations: [$selfField => ['targetTypeId' => $otherTypeId, 'ids' => [$extraTarget]]],
        );
        $setMultiplicity(0);

        self::assertSame([$extraTarget], $this->relationIds($recordModel, $secondTargetId, $selfField));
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
     * Reads one relation from the batch query used by the editor
     *
     * @return list<int>
     * @phpstan-impure
     */
    private function relationIds(RecordModel $records, int $sourceId, int $fieldId): array
    {
        return $records->relationIdsForSources([$sourceId], [$fieldId])[$sourceId][$fieldId] ?? [];
    }

    /**
     * Captures persisted content and audit rows for rollback comparisons
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function snapshot(Database $database): array
    {
        $snapshot = [];

        foreach ([
            'cms_content_record',
            'cms_content_record_translation',
            'cms_content_record_value',
            'cms_content_record_translation_value',
            'cms_route',
            'system_audit_log',
        ] as $table) {
            $snapshot[$table] = $database->table($table)->getArray();
        }

        return $snapshot;
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
