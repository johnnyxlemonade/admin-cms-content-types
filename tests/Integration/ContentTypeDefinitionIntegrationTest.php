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
use Lemonade\Admin\Cms\Content\CmsContentDataGrid;
use Lemonade\Admin\DataGrid\Query\DataGridQuery;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies type ordering, availability and scoped locales
 */
final class ContentTypeDefinitionIntegrationTest extends TestCase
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
     * Preserves ordering defaults, stable ties and disabled definitions
     */
    public function testOrdersTypesAndRetainsDisabledDefinitions(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);

        self::assertSame(0, (int) $this->row($definitions->type($typeId))['sort_order']);
        self::assertSame(1, (int) $this->row($definitions->type($otherTypeId))['sort_order']);

        $definitions->updateType($typeId, ['sort_order' => 5], (int) $this->row($definitions->type($typeId))['revision']);
        $orderedModules = (new RecordModel($database, $fieldTypes))->modules();

        self::assertSame(
            [$otherTypeId, $typeId],
            array_map(static fn(RecordModule $module): int => $module->id(), $orderedModules),
        );

        $definitions->updateType($otherTypeId, ['sort_order' => 5], (int) $this->row($definitions->type($otherTypeId))['revision']);
        $tiedModules = (new RecordModel($database, $fieldTypes))->modules();

        self::assertSame([$typeId, $otherTypeId], array_map(static fn(RecordModule $module): int => $module->id(), $tiedModules));

        $definitions->updateType($otherTypeId, ['enabled' => 0], (int) $this->row($definitions->type($otherTypeId))['revision']);
        $disabledModules = (new RecordModel($database, $fieldTypes))->modules();

        self::assertFalse($disabledModules[1]->enabled());

        $definitions->updateType($typeId, ['sort_order' => 0], (int) $this->row($definitions->type($typeId))['revision']);
        $definitions->updateType(
            $otherTypeId,
            ['sort_order' => 1, 'enabled' => 1],
            (int) $this->row($definitions->type($otherTypeId))['revision'],
        );

        self::assertSame(
            0,
            (int) $this->row($database->table('cms_content_type')->where('id', $typeId)->first())['thumbnail_enabled'],
        );
    }

    /**
     * Keeps existing Admin content while preventing new drafts
     */
    public function testDisablingTypePreventsDraftCreation(): void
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
        $definitions->updateType($typeId, ['enabled' => 0], 1);

        try {
            $lifecycle->createDraft(7, 'cs');
            self::fail('Disabled type allowed creation');
        } catch (DomainException $exception) {
            self::assertSame('records.validation.type_disabled', $exception->getMessage());
        }
        self::assertSame(1, $database->table('cms_content_record')->countAllResults());
        self::assertNotNull((new CmsContentReadModel($database, $module->contentDefinition()))->findForEditor($id));
    }

    /**
     * Scopes Admin locales to content of the selected type
     */
    public function testListsLocalesPerTypeIncludingInactiveContentLocale(): void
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

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $lifecycle->createDraft(7, 'cs');
        $this->getEnvironment()->createLifecycle($otherModule)->createDraft(7, 'de');
        $database->table('system_language')->where('code', 'de')->set(['enabled' => 0])->update();
        $ownRead = new CmsContentReadModel($database, $module->contentDefinition());
        $otherRead = new CmsContentReadModel($database, $otherModule->contentDefinition());

        self::assertNotContains('de', array_column($ownRead->dataGridLocales(), 'code'));
        self::assertContains('de', array_column($otherRead->dataGridLocales(), 'code'));

        $grid = new CmsContentDataGrid($database, $module->contentDefinition());

        self::assertSame(1, $grid->listForDataGrid(new DataGridQuery(1, 25, 'title', 'asc', '', []), 'cs')->total());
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
