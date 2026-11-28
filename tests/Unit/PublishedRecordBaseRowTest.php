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

use DateTimeImmutable;
use Lemonade\Cms\ContentTypes\Public\Internal\PublishedRecordBaseRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies normalization of database values at the hydration boundary
 */
final class PublishedRecordBaseRowTest extends TestCase
{
    /**
     * Converts database scalars, flags, nullable metadata and timestamps into a typed row
     */
    #[DataProvider('databaseValues')]
    public function testNormalizesDatabaseValues(
        string $databaseFlag,
        bool $expectedFlag,
        ?string $canonicalPath,
        ?string $pageTitle,
        ?string $metaDescription,
    ): void {
        $row = [
            'id' => '12',
            'translation_id' => '24',
            'title' => 123,
            'published_at' => '2026-01-02 10:30:00+01:00',
            'translation_updated_at' => '2026-02-03 11:45:00+01:00',
            'canonical_path' => $canonicalPath,
            'page_title' => $pageTitle,
            'meta_description' => $metaDescription,
            'author_name' => null,
            'recommended' => $databaseFlag,
            'show_author' => $databaseFlag,
            'sharing_enabled' => $databaseFlag,
            'show_published_at' => $databaseFlag,
            'show_thumbnail' => $databaseFlag,
            'show_reading_time' => $databaseFlag,
            'show_tags' => $databaseFlag,
        ];

        $baseRow = PublishedRecordBaseRow::fromRow($row);

        self::assertEquals(
            new PublishedRecordBaseRow(
                id: 12,
                translationId: 24,
                title: '123',
                publishedAt: new DateTimeImmutable('2026-01-02T10:30:00+01:00'),
                updatedAt: new DateTimeImmutable('2026-02-03T11:45:00+01:00'),
                canonicalPath: $canonicalPath,
                pageTitle: $pageTitle,
                metaDescription: $metaDescription,
                authorName: null,
                recommended: $expectedFlag,
                showAuthor: $expectedFlag,
                sharingEnabled: $expectedFlag,
                showPublishedAt: $expectedFlag,
                showThumbnail: $expectedFlag,
                showReadingTime: $expectedFlag,
                showTags: $expectedFlag,
            ),
            $baseRow,
        );
    }

    /**
     * Provides disabled and enabled database flags with absent or present optional metadata
     *
     * @return iterable<string,array{string,bool,string|null,string|null,string|null}>
     */
    public static function databaseValues(): iterable
    {
        yield 'disabled with null metadata' => ['0', false, null, null, null];
        yield 'enabled with metadata' => ['1', true, 'news/article', 'Page title', 'Description'];
    }
}
