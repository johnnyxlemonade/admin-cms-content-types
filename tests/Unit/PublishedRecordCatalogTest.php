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

use InvalidArgumentException;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordCatalog;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordFieldDefinition;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\Routing\Module\PublicModuleStateResolverInterface;
use Lemonade\Framework\Database\Connection\ConnectionInterface;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\DatabaseDriverInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies public metadata resolution from an already loaded model catalog
 */
final class PublishedRecordCatalogTest extends TestCase
{
    /**
     * Supplies scenario metadata while forbidding fallback database reads
     *
     * @param list<RecordModule> $types
     * @param array<int,list<array<string,mixed>>> $fieldsByType
     */
    private function createCatalog(array $types, array $fieldsByType = []): PublishedRecordCatalog
    {
        $driver = self::createMock(DatabaseDriverInterface::class);
        $driver->expects(self::never())->method('query');
        $database = new Database(self::createStub(ConnectionInterface::class), $driver);

        $modules = self::createStub(PublicModuleStateResolverInterface::class);
        $modules->method('isDiscoveredInstalledAndEnabled')->willReturn(true);

        $records = new RecordModel($database, new FieldTypeRegistry([]), $types);
        $definitions = new DefinitionModel($database, $fieldsByType);

        return new PublishedRecordCatalog($records, $definitions, $modules);
    }

    /**
     * Disabled definitions remain known while they cannot be selected as enabled relation targets
     */
    public function testDistinguishesKnownTypesFromEnabledTargets(): void
    {
        $catalog = $this->createCatalog([
            new RecordModule(1, 'Articles', 'article', true),
            new RecordModule(2, 'Disabled', 'disabled', false),
        ]);

        self::assertFalse($catalog->getType('disabled')->enabled());
        self::assertNull($catalog->findEnabledType(2));
        self::assertSame($catalog->getType('article'), $catalog->findEnabledType(1));
        self::assertNull($catalog->findEnabledType(999));
    }

    /**
     * An unknown public type code remains a contract error
     */
    public function testRejectsUnknownTypeCodes(): void
    {
        $catalog = $this->createCatalog([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Content Type: unknown');

        $catalog->getType('unknown');
    }

    /**
     * Archived fields are omitted from public definitions and relation resolution
     */
    public function testExcludesArchivedRelationFields(): void
    {
        $catalog = $this->createCatalog(
            [new RecordModule(1, 'Articles', 'article', true)],
            [
                1 => [
                    [
                        'id' => 10,
                        'code' => 'body',
                        'name' => 'Body',
                        'localized' => 1,
                        'kind' => 'text',
                        'archived_at' => null,
                    ],
                    [
                        'id' => 11,
                        'code' => 'related',
                        'name' => 'Related',
                        'localized' => 0,
                        'relation_target_type_id' => 1,
                        'kind' => 'relation',
                        'archived_at' => null,
                    ],
                    [
                        'id' => 12,
                        'code' => 'old_relation',
                        'kind' => 'relation',
                        'archived_at' => '2026-01-01 00:00:00',
                    ],
                ],
            ],
        );

        $type = $catalog->getType('article');

        self::assertSame(
            ['body', 'related'],
            array_map(static fn(PublishedRecordFieldDefinition $field): string => $field->getCode(), $catalog->getFields($type)),
        );
        self::assertSame(11, $catalog->getRelationDefinition($type, 'related')->getFieldId());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown relation field: old_relation');

        $catalog->getRelationDefinition($type, 'old_relation');
    }

    /**
     * A known scalar field cannot be used as a public relation
     */
    public function testRejectsScalarFieldsAsRelations(): void
    {
        $catalog = $this->createCatalog(
            [new RecordModule(1, 'Articles', 'article', true)],
            [1 => [[
                'id' => 10, 'code' => 'body', 'name' => 'Body',
                'localized' => 1, 'kind' => 'text', 'archived_at' => null,
            ]]],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown relation field: body');

        $catalog->getRelationDefinition($catalog->getType('article'), 'body');
    }
}
