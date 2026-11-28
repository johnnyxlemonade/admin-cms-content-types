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

use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordFieldDefinition;
use Lemonade\Cms\ContentTypes\Record\RecordFieldValue;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that typed read metadata preserves the existing stored value interpretation
 */
final class PublishedRecordFieldDefinitionTest extends TestCase
{
    /**
     * Historical select options retain their public code and label after metadata conversion
     */
    public function testPreservesArchivedSelectOptionsForStoredValues(): void
    {
        $definition = PublishedRecordFieldDefinition::fromDefinition([
            'id' => '12',
            'code' => 'category',
            'name' => 'Category',
            'kind' => 'select',
            'localized' => '1',
            'archived_at' => null,
            'options' => [
                [
                    'id' => '21',
                    'code' => 'old',
                    'name' => 'Historical',
                    'archived_at' => '2026-01-01 00:00:00',
                ],
                [
                    'id' => '22',
                    'code' => 'current',
                    'name' => 'Current',
                    'archived_at' => null,
                ],
            ],
        ]);

        $value = RecordFieldValue::fromStored($definition->toModelDefinition(), '21');

        self::assertSame('old', $value->getValue());
        self::assertSame('Historical', $value->getOptionLabel());
        self::assertSame('Category', $value->getLabel());
        self::assertTrue($definition->isLocalized());
        self::assertFalse($definition->isArchived());
        self::assertCount(2, $definition->getOptions());
    }

    /**
     * Repeater children preserve localization, archival state and stored value types
     */
    public function testPreservesRepeaterChildMetadata(): void
    {
        $definition = PublishedRecordFieldDefinition::fromDefinition([
            'id' => '30',
            'code' => 'sections',
            'name' => 'Sections',
            'kind' => 'repeater',
            'localized' => '0',
            'archived_at' => null,
            'children' => [
                [
                    'id' => '31',
                    'code' => 'body',
                    'name' => 'Body',
                    'kind' => 'richtext',
                    'localized' => '1',
                    'archived_at' => null,
                ],
                [
                    'id' => '32',
                    'code' => 'old',
                    'name' => 'Old',
                    'kind' => 'text',
                    'localized' => '0',
                    'archived_at' => '2026-01-01 00:00:00',
                ],
            ],
        ]);

        $children = $definition->getChildren();
        $value = RecordFieldValue::fromStored($children[0]->toModelDefinition(), '<p>Body</p>');

        self::assertCount(2, $children);
        self::assertTrue($children[0]->isLocalized());
        self::assertFalse($children[0]->isArchived());
        self::assertTrue($children[1]->isArchived());
        self::assertSame('body', $value->getCode());
        self::assertSame('<p>Body</p>', $value->getValue());
    }
}
