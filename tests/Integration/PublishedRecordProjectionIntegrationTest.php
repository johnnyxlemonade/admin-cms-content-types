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

use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordProjection;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordReference;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Database\Instrumentation\Internal\DatabaseMeasurements;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies lightweight references and sitemap projection contracts
 */
final class PublishedRecordProjectionIntegrationTest extends TestCase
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

    public function testLimitedListingUsesOneQueryForVisibleBaseRows(): void
    {
        $environment = $this->getEnvironment();
        $definitions = new DefinitionModel($environment->getDatabase());
        $typeId = $definitions->createType(['code' => 'bulletin', 'name' => 'Bulletin', 'enabled' => 1]);
        $lifecycle = $environment->createLifecycle(new RecordModule($typeId, 'Bulletin', 'bulletin', true));

        $publishedIds = [];
        foreach (['First', 'Second'] as $title) {
            $id = $lifecycle->createDraft(7, 'cs');
            $input = ['locale' => 'cs', 'title' => $title, 'publication_state' => '2'];
            $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));
            $publishedIds[] = $id;
        }
        $lifecycle->createDraft(7, 'cs');

        $reader = $environment->createPublicReader();
        $locale = PublicLocaleResolution::route('cs', 'cs', '');
        $reader->selectIds('bulletin', $locale);
        $environment->getInstrumentation()->collect(static function (DatabaseMeasurements $measurements) use ($reader, $locale, $publishedIds): void {
            $items = $reader->items('bulletin', $locale, new PublishedRecordProjection([]), limit: 1);
            self::assertCount(1, $items);
            self::assertSame($publishedIds[1], $items[0]->getId());
            self::assertSame('Second', $items[0]->getTitle());
            self::assertSame(1, $measurements->queryCount());
        });
    }

    /**
     * Builds sitemap entries with two selection queries after metadata is loaded
     */
    public function testSitemapUsesLightweightProjection(): void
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

        $instrumentation = $this->getEnvironment()->getInstrumentation();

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

        $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $public = $this->getEnvironment()->createPublicReader();
        $publicRecord = $public->record('integration', $id, $publicCs);

        self::assertNotNull($publicRecord);

        $sitemapEntries = $instrumentation->collect(static function (DatabaseMeasurements $measurements) use (
            $public,
            $publicCs,
        ): array {
            $entries = iterator_to_array($public->sitemapEntries($publicCs));

            self::assertSame(2, $measurements->queryCount());

            return $entries;
        });

        self::assertContains(
            $publicRecord->getPublicUrl(),
            array_map(static fn($entry): string => $entry->getPublicUrl(), $sitemapEntries),
        );
        $recordEntry = array_values(array_filter(
            $sitemapEntries,
            static fn($entry): bool => $entry->getPublicUrl() === $publicRecord->getPublicUrl(),
        ))[0];

        self::assertSame('integration', $recordEntry->getTypeCode());
        self::assertInstanceOf(\DateTimeImmutable::class, $recordEntry->getUpdatedAt());
    }

    /**
     * Uses the latest content or route change and omits unavailable routes and locales
     */
    public function testSitemapUsesLatestTimestampAndExcludesDeletedRoutes(): void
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

        $database->statement("UPDATE cms_content_record SET updated_at = '2030-01-01 00:00:00' WHERE id = ?", [$id]);
        $database->statement(
            "UPDATE cms_content_record_translation SET updated_at = '2031-01-01 00:00:00' WHERE record_id = ? AND locale = 'cs'",
            [$id],
        );
        $database->statement(
            "UPDATE cms_route SET updated_at = '2032-01-01 00:00:00' WHERE module_code = ? AND entity_id = ? AND locale = 'cs'",
            [$module->code(), $id],
        );
        $updatedEntry = array_values(array_filter(
            iterator_to_array($public->sitemapEntries($publicCs)),
            static fn($entry): bool => $entry->getPublicUrl() === $publicRecord->getPublicUrl(),
        ))[0];

        self::assertSame('2032-01-01', $updatedEntry->getUpdatedAt()->format('Y-m-d'));

        $database->statement(
            "UPDATE cms_route SET deleted_at = '2032-01-02 00:00:00' WHERE module_code = ? AND entity_id = ? AND locale = 'cs'",
            [$module->code(), $id],
        );

        self::assertNotContains(
            $publicRecord->getPublicUrl(),
            array_map(
                static fn($entry): string => $entry->getPublicUrl(),
                iterator_to_array($public->sitemapEntries($publicCs)),
            ),
        );
        $database->statement(
            "UPDATE cms_route SET deleted_at = NULL WHERE module_code = ? AND entity_id = ? AND locale = 'cs'",
            [$module->code(), $id],
        );

        self::assertSame([], iterator_to_array($public->sitemapEntries($publicEn)));
    }

    /**
     * Projects scalar labels and option group codes with canonical URLs
     */
    public function testProjectsReferenceLabelSortAndOptionGroup(): void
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

        $publicRecord = $public->record('integration', $id, $publicCs);

        self::assertNotNull($publicRecord);

        $references = $public->references('integration', $publicCs, 'text', 'integer', 'select');
        $reference = array_values(array_filter(
            $references,
            static fn(PublishedRecordReference $item): bool => $item->getId() === $id,
        ))[0];

        self::assertSame('Integration record', $reference->getTitle());
        self::assertSame('Text', $reference->getLabel());
        self::assertSame($publicRecord->getPublicUrl(), $reference->getPublicUrl());
        self::assertSame('first', $reference->getGroup());
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
