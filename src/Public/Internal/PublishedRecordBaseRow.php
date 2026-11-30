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

namespace Lemonade\Cms\ContentTypes\Public\Internal;

use DateTimeImmutable;

/**
 * Carries a selected published translation into hydration
 *
 * @internal
 */
final readonly class PublishedRecordBaseRow
{
    /**
     * Creates a normalized published translation with its display settings
     */
    public function __construct(
        private int $id,
        private int $translationId,
        private string $title,
        private DateTimeImmutable $publishedAt,
        private DateTimeImmutable $updatedAt,
        private ?string $canonicalPath,
        private ?string $pageTitle,
        private ?string $metaDescription,
        private ?string $authorName,
        private bool $recommended,
        private bool $showAuthor,
        private bool $sharingEnabled,
        private bool $showPublishedAt,
        private bool $showThumbnail,
        private bool $showReadingTime,
        private bool $showTags,
        private ?string $keywords = null,
    ) {}

    /**
     * Returns the root record identifier
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Returns the selected translation identifier
     */
    public function getTranslationId(): int
    {
        return $this->translationId;
    }

    /**
     * Returns the published translation title
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Returns the publication timestamp
     */
    public function getPublishedAt(): DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /**
     * Returns the translation update timestamp
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Returns the optional canonical route path
     */
    public function getCanonicalPath(): ?string
    {
        return $this->canonicalPath;
    }

    /**
     * Returns the optional SEO title
     */
    public function getPageTitle(): ?string
    {
        return $this->pageTitle;
    }

    /**
     * Returns the optional SEO description
     */
    public function getMetaDescription(): ?string
    {
        return $this->metaDescription;
    }

    public function getKeywords(): ?string
    {
        return $this->keywords;
    }

    /**
     * Returns the optional author name
     */
    public function getAuthorName(): ?string
    {
        return $this->authorName;
    }

    /**
     * Reports whether the record is recommended
     */
    public function isRecommended(): bool
    {
        return $this->recommended;
    }

    /**
     * Reports whether the author is shown
     */
    public function isAuthorShown(): bool
    {
        return $this->showAuthor;
    }

    /**
     * Reports whether sharing is enabled
     */
    public function isSharingEnabled(): bool
    {
        return $this->sharingEnabled;
    }

    /**
     * Reports whether the publication date is shown
     */
    public function isPublishedAtShown(): bool
    {
        return $this->showPublishedAt;
    }

    /**
     * Reports whether the thumbnail is shown
     */
    public function isThumbnailShown(): bool
    {
        return $this->showThumbnail;
    }

    /**
     * Reports whether reading time is shown
     */
    public function isReadingTimeShown(): bool
    {
        return $this->showReadingTime;
    }

    /**
     * Reports whether tags are shown
     */
    public function areTagsShown(): bool
    {
        return $this->showTags;
    }

    /**
     * Converts a selected SQL row before it enters record hydration
     *
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            translationId: (int) $row['translation_id'],
            title: (string) $row['title'],
            publishedAt: new DateTimeImmutable((string) $row['published_at']),
            updatedAt: new DateTimeImmutable((string) $row['translation_updated_at']),
            canonicalPath: $row['canonical_path'] === null ? null : (string) $row['canonical_path'],
            pageTitle: $row['page_title'] === null ? null : (string) $row['page_title'],
            metaDescription: $row['meta_description'] === null ? null : (string) $row['meta_description'],
            authorName: $row['author_name'] === null ? null : (string) $row['author_name'],
            recommended: (bool) $row['recommended'],
            showAuthor: (bool) $row['show_author'],
            sharingEnabled: (bool) $row['sharing_enabled'],
            showPublishedAt: (bool) $row['show_published_at'],
            showThumbnail: (bool) $row['show_thumbnail'],
            showReadingTime: (bool) $row['show_reading_time'],
            showTags: (bool) $row['show_tags'],
            keywords: isset($row['keywords']) ? (string) $row['keywords'] : null,
        );
    }
}
