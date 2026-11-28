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

use DomainException;
use Lemonade\Admin\Audit\AuditActor;
use Lemonade\Admin\Audit\AuditLogService;
use Lemonade\Admin\Audit\AuditLogWriterInterface;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Authorization\CurrentPrincipalProviderInterface;
use Lemonade\Admin\Cms\Content\CmsContentDataGrid;
use Lemonade\Admin\DataGrid\Query\DataGridQuery;
use Lemonade\Admin\Event\DomainEvent;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\Content\CmsContentValidationException;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Record\RecordValues;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\Exception\DatabaseException;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Verifies isolated lifecycle and atomic scalar persistence contracts
 */
final class RecordLifecycleIntegrationTest extends TestCase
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
     * Allows incomplete drafts and rejects untitled publication without changes
     */
    public function testSavesEmptyDraftWithoutRouteOrDuplicateAudit(): void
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
        $definitions->saveField($typeId, null, [
            'name' => 'Required text',
            'code' => 'text',
            'kind' => 'text',
            'row_id' => $rowId,
            'localized' => 1,
            'required' => 1,
        ]);

        $id = $lifecycle->createDraft(7, 'cs');
        $draft = [
            'locale' => 'cs',
            'title' => '',
            'publication_state' => '1',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($draft), RecordData::fromEditor($draft));
        $beforePublication = $this->snapshot($database);

        self::assertNull($database->table('cms_route')->where('entity_id', $id)->first());

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($draft), RecordData::fromEditor($draft));

        self::assertSame($beforePublication, $this->snapshot($database));

        try {
            $publish = ['publication_state' => '2'] + $draft;

            $lifecycle->save(7, $id, CmsContentInput::fromEditor($publish), RecordData::fromEditor($publish));
            self::fail('Untitled record published');
        } catch (CmsContentValidationException $exception) {
            self::assertArrayHasKey('title', $exception->getErrors());
        }

        self::assertSame($beforePublication, $this->snapshot($database));
    }

    /**
     * Preserves exact values and rejects invalid writes without content or audit changes
     */
    public function testPublishesTypedValuesAndRejectsInvalidChangesAtomically(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $fieldIdsByKind = [];

        foreach ($fieldTypes->codes() as $index => $kind) {
            if ($kind === 'relation') {
                continue;
            }

            $type = $fieldTypes->get($kind);

            if ($type->storage() === null) {
                continue;
            }

            $input = [
                'name' => $kind,
                'code' => $kind,
                'kind' => $kind,
                'decimal_places' => '8',
                'default_value' => '',
                'options' => [['code' => 'first','name' => 'First'], ['code' => 'second','name' => 'Second']],
            ];
            $validated = $type->validate($input, $validation);
            $fieldIdsByKind[$kind] = $definitions->saveField(
                $typeId,
                null,
                [
                    'name' => $kind,
                    'code' => $kind,
                    'kind' => $kind,
                    'row_id' => $rowId,
                    'span' => 12,
                    'required' => 1,
                    'localized' => $kind === 'integer' ? 0 : 1,
                    'sort_order' => $index,
                ] + $validated['values'],
            );
            $definitions->saveOptions($fieldIdsByKind[$kind], $validated['options']);
        }

        $values = new RecordValues(
            $module,
            $definitions,
            new RecordModel($database, $fieldTypes),
            $fieldTypes,
            $validation,
            new AuthorizationService(self::createStub(CurrentPrincipalProviderInterface::class), $database),
        );

        $id = $lifecycle->createDraft(7, 'cs');
        $draft = [
            'locale' => 'cs',
            'title' => '',
            'publication_state' => '1',
        ];
        $beforePublication = $this->snapshot($database);

        try {
            $publish = [
                'title' => 'Must not persist',
                'publication_state' => '2',
                'author_name' => 'Must not persist',
            ] + $draft;

            $lifecycle->save(7, $id, CmsContentInput::fromEditor($publish), RecordData::fromEditor($publish));
            self::fail('Incomplete draft published');
        } catch (DefinitionValidationException $exception) {
            self::assertCount(count($fieldIdsByKind), $exception->errors());
            self::assertArrayHasKey('field_' . $fieldIdsByKind['richtext'], $exception->errors());
        }

        self::assertSame($beforePublication, $this->snapshot($database));

        $payload = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'page_title' => 'SEO',
            'meta_description' => 'Description',
        ];

        foreach ([
            'text' => 'Text',
            'textarea' => "First\nSecond",
            'richtext' => '<p>Rich <strong>text</strong></p>',
            'integer' => '0',
            'decimal' => '1234567890123456.12345678',
            'boolean' => '0',
            'date' => '2028-02-29',
            'datetime' => '2028-02-29T12:34',
            'select' => 'first',
        ] as $kind => $value) {
            $payload['field_' . $fieldIdsByKind[$kind]] = $value;
        }

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($payload), RecordData::fromEditor($payload));
        $loaded = $values->editorValues($id, 'cs');

        foreach ($fieldIdsByKind as $fieldId) {
            self::assertIsScalar($loaded['field_' . $fieldId]);
            self::assertSame($payload['field_' . $fieldId], (string) $loaded['field_' . $fieldId]);
        }

        $auditCount = $database->table('system_audit_log')->countAllResults();

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($payload), RecordData::fromEditor($payload));

        self::assertSame($auditCount, $database->table('system_audit_log')->countAllResults(), 'No-op must not audit');

        foreach ([
            'text' => '',
            'richtext' => '<p>&nbsp;</p>',
            'integer' => '1.5',
            'decimal' => '1.123456789',
            'boolean' => 'yes',
            'date' => '2027-02-29',
            'datetime' => '2028-02-30T12:34',
            'select' => 'foreign',
        ] as $kind => $invalid) {
            $invalidPayload = $payload;
            unset($invalidPayload['publication_state']);
            $invalidPayload['field_' . $fieldIdsByKind[$kind]] = $invalid;
            $invalidPayload['title'] = 'Must not persist';
            $invalidPayload['author_name'] = 'Must not persist';
            $beforeInvalid = $this->snapshot($database);

            try {

                $lifecycle->save(7, $id, CmsContentInput::fromEditor($invalidPayload), RecordData::fromEditor($invalidPayload));
                self::fail('Invalid value accepted: ' . $kind);
            } catch (DefinitionValidationException $exception) {
                self::assertArrayHasKey('field_' . $fieldIdsByKind[$kind], $exception->errors());
                self::assertSame($beforeInvalid, $this->snapshot($database));
                self::assertSame($auditCount, $database->table('system_audit_log')->countAllResults());
            }
        }
    }

    /**
     * Protects shared required values when saving another locale
     */
    public function testPreservesRequiredSharedValuesAcrossTranslations(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $fieldIdsByKind = [];

        foreach (['text' => 1, 'integer' => 0] as $kind => $localized) {
            $fieldIdsByKind[$kind] = $definitions->saveField($typeId, null, [
                'name' => $kind,
                'code' => $kind,
                'kind' => $kind,
                'row_id' => $rowId,
                'required' => 1,
                'localized' => $localized,
            ]);
        }

        $values = new RecordValues(
            $module,
            $definitions,
            new RecordModel($database, $fieldTypes),
            $fieldTypes,
            $validation,
            new AuthorizationService(self::createStub(CurrentPrincipalProviderInterface::class), $database),
        );

        $id = $lifecycle->createDraft(7, 'cs');
        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $fieldIdsByKind['text'] => 'Text',
            'field_' . $fieldIdsByKind['integer'] => '0',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));
        $english = [
            'locale' => 'en',
            'title' => 'English draft',
            'field_' . $fieldIdsByKind['integer'] => '',
        ];

        try {

            $lifecycle->save(7, $id, CmsContentInput::fromEditor($english), RecordData::fromEditor($english));
            self::fail('Published global required value lost');
        } catch (DefinitionValidationException) {
            self::assertNull((new RecordModel($database, $fieldTypes))->translationId($id, 'en'));
        }

        $english['field_' . $fieldIdsByKind['integer']] = '4';

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($english), RecordData::fromEditor($english));
        $integerValue = $values->editorValues($id, 'cs')['field_' . $fieldIdsByKind['integer']];

        self::assertIsScalar($integerValue);
        self::assertSame('4', (string) $integerValue);
        self::assertSame('Text', $values->editorValues($id, 'cs')['field_' . $fieldIdsByKind['text']]);
        self::assertSame('', $values->editorValues($id, 'en')['field_' . $fieldIdsByKind['text']]);
    }

    /**
     * Rejects reads and deletion through a different type
     */
    public function testRejectsForeignTypeReadsAndDeletion(): void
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
        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $otherRead = new CmsContentReadModel($database, $otherModule->contentDefinition());

        self::assertNull($otherRead->findForEditor($id));
        self::assertNull($otherRead->translation($id, 'cs'));
        self::assertNull($otherRead->ownerId($id));

        try {
            $this->getEnvironment()->createLifecycle($otherModule, new AuditLogService($database))->delete(7, $id);
            self::fail('Foreign type deletion accepted');
        } catch (DomainException) {
            self::assertNull($this->row($database->table('cms_content_record')->where('id', $id)->first())['deleted_at']);
        }
    }

    /**
     * Rolls back root, translation, scalar values and audit on writer failure
     */
    public function testRollsBackContentAndValuesWhenAuditFails(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $integerFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Integer',
            'code' => 'integer',
            'kind' => 'integer',
            'row_id' => $rowId,
            'localized' => 0,
            'required' => 1,
        ]);
        $decimalFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Decimal',
            'code' => 'decimal',
            'kind' => 'decimal',
            'row_id' => $rowId,
            'localized' => 1,
            'required' => 1,
            'decimal_places' => 8,
        ]);

        $values = new RecordValues(
            $module,
            $definitions,
            new RecordModel($database, $fieldTypes),
            $fieldTypes,
            $validation,
            new AuthorizationService(self::createStub(CurrentPrincipalProviderInterface::class), $database),
        );

        $id = $lifecycle->createDraft(7, 'cs');
        $payload = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '1',
            'page_title' => 'SEO',
            'meta_description' => 'Description',
        ];

        $payload['field_' . $integerFieldId] = '0';
        $payload['field_' . $decimalFieldId] = '1234567890123456.12345678';

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($payload), RecordData::fromEditor($payload));
        $failingAuditWriter = new class implements AuditLogWriterInterface {
            public function record(DomainEvent $event, AuditActor $actor): void
            {
                throw new RuntimeException('Audit failure');
            }
        };
        $snapshotBeforeFailedSave = $this->snapshot($database);
        $valuesBeforeFailedSave = $values->editorValues($id, 'cs');
        $invalidPayload = $payload;
        $invalidPayload['publication_state'] = '2';
        $invalidPayload['title'] = 'Should rollback';
        $invalidPayload['field_' . $decimalFieldId] = '2.01';
        $invalidPayload['field_' . $integerFieldId] = '8';
        $auditCount = $database->table('system_audit_log')->countAllResults();

        try {
            $this->getEnvironment()->createLifecycle(
                $module,
                $failingAuditWriter,
            )->save(7, $id, CmsContentInput::fromEditor($invalidPayload), RecordData::fromEditor($invalidPayload));
            self::fail('Audit failure accepted');
        } catch (RuntimeException $exception) {
            self::assertSame('Audit failure', $exception->getMessage());
        }

        self::assertSame($snapshotBeforeFailedSave, $this->snapshot($database));
        self::assertSame($valuesBeforeFailedSave, $values->editorValues($id, 'cs'));
        self::assertSame(
            'Integration record',
            $this->row($database->table('cms_content_record_translation')->where('record_id', $id)->where('locale', 'cs')->first())['title'],
        );

        self::assertSame($auditCount, $database->table('system_audit_log')->countAllResults());
    }

    /**
     * Hides soft-deleted records from the grid and restores a draft
     */
    public function testRestoresDeletedRecordAsDraft(): void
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
            'title' => 'Published',
            'publication_state' => '2',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $grid = new CmsContentDataGrid($database, $module->contentDefinition());
        $query = new DataGridQuery(1, 25, 'title', 'asc', '', []);
        $lifecycle->delete(7, $id);

        self::assertSame(0, $grid->listForDataGrid($query, 'cs')->total());

        $lifecycle->restore(7, $id);

        self::assertSame('1', (string) $this->row($database->table('cms_content_record_translation')->where('record_id', $id)->where('locale', 'cs')->first())['publication_state']);
    }

    /**
     * Enforces uniqueness and type and storage ownership in MySQL
     */
    public function testDatabaseRejectsInvalidScalarValueOwnership(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $fieldIdsByKind = [];

        foreach ($fieldTypes->codes() as $index => $kind) {
            if ($kind === 'relation') {
                continue;
            }

            $type = $fieldTypes->get($kind);

            if ($type->storage() === null) {
                continue;
            }

            $input = [
                'name' => $kind,
                'code' => $kind,
                'kind' => $kind,
                'decimal_places' => '8',
                'default_value' => '',
                'options' => [['code' => 'first','name' => 'First'], ['code' => 'second','name' => 'Second']],
            ];
            $validated = $type->validate($input, $validation);
            $fieldIdsByKind[$kind] = $definitions->saveField(
                $typeId,
                null,
                [
                    'name' => $kind,
                    'code' => $kind,
                    'kind' => $kind,
                    'row_id' => $rowId,
                    'span' => 12,
                    'required' => 1,
                    'localized' => $kind === 'integer' ? 0 : 1,
                    'sort_order' => $index,
                ] + $validated['values'],
            );
            $definitions->saveOptions($fieldIdsByKind[$kind], $validated['options']);
        }

        $values = new RecordValues(
            $module,
            $definitions,
            new RecordModel($database, $fieldTypes),
            $fieldTypes,
            $validation,
            new AuthorizationService(self::createStub(CurrentPrincipalProviderInterface::class), $database),
        );

        $id = $lifecycle->createDraft(7, 'cs');
        $payload = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'page_title' => 'SEO',
            'meta_description' => 'Description',
        ];

        foreach ([
            'text' => 'Text',
            'textarea' => "First\nSecond",
            'richtext' => '<p>Rich <strong>text</strong></p>',
            'integer' => '0',
            'decimal' => '1234567890123456.12345678',
            'boolean' => '0',
            'date' => '2028-02-29',
            'datetime' => '2028-02-29T12:34',
            'select' => 'first',
        ] as $kind => $value) {
            $payload['field_' . $fieldIdsByKind[$kind]] = $value;
        }

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($payload), RecordData::fromEditor($payload));
        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $translationId = (new RecordModel($database, $fieldTypes))->translationId($id, 'cs');

        foreach ([
            [
                'record_id' => $id,
                'type_id' => $typeId,
                'field_id' => $fieldIdsByKind['text'],
                'translation_id' => $translationId,
                'value_text' => 'Duplicate',
            ],
            [
                'record_id' => $id,
                'type_id' => $otherTypeId,
                'field_id' => $fieldIdsByKind['text'],
                'translation_id' => $translationId,
                'value_text' => 'Wrong type',
            ],
            [
                'record_id' => $id,
                'type_id' => $typeId,
                'field_id' => $fieldIdsByKind['integer'],
                'translation_id' => $translationId,
                'value_option' => $definitions->options($fieldIdsByKind['select'])[0]['id'],
            ],
        ] as $invalidRow) {
            try {
                $database->table('cms_content_record_translation_value')->insert($invalidRow);
                self::fail('Invalid relational value accepted');
            } catch (DatabaseException $exception) {
                self::assertStringContainsString('Database query failed', $exception->getMessage());
            }
        }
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
