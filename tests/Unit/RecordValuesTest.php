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

use Lemonade\Cms\CmsPublicationState;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies scalar validation and publication requirements independently of editor presentation
 */
final class RecordValuesTest extends RecordValuesTestCase
{
    /**
     * Provides invalid scalar values and their explicit field constraints
     *
     * @return iterable<string,array{string,array<string,mixed>,mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'text short' => ['text', ['min_length' => '3'], 'ab'];
        yield 'textarea long' => ['textarea', ['max_length' => '3'], 'abcd'];
        yield 'richtext length' => ['richtext', ['max_length' => '3'], '<p>abcd</p>'];
        yield 'integer range' => ['integer', ['min_number' => '1'], '0'];
        yield 'integer fraction' => ['integer', [], '1.5'];
        yield 'decimal precision' => ['decimal', ['decimal_places' => '2'], '1.001'];
        yield 'decimal exact range' => ['decimal', ['decimal_places' => '8','min_number' => '1234567890123456.12345678'], '1234567890123456.12345677'];
        yield 'decimal float forbidden' => ['decimal', [], 1.25];
        yield 'boolean' => ['boolean', [], 'yes'];
        yield 'date range' => ['date', ['min_date' => '2028-02-01'], '2028-01-31'];
        yield 'invalid date' => ['date', [], '2027-02-29'];
        yield 'datetime range' => ['datetime', ['max_date' => '2028-02-01T12:00'], '2028-02-01T12:01'];
        yield 'select whitelist' => ['select', [], 'foreign'];
        yield 'array forbidden' => ['text', [], ['value']];
    }

    /**
     * Rejects invalid values even while the record remains a draft
     *
     * @param array<string,mixed> $rules
     */
    #[DataProvider('invalidValues')]
    public function testInvalidValuesRejectedEvenInDraft(string $kind, array $rules, mixed $value): void
    {
        $options = $kind === 'select'
            ? [['id' => 10, 'field_id' => 8, 'code' => 'allowed', 'name' => 'Allowed', 'archived_at' => null]]
            : [];
        $normalized = $this->types()->get($kind)->validate(
            $rules + ['default_value' => '', 'options' => $options],
            $this->fieldValidation(),
        );
        $field = [
            'id' => 8,
            'code' => 'field_8',
            'name' => 'Field 8',
            'kind' => $kind,
            'required' => 1,
            'localized' => 1,
            'archived_at' => null,
            'row_id' => 1,
            'span' => 12,
        ] + $normalized['values'];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), [$field], $options);

        $this->expectException(DefinitionValidationException::class);
        $writer->prepare(12, 'cs', CmsPublicationState::Draft, new RecordData(null, ['field_8' => $value]));
    }

    /**
     * Allows an incomplete draft but rejects its publication
     */
    public function testDraftCanRemainIncompleteButPublicationCannot(): void
    {
        $field = [
            'id' => 8,
            'code' => 'field_8',
            'name' => 'Field 8',
            'kind' => 'text',
            'required' => 1,
            'localized' => 1,
            'archived_at' => null,
            'row_id' => 1,
            'span' => 12,
        ];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), [$field]);

        self::assertTrue($writer->prepare(12, 'cs', CmsPublicationState::Draft, new RecordData(null, ['field_8' => ''])));

        $this->expectException(DefinitionValidationException::class);
        $writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, ['field_8' => '']));
    }

    /**
     * Provides scalar kinds for which zero is a nonempty required value
     *
     * @return iterable<string,array{string}>
     */
    public static function zeroValueKinds(): iterable
    {
        yield 'integer zero' => ['integer'];
        yield 'decimal zero' => ['decimal'];
        yield 'boolean false' => ['boolean'];
    }

    /**
     * Treats normalized zero as a present value for required scalar fields
     */
    #[DataProvider('zeroValueKinds')]
    public function testFalseAndZeroAreValidRequiredValues(string $kind): void
    {
        $field = [
            'id' => 8,
            'code' => 'field_8',
            'name' => 'Field 8',
            'kind' => $kind,
            'required' => 1,
            'localized' => 1,
            'archived_at' => null,
            'row_id' => 1,
            'span' => 12,
        ];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), [$field]);

        self::assertTrue($writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, ['field_8' => '0'])));
    }

    /**
     * Uses the default for missing input without replacing an explicit empty value
     */
    public function testDefaultAppliesOnlyToMissingValue(): void
    {
        $field = [
            'id' => 8,
            'code' => 'field_8',
            'name' => 'Field 8',
            'kind' => 'text',
            'required' => 1,
            'localized' => 1,
            'archived_at' => null,
            'row_id' => 1,
            'span' => 12,
        ] + ['default_text' => 'Fallback'];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), [$field]);

        self::assertSame('Fallback', $writer->editorValues(12, 'cs')['field_8']);
        self::assertTrue($writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, [])));

        $this->expectException(DefinitionValidationException::class);
        $writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, ['field_8' => '']));
    }

    /**
     * Rejects visually empty required richtext only when publishing
     */
    #[DataProvider('emptyRichtext')]
    public function testRequiredRichtextRejectsEmptyHtmlOnPublication(string $value): void
    {
        $field = [
            'id' => 8,
            'code' => 'field_8',
            'name' => 'Field 8',
            'kind' => 'richtext',
            'required' => 1,
            'localized' => 1,
            'archived_at' => null,
            'row_id' => 1,
            'span' => 12,
        ];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), [$field]);

        self::assertTrue($writer->prepare(12, 'cs', CmsPublicationState::Draft, new RecordData(null, ['field_8' => $value])));

        try {
            $writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, ['field_8' => $value]));
            self::fail('Empty richtext published');
        } catch (DefinitionValidationException $exception) {
            self::assertArrayHasKey('field_8', $exception->errors());
        }
    }

    /**
     * Provides HTML that contains no visible text
     *
     * @return iterable<string,array{string}>
     */
    public static function emptyRichtext(): iterable
    {
        yield 'empty' => [''];
        yield 'paragraph' => ['<p></p>'];
        yield 'nested tags' => ['<p><strong></strong><br></p>'];
        yield 'whitespace' => [" \n\t "];
        yield 'nonbreaking space' => ['<p>&nbsp;</p>'];
        yield 'numeric space' => ['<div>&#160;</div>'];
    }

    /**
     * Reports all missing required fields in a single validation failure
     */
    public function testPublicationCollectsErrorsForEveryMissingField(): void
    {
        $fields = [
            [
                'id' => 8,
                'code' => 'field_8',
                'name' => 'Field 8',
                'kind' => 'richtext',
                'required' => 1,
                'localized' => 1,
                'archived_at' => null,
                'row_id' => 1,
                'span' => 12,
            ],
            [
                'id' => 9,
                'code' => 'field_9',
                'name' => 'Field 9',
                'kind' => 'richtext',
                'required' => 1,
                'localized' => 1,
                'archived_at' => null,
                'row_id' => 1,
                'span' => 12,
            ],
        ];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), $fields);

        try {
            $writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, []));
            self::fail('Missing required fields accepted');
        } catch (DefinitionValidationException $exception) {
            self::assertSame(['field_8', 'field_9'], array_keys($exception->errors()));
        }
    }

    /**
     * Provides each custom media field kind
     *
     * @return iterable<string,array{string}>
     */
    public static function mediaKinds(): iterable
    {
        foreach (['image', 'gallery', 'file', 'files'] as $kind) {
            yield $kind => [$kind];
        }
    }

    /**
     * Excludes media fields from scalar editor values and scalar persistence
     */
    #[DataProvider('mediaKinds')]
    public function testMediaNeverUseScalarValues(string $kind): void
    {
        $fields = [
            [
                'id' => 8,
                'code' => 'field_8',
                'name' => 'Field 8',
                'kind' => $kind,
                'required' => 1,
                'localized' => 0,
                'archived_at' => null,
                'row_id' => 1,
                'span' => 12,
            ],
            [
                'id' => 9,
                'code' => 'field_9',
                'name' => 'Field 9',
                'kind' => $kind,
                'required' => 1,
                'localized' => 0,
                'archived_at' => null,
                'row_id' => 1,
                'span' => 12,
            ],
        ];
        $writer = $this->createRecordValues(new RecordModule(1, 'Type', 'type', true), $fields);

        self::assertSame([], $writer->editorValues(12, 'cs'));
        self::assertFalse($writer->prepare(12, 'cs', CmsPublicationState::Published, new RecordData(null, ['field_8' => '999'])));
    }
}
