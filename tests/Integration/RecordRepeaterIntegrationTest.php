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
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Cms\Routing\Locale\PublicLocaleResolution;
use Lemonade\Framework\Localization\TranslatorInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies localized repeater persistence and definition archival
 */
final class RecordRepeaterIntegrationTest extends TestCase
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
     * Rejects incomplete published items without inserting repeater data
     */
    public function testRejectsMissingRequiredRepeaterChild(): void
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

        $id = $lifecycle->createDraft(7, 'cs');

        $repeaterFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Sections',
                'code' => 'sections',
                'kind' => 'repeater',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 200,
            ],
        );
        $definitions->saveRepeaterFields(
            $repeaterFieldId,
            [
                [
                    'id' => null,
                    'name' => 'Title',
                    'code' => 'title',
                    'kind' => 'text',
                    'required' => 1,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Content',
                    'code' => 'content',
                    'kind' => 'richtext',
                    'required' => 0,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Note',
                    'code' => 'note',
                    'kind' => 'textarea',
                    'required' => 0,
                    'localized' => 0,
                ],
            ],
        );
        $children = array_column($definitions->repeaterFields($repeaterFieldId), null, 'code');
        $titleFieldId = (int) $children['title']['id'];
        $contentFieldId = (int) $children['content']['id'];
        $noteFieldId = (int) $children['note']['id'];
        $repeaterKey = 'field_' . $repeaterFieldId;
        $repeaterLifecycle = $this->getEnvironment()->createLifecycle($module, new AuditLogService($database));
        $czechRepeater = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => ['new_first', 'new_second'],
                'items' => [
                    'new_first' => [
                        'field_' . $titleFieldId => 'První sekce',
                        'field_' . $contentFieldId => '<p>První obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    'new_second' => [
                        'field_' . $titleFieldId => 'Druhá sekce',
                        'field_' . $contentFieldId => '<p>Druhý obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];
        $invalidRepeater = $czechRepeater;
        unset($invalidRepeater[$repeaterKey]['items']['new_first']['field_' . $titleFieldId]);

        try {
            $repeaterLifecycle->save(
                7,
                $id,
                CmsContentInput::fromEditor($invalidRepeater),
                RecordData::fromEditor($invalidRepeater),
            );
            self::fail('Published repeater accepted a missing required child value.');
        } catch (DefinitionValidationException $exception) {
            self::assertArrayHasKey($repeaterKey, $exception->errors());
            self::assertSame(
                0,
                $database->table('cms_content_repeater_item')->where('record_id', $id)->where('field_id', $repeaterFieldId)->countAllResults(),
            );
        }
    }

    /**
     * Preserves item identities and localized values while applying shared item order
     */
    public function testLocalizesAndReordersRepeaterItems(): void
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

        $id = $lifecycle->createDraft(7, 'cs');
        $public = $this->getEnvironment()->createPublicReader();
        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');
        $repeaterFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Sections',
                'code' => 'sections',
                'kind' => 'repeater',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 200,
            ],
        );
        $definitions->saveRepeaterFields(
            $repeaterFieldId,
            [
                [
                    'id' => null,
                    'name' => 'Title',
                    'code' => 'title',
                    'kind' => 'text',
                    'required' => 1,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Content',
                    'code' => 'content',
                    'kind' => 'richtext',
                    'required' => 0,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Note',
                    'code' => 'note',
                    'kind' => 'textarea',
                    'required' => 0,
                    'localized' => 0,
                ],
            ],
        );
        $children = array_column($definitions->repeaterFields($repeaterFieldId), null, 'code');
        $titleFieldId = (int) $children['title']['id'];
        $contentFieldId = (int) $children['content']['id'];
        $noteFieldId = (int) $children['note']['id'];
        $repeaterKey = 'field_' . $repeaterFieldId;
        $repeaterLifecycle = $this->getEnvironment()->createLifecycle($module, new AuditLogService($database));
        $czechRepeater = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => ['new_first', 'new_second'],
                'items' => [
                    'new_first' => [
                        'field_' . $titleFieldId => 'První sekce',
                        'field_' . $contentFieldId => '<p>První obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    'new_second' => [
                        'field_' . $titleFieldId => 'Druhá sekce',
                        'field_' . $contentFieldId => '<p>Druhý obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($czechRepeater), RecordData::fromEditor($czechRepeater));
        $storedItems = $database->table('cms_content_repeater_item')
            ->where('record_id', $id)->where('field_id', $repeaterFieldId)->orderBy('sort_order')->getArray();

        self::assertCount(2, $storedItems);

        $firstItemId = (int) $storedItems[0]['id'];
        $secondItemId = (int) $storedItems[1]['id'];

        $czechRepeater[$repeaterKey] = [
            'order' => [(string) $secondItemId, (string) $firstItemId],
            'items' => [
                (string) $secondItemId => [
                    'id' => (string) $secondItemId,
                    'field_' . $titleFieldId => 'Druhá sekce upravená',
                    'field_' . $contentFieldId => '<p>Druhý obsah upravený</p>',
                    'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                ],
                (string) $firstItemId => [
                    'id' => (string) $firstItemId,
                    'field_' . $titleFieldId => 'První sekce',
                    'field_' . $contentFieldId => '<p>První obsah</p>',
                    'field_' . $noteFieldId => 'Sdílená první poznámka',
                ],
            ],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($czechRepeater), RecordData::fromEditor($czechRepeater));

        self::assertSame(
            [$secondItemId, $firstItemId],
            array_map(
                static fn(array $item): int => (int) $item['id'],
                $database->table('cms_content_repeater_item')->where('record_id', $id)->where('field_id', $repeaterFieldId)->orderBy('sort_order')->getArray(),
            ),
        );

        $englishRepeater = [
            'locale' => 'en',
            'title' => 'English draft',
            'publication_state' => '1',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => [(string) $firstItemId, (string) $secondItemId],
                'items' => [
                    (string) $firstItemId => [
                        'id' => (string) $firstItemId,
                        'field_' . $titleFieldId => 'First section',
                        'field_' . $contentFieldId => '<p>First content</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    (string) $secondItemId => [
                        'id' => (string) $secondItemId,
                        'field_' . $titleFieldId => 'Second section',
                        'field_' . $contentFieldId => '<p>Second content</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($englishRepeater), RecordData::fromEditor($englishRepeater));
        $repeaterDefinition = array_values(array_filter(
            $definitions->fields($typeId),
            static fn(array $field): bool => (int) $field['id'] === $repeaterFieldId,
        ));

        $czechItems = $recordModel->repeaterItemsForRecords([$id], 'cs', $repeaterDefinition)[$id][$repeaterFieldId];
        $englishItems = $recordModel->repeaterItemsForRecords([$id], 'en', $repeaterDefinition)[$id][$repeaterFieldId];

        self::assertSame([$firstItemId, $secondItemId], array_map(static fn($item): int => $item->getId(), $czechItems));
        self::assertSame([$firstItemId, $secondItemId], array_map(static fn($item): int => $item->getId(), $englishItems));
        self::assertSame(
            ['První sekce', 'Druhá sekce upravená'],
            array_map(static fn($item): mixed => $item->getField('title')->getValue(), $czechItems),
        );

        self::assertSame(
            ['First section', 'Second section'],
            array_map(static fn($item): mixed => $item->getField('title')->getValue(), $englishItems),
        );

        self::assertSame('Sdílená první poznámka', $englishItems[0]->getField('note')->getValue());
        self::assertSame(
            8,
            $database->table('cms_content_repeater_item_translation_value')->where('record_id', $id)->countAllResults(),
        );

        $publicRepeated = $public->record('integration', $id, $publicCs)?->getRepeatedField('sections');

        $summaries = $public->summaries('integration', $publicCs, fields: ['sections'], limit: 1);
        self::assertCount(1, $summaries);
        self::assertSame([], $summaries[0]->getFields());
        self::assertEquals($publicRepeated, $summaries[0]->getRepeatedField('sections'));

        self::assertNotNull($publicRepeated);
        self::assertSame([$firstItemId, $secondItemId], array_map(static fn($item): int => $item->getId(), $publicRepeated));
        self::assertSame('První sekce', $publicRepeated[0]->getField('title')->getValue());
    }

    /**
     * Removes an item together with its shared and localized values
     */
    public function testRemovesRepeaterItemsAndTheirValues(): void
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

        $id = $lifecycle->createDraft(7, 'cs');
        $repeaterFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Sections',
                'code' => 'sections',
                'kind' => 'repeater',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 200,
            ],
        );
        $definitions->saveRepeaterFields(
            $repeaterFieldId,
            [
                [
                    'id' => null,
                    'name' => 'Title',
                    'code' => 'title',
                    'kind' => 'text',
                    'required' => 1,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Content',
                    'code' => 'content',
                    'kind' => 'richtext',
                    'required' => 0,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Note',
                    'code' => 'note',
                    'kind' => 'textarea',
                    'required' => 0,
                    'localized' => 0,
                ],
            ],
        );
        $children = array_column($definitions->repeaterFields($repeaterFieldId), null, 'code');
        $titleFieldId = (int) $children['title']['id'];
        $contentFieldId = (int) $children['content']['id'];
        $noteFieldId = (int) $children['note']['id'];
        $repeaterKey = 'field_' . $repeaterFieldId;
        $repeaterLifecycle = $this->getEnvironment()->createLifecycle($module, new AuditLogService($database));
        $czechRepeater = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => ['new_first', 'new_second'],
                'items' => [
                    'new_first' => [
                        'field_' . $titleFieldId => 'První sekce',
                        'field_' . $contentFieldId => '<p>První obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    'new_second' => [
                        'field_' . $titleFieldId => 'Druhá sekce',
                        'field_' . $contentFieldId => '<p>Druhý obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];

        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($czechRepeater), RecordData::fromEditor($czechRepeater));
        $storedItems = $database->table('cms_content_repeater_item')->where('record_id', $id)->orderBy('sort_order')->getArray();
        $firstItemId = (int) $storedItems[0]['id'];
        $secondItemId = (int) $storedItems[1]['id'];
        $englishRepeater = [
            'locale' => 'en',
            'title' => 'English draft',
            'publication_state' => '1',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => [(string) $firstItemId, (string) $secondItemId],
                'items' => [
                    (string) $firstItemId => [
                        'id' => (string) $firstItemId,
                        'field_' . $titleFieldId => 'First section',
                        'field_' . $contentFieldId => '<p>First content</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    (string) $secondItemId => [
                        'id' => (string) $secondItemId,
                        'field_' . $titleFieldId => 'Second section',
                        'field_' . $contentFieldId => '<p>Second content</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($englishRepeater), RecordData::fromEditor($englishRepeater));
        $czechRepeater[$repeaterKey] = [
            'order' => [(string) $firstItemId],
            'items' => [(string) $firstItemId => [
                'id' => (string) $firstItemId,
                'field_' . $titleFieldId => 'První sekce',
                'field_' . $contentFieldId => '<p>První obsah</p>',
                'field_' . $noteFieldId => 'Sdílená první poznámka',
            ]],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($czechRepeater), RecordData::fromEditor($czechRepeater));

        self::assertSame(
            1,
            $database->table('cms_content_repeater_item')->where('record_id', $id)->where('field_id', $repeaterFieldId)->countAllResults(),
        );

        self::assertSame(
            0,
            $database->table('cms_content_repeater_item_translation_value')->where('item_id', $secondItemId)->countAllResults(),
        );

        self::assertSame(
            0,
            $database->table('cms_content_repeater_item_value')->where('item_id', $secondItemId)->countAllResults(),
        );
    }

    /**
     * Retains historical child values while excluding archived definitions from public fields
     */
    public function testArchivesChildDefinitionsWithoutLosingValues(): void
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

        $id = $lifecycle->createDraft(7, 'cs');
        $repeaterFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Sections',
                'code' => 'sections',
                'kind' => 'repeater',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 200,
            ],
        );
        $definitions->saveRepeaterFields(
            $repeaterFieldId,
            [
                [
                    'id' => null,
                    'name' => 'Title',
                    'code' => 'title',
                    'kind' => 'text',
                    'required' => 1,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Content',
                    'code' => 'content',
                    'kind' => 'richtext',
                    'required' => 0,
                    'localized' => 1,
                ],
                [
                    'id' => null,
                    'name' => 'Note',
                    'code' => 'note',
                    'kind' => 'textarea',
                    'required' => 0,
                    'localized' => 0,
                ],
            ],
        );
        $children = array_column($definitions->repeaterFields($repeaterFieldId), null, 'code');
        $titleFieldId = (int) $children['title']['id'];
        $contentFieldId = (int) $children['content']['id'];
        $noteFieldId = (int) $children['note']['id'];
        $repeaterKey = 'field_' . $repeaterFieldId;
        $repeaterLifecycle = $this->getEnvironment()->createLifecycle($module, new AuditLogService($database));
        $czechRepeater = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => ['new_first', 'new_second'],
                'items' => [
                    'new_first' => [
                        'field_' . $titleFieldId => 'První sekce',
                        'field_' . $contentFieldId => '<p>První obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    'new_second' => [
                        'field_' . $titleFieldId => 'Druhá sekce',
                        'field_' . $contentFieldId => '<p>Druhý obsah</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];

        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($czechRepeater), RecordData::fromEditor($czechRepeater));
        $storedItems = $database->table('cms_content_repeater_item')->where('record_id', $id)->orderBy('sort_order')->getArray();
        $firstItemId = (int) $storedItems[0]['id'];
        $secondItemId = (int) $storedItems[1]['id'];
        $englishRepeater = [
            'locale' => 'en',
            'title' => 'English draft',
            'publication_state' => '1',
            $repeaterKey . '_present' => '1',
            $repeaterKey => [
                'order' => [(string) $firstItemId, (string) $secondItemId],
                'items' => [
                    (string) $firstItemId => [
                        'id' => (string) $firstItemId,
                        'field_' . $titleFieldId => 'First section',
                        'field_' . $contentFieldId => '<p>First content</p>',
                        'field_' . $noteFieldId => 'Sdílená první poznámka',
                    ],
                    (string) $secondItemId => [
                        'id' => (string) $secondItemId,
                        'field_' . $titleFieldId => 'Second section',
                        'field_' . $contentFieldId => '<p>Second content</p>',
                        'field_' . $noteFieldId => 'Sdílená druhá poznámka',
                    ],
                ],
            ],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($englishRepeater), RecordData::fromEditor($englishRepeater));
        $czechRepeater[$repeaterKey] = [
            'order' => [(string) $firstItemId],
            'items' => [(string) $firstItemId => [
                'id' => (string) $firstItemId,
                'field_' . $titleFieldId => 'První sekce',
                'field_' . $contentFieldId => '<p>První obsah</p>',
                'field_' . $noteFieldId => 'Sdílená první poznámka',
            ]],
        ];
        $repeaterLifecycle->save(7, $id, CmsContentInput::fromEditor($czechRepeater), RecordData::fromEditor($czechRepeater));
        $definitions->saveRepeaterFields(
            $repeaterFieldId,
            [
                [
                    'id' => $titleFieldId,
                    'name' => 'Heading',
                    'code' => 'title',
                    'kind' => 'text',
                    'required' => 1,
                    'localized' => 1,
                ],
                [
                    'id' => $noteFieldId,
                    'name' => 'Note',
                    'code' => 'note',
                    'kind' => 'textarea',
                    'required' => 0,
                    'localized' => 0,
                ],
            ],
        );

        self::assertNotNull($this->row($database->table('cms_content_repeater_field')->where('id', $contentFieldId)->first())['archived_at']);

        self::assertSame(
            2,
            $database->table('cms_content_repeater_item_translation_value')->where('child_field_id', $contentFieldId)->countAllResults(),
        );

        $publicCs = PublicLocaleResolution::route('cs', 'cs', '');
        $record = $this->getEnvironment()->createPublicReader()->record('integration', $id, $publicCs);

        self::assertNotNull($record);
        self::assertArrayNotHasKey('sections', $record->getFields());
        self::assertSame([$firstItemId], array_map(static fn($item): int => $item->getId(), $record->getRepeatedField('sections')));
        self::assertSame(['title', 'note'], array_keys($record->getRepeatedField('sections')[0]->getFields()));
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
