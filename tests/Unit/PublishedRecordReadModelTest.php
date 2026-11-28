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

use Lemonade\Admin\File\FileReadModel;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordReadModel;
use Lemonade\Cms\Routing\Cms\PublicCmsUrlBuilder;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Cms\Routing\Module\PublicModuleStateResolverInterface;
use Lemonade\Framework\Database\Connection\ConnectionInterface;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\DatabaseDriverInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the shared availability boundary of the public read facade
 */
final class PublishedRecordReadModelTest extends TestCase
{
    /**
     * Disabled module reads preserve empty result shapes without resolving type metadata or querying SQL
     */
    public function testUnavailableModuleDoesNotReadDefinitionsOrRecords(): void
    {
        $driver = self::createMock(DatabaseDriverInterface::class);
        $driver->expects(self::never())->method('query');
        $database = new Database(self::createStub(ConnectionInterface::class), $driver);
        $fieldTypes = new FieldTypeRegistry([]);

        $modules = self::createStub(PublicModuleStateResolverInterface::class);
        $modules->method('isDiscoveredInstalledAndEnabled')->willReturn(false);

        $reader = new PublishedRecordReadModel(
            database: $database,
            records: new RecordModel($database, $fieldTypes),
            definitions: new DefinitionModel($database),
            fieldTypes: $fieldTypes,
            files: new FileReadModel($driver),
            urls: new PublicCmsUrlBuilder(),
            modules: $modules,
        );
        $locale = PublicLocaleResolution::route('cs', 'cs', '');

        self::assertNull($reader->record('unknown', 1, $locale));

        $page = $reader->collection('unknown', $locale, page: 2, perPage: 5);
        self::assertSame([], $page->getItems());
        self::assertSame(0, $page->getTotal());
        self::assertSame(2, $page->getPage());
        self::assertSame(5, $page->getPerPage());

        self::assertSame([], $reader->selectIds('unknown', $locale));
        self::assertSame(['unknown' => []], $reader->recordsForTypes(['unknown' => [1]], $locale));
        self::assertSame([], $reader->others('unknown', 1, $locale));
        self::assertFalse($reader->isPublicInAnyLocale('unknown', 1));
        self::assertSame([], $reader->references('unknown', $locale, 'label'));
        self::assertSame([], iterator_to_array($reader->sitemapEntries($locale)));

        self::assertSame([], $reader->related('unknown', 1, 'related', $locale));
        self::assertSame([1 => []], $reader->relatedForRecords('unknown', [1], 'related', $locale));
        self::assertSame([1 => []], $reader->relatedIdsForRecords('unknown', [1], 'related', $locale));
        self::assertSame(['related' => [1 => []]], $reader->relatedFieldsForRecords('unknown', [1], ['related'], $locale));
        self::assertSame(['related' => [1 => []]], $reader->relatedFieldIdsForRecords('unknown', [1], ['related'], $locale));
        self::assertSame(
            ['unknown' => ['related' => [1 => []]]],
            $reader->relatedFieldIdsForRecordSets(
                [
                    'unknown' => ['recordIds' => [1], 'fieldCodes' => ['related']],
                ],
                $locale,
            ),
        );
        self::assertSame([], $reader->referencing('unknown', 'related', 1, $locale)->getItems());
        self::assertSame(['unknown' => []], $reader->referencingIdsForTypes(['unknown' => 'related'], 1, $locale));
    }
}
