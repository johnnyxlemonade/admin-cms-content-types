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

use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeSortOrder;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies historical and current Content Types schema contracts
 */
final class ContentTypeMigrationIntegrationTest extends TestCase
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
     * Backfills stable ordering without breaking the pre-migration catalog
     */
    public function testBackfillsSortOrderForLegacyTypes(): void
    {
        $this->getEnvironment()->migrate(false);
        $database = $this->getEnvironment()->getDatabase();
        $schema = $this->getEnvironment()->getSchema();
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $database->table('cms_content_type')->insert(['code' => 'legacy_first', 'name' => 'Legacy first']);
        $legacyFirstId = (int) $database->lastInsertId();
        $database->table('cms_content_type')->insert(['code' => 'legacy_second', 'name' => 'Legacy second']);
        $legacySecondId = (int) $database->lastInsertId();
        $preMigrationModules = (new RecordModel($database, $fieldTypes))->modules();

        self::assertSame(
            [$legacyFirstId, $legacySecondId],
            array_map(static fn(RecordModule $module): int => $module->id(), $preMigrationModules),
        );

        (new AddContentTypeSortOrder($database))->up($schema);
        $legacyTypes = $database->table('cms_content_type')->orderBy('sort_order')->orderBy('id')->getArray();

        self::assertSame(
            [$legacyFirstId, $legacySecondId],
            array_map(static fn(array $type): int => (int) $type['id'], $legacyTypes),
        );

        self::assertSame([0, 1], array_map(static fn(array $type): int => (int) $type['sort_order'], $legacyTypes));
    }

    /**
     * Keeps dynamic content in fields instead of system body columns
     */
    public function testCreatesRecordsWithoutSystemBodyColumns(): void
    {
        $this->getEnvironment()->migrate();
        $database = $this->getEnvironment()->getDatabase();
        $bodyColumns = $database->select(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_content_record_translation' AND COLUMN_NAME IN ('summary', 'content')",
        );

        self::assertSame([], $bodyColumns);
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
