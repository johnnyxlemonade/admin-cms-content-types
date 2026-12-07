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

namespace Lemonade\Cms\ContentTypes\Tests\Unit;

use Lemonade\Admin\Editor\Exception\EditorCapabilityException;
use Lemonade\Admin\Editor\Exception\EditorEntityNotFoundException;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies definition mutations, validation, authorization and audit orchestration
 */
final class DefinitionServiceTest extends DefinitionServiceTestCase
{
    /**
     * Provides persisted states that already match the requested deletion operation
     *
     * @return iterable<string,array{int,string|null,bool}>
     */
    public static function unchangedDeletionStates(): iterable
    {
        yield 'already deleted' => [0, '2026-11-06 12:00:00', true];
        yield 'already restored' => [1, null, false];
    }

    /**
     * Provides independent operation scenarios
     *
     * @return iterable<string,array{'load'|'save'|'enable'}>
     */
    public static function deletedTypeOperations(): iterable
    {
        yield 'load' => ['load'];
        yield 'save' => ['save'];
        yield 'enable' => ['enable'];
    }

    /**
     * Provides independent identity scenarios
     *
     * @return iterable<string,array{int|null}>
     */
    public static function definitionIdentities(): iterable
    {
        yield 'create' => [null];
        yield 'update' => [7];
    }

    /**
     * Rejects a blank description before persistence on both create and update
     */
    #[DataProvider('definitionIdentities')]
    public function testDescriptionIsRequiredForCreationAndUpdate(?int $id): void
    {
        $input = $this->input(fieldId: $id === null ? null : 8, rowId: $id === null ? null : 9);
        $input['description'] = '   ';

        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: $id === null ? null : [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );

        try {
            $service->save($id, $input);
            self::fail('Missing description was accepted.');
        } catch (DefinitionValidationException $exception) {
            self::assertArrayHasKey('description', $exception->errors());
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Emits one creation event for the definition and its field writes
     */
    public function testCreateTypeAndFieldAreAuditedTogether(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
        );

        $typeId = $service->save(null, $this->input());

        self::assertSame(41, $typeId);
        self::assertCount(1, $this->audits);
        self::assertSame('cms.content-types.created', $this->audits[0]->code());
        self::assertStringContainsString('cms_content_type', $this->writes[0]['sql']);
        self::assertNotEmpty(array_filter(
            $this->writes,
            static fn(array $write): bool => str_contains($write['sql'], 'INSERT INTO cms_content_field '),
        ));
    }

    /**
     * Persists media switches while preserving uploaded files
     */
    public function testMediaSwitchesAreSavedWithoutDeletingFiles(): void
    {
        $input = $this->input(fieldId: 8, rowId: 9);
        $input['thumbnail_enabled'] = '1';
        $input['gallery_enabled'] = '0';
        $input['attachments_enabled'] = '1';
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );

        $service->save(7, $input);

        $typeWrites = array_values(array_filter(
            $this->writes,
            static fn(array $write): bool => str_starts_with($write['sql'], 'UPDATE cms_content_type SET'),
        ));
        self::assertCount(1, $typeWrites);
        self::assertStringContainsString('thumbnail_enabled = ?', $typeWrites[0]['sql']);
        self::assertStringContainsString('gallery_enabled = ?', $typeWrites[0]['sql']);
        self::assertStringContainsString('attachments_enabled = ?', $typeWrites[0]['sql']);
        self::assertSame([], array_filter(
            $this->writes,
            static fn(array $write): bool => str_contains($write['sql'], 'system_file'),
        ));
    }

    /**
     * Persists navigation order alongside the type definition
     */
    public function testMenuOrderIsSavedAsDefinitionProperty(): void
    {
        $input = $this->input(fieldId: 8, rowId: 9);
        $input['sort_order'] = 12;

        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );

        $service->save(7, $input);

        $typeWrites = array_values(array_filter(
            $this->writes,
            static fn(array $write): bool => str_starts_with($write['sql'], 'UPDATE cms_content_type SET'),
        ));
        self::assertCount(1, $typeWrites);
        self::assertStringContainsString('sort_order = ?', $typeWrites[0]['sql']);
        self::assertIsArray($typeWrites[0]['bindings']);
        self::assertContains(12, $typeWrites[0]['bindings']);
    }

    /**
     * Allows presentation changes without replacing stored field identities
     */
    public function testUpdateKeepsIdentitiesAndAllowsLabelsHelpAndOrder(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );
        $input = $this->input(fieldId: 8, rowId: 9);
        $input['name'] = 'New title';
        $definition = json_decode($input['definition'], true, 512, JSON_THROW_ON_ERROR);
        $definition['fields'][0]['name'] = 'New label';
        $definition['fields'][0]['help'] = 'Help';
        $input['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);

        $typeId = $service->save(7, $input);

        self::assertSame(7, $typeId);
        self::assertSame('cms.content-types.updated', $this->audits[0]->code());
        self::assertNotEmpty(array_filter(
            $this->writes,
            static fn(array $write): bool => str_contains($write['sql'], 'UPDATE cms_content_field SET')
                && in_array('New label', $write['bindings'] === false ? [] : $write['bindings'], true),
        ));
        self::assertEmpty(array_filter(
            $this->writes,
            static fn(array $write): bool => str_starts_with($write['sql'], 'DELETE FROM cms_content_field '),
        ));
    }

    /**
     * Archives a removed layout field without deleting its stored definition
     */
    public function testArchiveDoesNotDeleteStoredField(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );
        $input = $this->input(fieldId: 8, rowId: 9);
        $definition = json_decode($input['definition'], true, 512, JSON_THROW_ON_ERROR);
        $definition['fields'][0]['archived'] = true;
        $definition['rows'] = [];
        $input['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);

        $service->save(7, $input);

        self::assertEmpty(array_filter(
            $this->writes,
            static fn(array $write): bool => str_starts_with($write['sql'], 'DELETE FROM cms_content_field '),
        ));
        self::assertNotEmpty(array_filter($this->writes, static fn(array $write): bool => str_contains($write['sql'], 'archived_at = ?')));
    }

    /**
     * Provides prohibited definition mutations
     *
     * @return iterable<string,array{string}>
     */
    public static function unsafeChanges(): iterable
    {
        foreach (['type_code', 'field_code', 'kind', 'missing', 'foreign_id', 'foreign_row', 'duplicate_code', 'duplicate_placement', 'too_wide', 'stale'] as $change) {
            yield $change => [$change];
        }
    }

    /**
     * Rejects incompatible definition input before any write or audit
     */
    #[DataProvider('unsafeChanges')]
    public function testUnsafeChangeIsRejectedBeforeWrites(string $change): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );
        $input = $this->input(fieldId: 8, rowId: 9);
        $definition = json_decode($input['definition'], true, 512, JSON_THROW_ON_ERROR);

        switch ($change) {
            case 'type_code':
                $input['code'] = 'other';
                break;
            case 'field_code':
                $definition['fields'][0]['code'] = 'other';
                break;
            case 'kind':
                $definition['fields'][0]['kind'] = 'decimal';
                break;
            case 'missing':
                $definition['fields'] = [];
                $definition['rows'] = [];
                break;
            case 'foreign_id':
                $definition['fields'][0]['id'] = 99;
                break;
            case 'foreign_row':
                $definition['rows'][0]['id'] = 99;
                break;
            case 'duplicate_code':
                $definition['fields'][] = ['key' => 'new', 'name' => 'Duplicate', 'code' => 'field', 'kind' => 'text'];
                break;
            case 'duplicate_placement':
                $definition['rows'][] = ['columns' => [['field' => 'f8', 'span' => 12]]];
                break;
            case 'too_wide':
                $definition['rows'][0]['columns'][0]['span'] = 13;
                break;
            case 'stale':
                $input['revision'] = 0;
                break;
        }
        $input['definition'] = json_encode($definition, JSON_THROW_ON_ERROR);

        try {
            $service->save(7, $input);
            self::fail('Unsafe change was accepted.');
        } catch (DefinitionValidationException) {
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Requires definition management permission before creation
     */
    public function testMissingManagePermissionRejectsMutation(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view'],
        );

        $this->expectException(EditorCapabilityException::class);

        try {
            $service->save(null, $this->input());
        } finally {
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Leaves storage and audit unchanged when availability already matches
     */
    public function testSettingCurrentStateIsNoOp(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );

        $service->setEnabled(7, true);

        self::assertSame([], $this->writes);
        self::assertSame([], $this->audits);
    }

    /**
     * Rejects availability changes from a read-only principal
     */
    public function testAvailabilityChangeRequiresManagement(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );

        $this->expectException(EditorCapabilityException::class);

        try {
            $service->setEnabled(7, false);
        } finally {
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Rejects unavailable identities without writing or auditing
     */
    public function testAvailabilityChangeRejectsMissingType(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
        );

        $this->expectException(EditorEntityNotFoundException::class);

        try {
            $service->setEnabled(7, false);
        } finally {
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Leaves storage and audit unchanged when deletion state already matches
     */
    #[DataProvider('unchangedDeletionStates')]
    public function testRepeatedDeleteAndRestoreAreNoOps(int $enabled, ?string $deletedAt, bool $delete): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => $enabled, 'deleted_at' => $deletedAt,
            ],
        );

        $service->setDeleted(7, $delete);

        self::assertSame([], $this->writes);
        self::assertSame([], $this->audits);
    }

    /**
     * Prevents loading, editing and activating a deleted definition
     *
     * @param 'load'|'save'|'enable' $operation
     */
    #[DataProvider('deletedTypeOperations')]
    public function testDeletedTypeRejectsEditingAndActivation(string $operation): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 0, 'deleted_at' => '2026-11-06 12:00:00',
            ],
            fields: [['id' => 8, 'code' => 'field', 'kind' => 'text', 'localized' => 0, 'archived_at' => null]],
            layoutRows: [['id' => 9]],
        );

        try {
            match ($operation) {
                'load' => $service->detail(7),
                'save' => $service->save(7, $this->input(fieldId: 8, rowId: 9)),
                'enable' => $service->setEnabled(7, true),
            };
            self::fail('Deleted type was editable.');
        } catch (EditorEntityNotFoundException) {
            self::assertSame([], $this->writes);
            self::assertSame([], $this->audits);
        }
    }

    /**
     * Disables only the type and records its identity in the audit
     */
    public function testDisableOnlyChangesTypeAndAudits(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );

        $service->setEnabled(7, false);

        self::assertCount(1, $this->writes);
        self::assertStringContainsString('UPDATE cms_content_type SET enabled = ?, revision = ?, updated_at = ?', $this->writes[0]['sql']);
        self::assertIsArray($this->writes[0]['bindings']);
        self::assertSame([0, 2], array_slice($this->writes[0]['bindings'], 0, 2));
        self::assertCount(1, $this->audits);
        self::assertSame('cms.content-types.disabled', $this->audits[0]->code());
        self::assertSame('7', $this->audits[0]->entityKey());
    }

    /**
     * Enables the type and emits the availability event
     */
    public function testEnableRestoresAvailabilityAndAudits(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 0, 'deleted_at' => null,
            ],
        );

        $service->setEnabled(7, true);

        self::assertCount(1, $this->writes);
        self::assertIsArray($this->writes[0]['bindings']);
        self::assertSame([1, 2], array_slice($this->writes[0]['bindings'], 0, 2));
        self::assertSame('cms.content-types.enabled', $this->audits[0]->code());
    }

    /**
     * Soft deletes the type without deleting its definition
     */
    public function testDeletePreservesDefinitionAndAudits(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 1, 'deleted_at' => null,
            ],
        );

        $service->setDeleted(7, true);

        self::assertCount(1, $this->writes);
        self::assertStringContainsString('UPDATE cms_content_type SET deleted_at = ?, enabled = ?, revision = ?', $this->writes[0]['sql']);
        self::assertIsArray($this->writes[0]['bindings']);
        self::assertSame([0, 2], array_slice($this->writes[0]['bindings'], 1, 2));
        self::assertSame('cms.content-types.deleted', $this->audits[0]->code());
        self::assertSame('7', $this->audits[0]->entityKey());
    }

    /**
     * Restores the type while keeping it disabled
     */
    public function testRestoreKeepsTypeInactiveAndAudits(): void
    {
        $service = $this->createService(
            permissions: ['cms.content-types.view', 'cms.content-types.manage_definitions'],
            type: [
                'id' => 7, 'code' => 'type', 'name' => 'Type', 'sort_order' => 3, 'revision' => 1,
                'enabled' => 0, 'deleted_at' => '2026-11-06 12:00:00',
            ],
        );

        $service->setDeleted(7, false);

        self::assertCount(1, $this->writes);
        self::assertIsArray($this->writes[0]['bindings']);
        self::assertSame([null, 0, 2], array_slice($this->writes[0]['bindings'], 0, 3));
        self::assertSame('cms.content-types.restored', $this->audits[0]->code());
    }

    /**
     * Encodes the smallest editable definition with optional persisted identities
     *
     * @return array{name:string,code:string,description:string,sort_order:int,enabled:int,revision:int,definition:string}
     */
    private function input(?int $fieldId = null, ?int $rowId = null): array
    {
        $field = ['key' => 'f8', 'name' => 'Field', 'code' => 'field', 'kind' => 'text'];
        $row = ['columns' => [['field' => 'f8', 'span' => 12]]];

        if ($fieldId !== null) {
            $field['id'] = $fieldId;
        }

        if ($rowId !== null) {
            $row['id'] = $rowId;
        }

        return [
            'name' => 'Type',
            'code' => 'type',
            'description' => 'Test content type',
            'sort_order' => 3,
            'enabled' => 1,
            'revision' => 1,
            'definition' => json_encode(['fields' => [$field], 'rows' => [$row], 'tabs' => []], JSON_THROW_ON_ERROR),
        ];
    }
}
