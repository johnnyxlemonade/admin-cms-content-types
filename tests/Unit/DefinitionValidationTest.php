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

use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

final class DefinitionValidationTest extends DefinitionTestCase
{
    public function testRelationDefinitionUsesRootIdentityAndRejectsLocalizedOrInvalidTargets(): void
    {
        $input = ['name' => 'Workplace', 'code' => 'workplace', 'kind' => 'relation', 'sort_order' => 0, 'relation_target_type_id' => '42', 'relation_multiple' => '1', 'required' => '1'];
        $values = $this->validation()->field($input)['values'];
        self::assertSame(42, $values['relation_target_type_id']);
        self::assertSame(1, $values['relation_multiple']);
        self::assertSame(1, $values['required']);
        self::assertSame(0, $values['localized']);

        foreach ([['localized' => '1'], ['relation_target_type_id' => '0'], ['relation_target_type_id' => 'wrong'], ['default_value' => '42']] as $invalid) {
            try {
                $this->validation()->field($invalid + $input);
                self::fail('Invalid relation definition accepted.');
            } catch (DefinitionValidationException) {
                // Invalid input must be rejected before the definition is saved.
            }
        }
    }

    public function testSystemMediaDefaultsAndIndependentValues(): void
    {
        $base = ['name' => 'Type', 'description' => 'Description', 'sort_order' => '7'];
        foreach ([[0, 0, 0], [1, 0, 0], [0, 1, 0], [0, 0, 1], [1, 1, 0], [1, 0, 1], [0, 1, 1], [1, 1, 1]] as [$thumbnail, $gallery, $attachments]) {
            $values = $this->validation()->type($base + [
                'thumbnail_enabled' => (string) $thumbnail,
                'gallery_enabled' => (string) $gallery,
                'attachments_enabled' => (string) $attachments,
            ]);
            self::assertSame($thumbnail, $values['thumbnail_enabled']);
            self::assertSame($gallery, $values['gallery_enabled']);
            self::assertSame($attachments, $values['attachments_enabled']);
        }
        $defaults = $this->validation()->type($base);
        self::assertSame(0, $defaults['thumbnail_enabled']);
        self::assertSame(0, $defaults['gallery_enabled']);
        self::assertSame(0, $defaults['attachments_enabled']);
        self::assertSame(7, $defaults['sort_order']);
    }

    public function testCodeIsSuggestedFromCzechName(): void
    {
        self::assertSame(['name' => 'Nabídky práce', 'code' => 'nabidky_prace'], $this->validation()->identity(['name' => 'Nabídky práce']));
    }

    /**
     * Rejects menu positions outside the supported integer range
     */
    public function testTypeMenuOrderMustBeANonnegativeInteger(): void
    {
        foreach (['', '-1', '1.5', '1000001'] as $sortOrder) {
            try {
                $this->validation()->type([
                    'name' => 'Type',
                    'description' => 'Description',
                    'sort_order' => $sortOrder,
                ]);
                self::fail('Invalid Content Type menu order accepted.');
            } catch (DefinitionValidationException $exception) {
                self::assertArrayHasKey('sort_order', $exception->errors());
            }
        }
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidDefinitions(): iterable
    {
        yield 'invalid class' => [['css_class' => 'valid bad@class']];
        yield 'numeric class' => [['css_class' => '123']];
        yield 'long class' => [['css_class' => str_repeat('a', 256)]];
        yield 'invalid HTML ID' => [['html_id' => 'two words']];
        yield 'numeric HTML ID' => [['html_id' => '1field']];
        yield 'long HTML ID' => [['html_id' => str_repeat('a', 129)]];
        yield 'empty name' => [['name' => ' ']];
        yield 'invalid code' => [['code' => 'bad-code']];
        yield 'long code' => [['code' => str_repeat('a', 65)]];
        yield 'irrelevant rule' => [['min_number' => '1']];
        yield 'length range' => [['min_length' => '5', 'max_length' => '2']];
        yield 'short default' => [['min_length' => '5', 'default_value' => 'Hi']];
        yield 'fractional integer' => [['kind' => 'integer', 'default_value' => '1.5']];
        yield 'numeric range' => [['kind' => 'integer', 'min_number' => '2', 'max_number' => '1']];
        yield 'precision' => [['kind' => 'decimal', 'decimal_places' => '2', 'default_value' => '1.001']];
        yield 'too precise rule' => [['kind' => 'decimal', 'decimal_places' => '2', 'max_number' => '1.001']];
        yield 'large number' => [['kind' => 'integer', 'default_value' => '10000000000000000']];
        yield 'negative precision' => [['kind' => 'decimal', 'decimal_places' => '-1']];
        yield 'too high precision' => [['kind' => 'decimal', 'decimal_places' => '9']];
        yield 'fractional length' => [['min_length' => '2.5']];
        yield 'invalid date' => [['kind' => 'date', 'default_value' => '2026-02-30']];
        yield 'invalid time' => [['kind' => 'datetime', 'default_value' => '2026-02-01T25:30']];
        yield 'date range' => [['kind' => 'date', 'min_date' => '2026-03-01', 'max_date' => '2026-02-01']];
        yield 'date default outside range' => [['kind' => 'date', 'min_date' => '2026-03-01', 'default_value' => '2026-02-01']];
        yield 'invalid boolean' => [['kind' => 'boolean', 'default_value' => 'true']];
        yield 'structured name' => [['name' => ['bad']]];
        yield 'empty options' => [['kind' => 'select']];
        yield 'invalid options' => [['kind' => 'select', 'options' => [['name' => '', 'code' => 'a']]]];
        yield 'duplicate options' => [['kind' => 'select', 'options' => [['name' => 'A', 'code' => 'a'], ['name' => 'B', 'code' => 'a']]]];
        yield 'unknown default option' => [['kind' => 'select', 'options' => [['name' => 'A', 'code' => 'a']], 'default_value' => 'b']];
        yield 'options on text' => [['options' => [['name' => 'A', 'code' => 'a']]]];
    }

    /** @param array<string,mixed> $changes */
    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionIsRejected(array $changes): void
    {
        $this->expectException(DefinitionValidationException::class);
        $this->validation()->field($changes + ['name' => 'Field', 'code' => 'field', 'kind' => 'text', 'sort_order' => 0]);
    }

    public function testTypedDefaultsPreserveZeroAndExactDecimals(): void
    {
        $base = ['name' => 'Field', 'sort_order' => 0];
        self::assertSame(0, $this->validation()->field($base + ['kind' => 'integer', 'default_value' => '0'])['values']['default_integer']);
        self::assertSame(0, $this->validation()->field($base + ['kind' => 'boolean', 'default_value' => '0'])['values']['default_boolean']);
        self::assertSame('9999999999999999.12345678', $this->validation()->field($base + ['kind' => 'decimal', 'decimal_places' => '8', 'min_number' => '9999999999999999.12345677', 'default_value' => '9999999999999999.12345678'])['values']['default_decimal']);
    }

    public function testSelectOptionsKeepOrderAndAllowedDefault(): void
    {
        $result = $this->validation()->field(['name' => 'Contract', 'kind' => 'select', 'sort_order' => 0, 'default_value' => 'part', 'options' => [['code' => 'full', 'name' => 'Full time'], ['code' => 'part', 'name' => 'Part time']]]);
        self::assertSame(['full', 'part'], array_column($result['options'], 'code'));
        self::assertSame('part', $result['values']['default_option']);
    }

    public function testRepeaterAcceptsOnlyOrderedTextChildren(): void
    {
        $definition = [
            'fields' => [[
                'key' => 'sections',
                'name' => 'Sections',
                'code' => 'sections',
                'kind' => 'repeater',
                'required' => 1,
                'children' => [
                    ['name' => 'Title', 'code' => 'title', 'kind' => 'text', 'localized' => 1, 'required' => 1],
                    ['name' => 'Content', 'code' => 'content', 'kind' => 'richtext', 'localized' => 1, 'required' => 0],
                    ['name' => 'Note', 'code' => 'note', 'kind' => 'textarea', 'localized' => 0, 'required' => 0],
                ],
            ]],
            'rows' => [['columns' => [['field' => 'sections', 'span' => 12]]]],
            'tabs' => [],
        ];

        $field = $this->validation()->prepare($definition, [], [])[0];

        self::assertSame('repeater', $field['values']['kind']);
        self::assertSame(0, $field['values']['localized']);
        self::assertSame(['title', 'content', 'note'], array_column($field['children'], 'code'));
        self::assertSame(['text', 'richtext', 'textarea'], array_column($field['children'], 'kind'));
    }

    /**
     * @return iterable<string,array{list<array<string,mixed>>}>
     */
    public static function invalidRepeaterChildren(): iterable
    {
        yield 'empty' => [[]];
        yield 'nested repeater' => [[['name' => 'Nested', 'code' => 'nested', 'kind' => 'repeater']]];
        yield 'media' => [[['name' => 'Image', 'code' => 'image', 'kind' => 'image']]];
        yield 'relation' => [[['name' => 'Relation', 'code' => 'relation', 'kind' => 'relation']]];
        yield 'duplicate code' => [[
            ['name' => 'First', 'code' => 'same', 'kind' => 'text'],
            ['name' => 'Second', 'code' => 'same', 'kind' => 'textarea'],
        ]];
    }

    /** @param list<array<string,mixed>> $children */
    #[DataProvider('invalidRepeaterChildren')]
    public function testInvalidRepeaterChildrenAreRejected(array $children): void
    {
        $this->expectException(DefinitionValidationException::class);
        $this->validation()->prepare([
            'fields' => [[
                'key' => 'sections',
                'name' => 'Sections',
                'code' => 'sections',
                'kind' => 'repeater',
                'children' => $children,
            ]],
            'rows' => [['columns' => [['field' => 'sections', 'span' => 12]]]],
            'tabs' => [],
        ], [], []);
    }

    public function testPresentationAttributesAreOptionalAndNormalized(): void
    {
        $input = ['name' => 'Místo výkonu práce', 'code' => 'workplace', 'kind' => 'text', 'sort_order' => 0, 'localized' => 0];
        $plain = $this->validation()->field($input)['values'];
        self::assertNull($plain['css_class']);
        self::assertNull($plain['html_id']);
        $custom = $this->validation()->field($input + ['css_class' => "  wide\t highlighted  ", 'html_id' => 'workplace-input'])['values'];
        self::assertSame('wide highlighted', $custom['css_class']);
        self::assertSame('workplace-input', $custom['html_id']);
        unset($plain['css_class'], $plain['html_id'], $custom['css_class'], $custom['html_id']);
        self::assertSame($plain, $custom);
    }

    public function testCustomIdCannotShadowGeneratedId(): void
    {
        $definition = $this->presentationDefinition();
        $this->expectException(DefinitionValidationException::class);
        $this->validation()->prepare($definition, [], []);
    }

    public function testArchivedFieldDoesNotReservePresentationId(): void
    {
        $definition = $this->presentationDefinition();
        $definition['fields'][1]['archived'] = true;
        array_pop($definition['rows']);
        $prepared = $this->validation()->prepare($definition, [], []);
        self::assertCount(2, $prepared);
        self::assertNotNull($prepared[1]['values']['archived_at']);
    }

    /**
     * @return array{fields:list<array<string,mixed>>,rows:list<array<string,mixed>>,tabs:list<array<string,mixed>>}
     */
    private function presentationDefinition(): array
    {
        return [
            'fields' => [
                ['key' => 'a', 'name' => 'A', 'code' => 'first', 'kind' => 'text'],
                ['key' => 'b', 'name' => 'B', 'code' => 'second', 'kind' => 'text', 'html_id' => 'field-first'],
            ],
            'rows' => [
                ['columns' => [['field' => 'a', 'span' => 12]]],
                ['columns' => [['field' => 'b', 'span' => 12]]],
            ],
            'tabs' => [],
        ];
    }
}
