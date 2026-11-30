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

namespace Lemonade\Cms\ContentTypes\Public;

use DateTimeImmutable;
use InvalidArgumentException;
use Lemonade\Admin\File\FileMetadata;
use Lemonade\Admin\File\PublishedMediaInterface;
use Lemonade\Cms\Content\PublishedContentInterface;
use Lemonade\Cms\Content\PublishedPresentation;
use Lemonade\Cms\Content\PublishedPublication;
use Lemonade\Cms\Content\PublishedSeo;
use Lemonade\Cms\ContentTypes\Record\RecordFieldValue;

/**
 * Represents a published translation with its visible fields and media
 */
final readonly class PublishedRecord implements PublishedContentInterface, PublishedMediaInterface
{
    private PublishedPublication $publication;

    private PublishedSeo $seo;

    private PublishedPresentation $presentation;

    /**
     * Creates a complete published record projection
     *
     * @param array<string,RecordFieldValue> $fields
     * @param array<string,list<RepeatedFieldItem>> $repeatedFields
     * @param list<FileMetadata> $gallery
     * @param list<FileMetadata> $attachments
     * @param array<string,list<FileMetadata>> $fieldFiles
     * @param list<string> $tags
     */
    public function __construct(
        private int $id,
        private string $typeCode,
        private string $locale,
        private string $title,
        DateTimeImmutable $publishedAt,
        DateTimeImmutable $updatedAt,
        private ?string $publicUrl,
        private array $fields,
        private array $repeatedFields,
        private ?FileMetadata $thumbnail,
        private array $gallery,
        private array $attachments,
        private array $fieldFiles,
        private array $tags,
        ?string $pageTitle,
        ?string $metaDescription,
        private ?string $authorName,
        bool $recommended,
        bool $showAuthor,
        bool $sharingEnabled,
        bool $showPublishedAt,
        bool $showThumbnail,
        bool $showReadingTime,
        bool $showTags,
        ?string $keywords = null,
    ) {
        $this->publication = new PublishedPublication($publishedAt, $updatedAt);
        $this->seo = new PublishedSeo($pageTitle, $metaDescription, $keywords);
        $this->presentation = new PublishedPresentation(
            recommended: $recommended,
            showAuthor: $showAuthor,
            sharingEnabled: $sharingEnabled,
            showPublishedAt: $showPublishedAt,
            showThumbnail: $showThumbnail,
            showReadingTime: $showReadingTime,
            showTags: $showTags,
        );
    }

    /**
     * Returns the record identifier
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Returns the Content Type code
     */
    public function getTypeCode(): string
    {
        return $this->typeCode;
    }

    /**
     * Returns the published translation locale
     */
    public function getLocale(): string
    {
        return $this->locale;
    }

    /**
     * Returns the published title
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Returns the publication time
     */
    public function getPublishedAt(): DateTimeImmutable
    {
        return $this->publication->getPublishedAt();
    }

    /**
     * Returns the last translation update time
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->publication->getUpdatedAt();
    }

    /**
     * Returns the canonical URL when one is reserved
     */
    public function getPublicUrl(): ?string
    {
        return $this->publicUrl;
    }

    /**
     * Returns active field values by code
     *
     * @return array<string,RecordFieldValue>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * Returns one active field value or rejects an unknown code
     */
    public function getField(string $code): RecordFieldValue
    {
        return $this->fields[$code] ?? throw new InvalidArgumentException('Unknown readable field: ' . $code);
    }

    /**
     * Returns ordered typed items for one repeatable field
     *
     * @return list<RepeatedFieldItem>
     */
    public function getRepeatedField(string $code): array
    {
        if (!array_key_exists($code, $this->repeatedFields)) {
            throw new InvalidArgumentException('Unknown repeatable field: ' . $code);
        }

        return $this->repeatedFields[$code];
    }

    /**
     * Returns the visible system thumbnail image when one is available
     */
    public function getThumbnail(): ?FileMetadata
    {
        return $this->presentation->isThumbnailShown() ? $this->thumbnail : null;
    }

    /**
     * Returns system gallery images in their stored order
     *
     * @return list<FileMetadata>
     */
    public function getGallery(): array
    {
        return $this->gallery;
    }

    /**
     * Returns system attachments in their stored order
     *
     * @return list<FileMetadata>
     */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /**
     * Returns media attached to a known custom media field
     *
     * @return list<FileMetadata>
     */
    public function getFieldFiles(string $fieldCode): array
    {
        if ($this->getField($fieldCode)->getMediaUsage() === null) {
            throw new InvalidArgumentException('Field is not media: ' . $fieldCode);
        }
        return $this->fieldFiles[$fieldCode] ?? [];
    }

    /**
     * Returns visible localized tags
     *
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->presentation->areTagsShown() ? $this->tags : [];
    }

    /**
     * Returns the page title when configured
     */
    public function getPageTitle(): ?string
    {
        return $this->seo->getPageTitle();
    }

    /**
     * Returns the meta description when configured
     */
    public function getMetaDescription(): ?string
    {
        return $this->seo->getMetaDescription();
    }

    public function getKeywords(): ?string
    {
        return $this->seo->getKeywords();
    }

    /**
     * Returns the author name when display is enabled
     */
    public function getAuthorName(): ?string
    {
        return $this->presentation->isAuthorShown() ? $this->authorName : null;
    }

    /**
     * Reports whether the record is recommended
     */
    public function isRecommended(): bool
    {
        return $this->presentation->isRecommended();
    }

    public function getPresentation(): PublishedPresentation
    {
        return $this->presentation;
    }

    /**
     * Reports whether the author is shown
     */
    public function isAuthorShown(): bool
    {
        return $this->presentation->isAuthorShown();
    }

    /**
     * Reports whether sharing is enabled
     */
    public function isSharingEnabled(): bool
    {
        return $this->presentation->isSharingEnabled();
    }

    /**
     * Reports whether the publication date is shown
     */
    public function isPublishedAtShown(): bool
    {
        return $this->presentation->isPublishedAtShown();
    }

    /**
     * Reports whether the system thumbnail is shown
     */
    public function isThumbnailShown(): bool
    {
        return $this->presentation->isThumbnailShown();
    }

    /**
     * Reports whether reading time is shown
     */
    public function isReadingTimeShown(): bool
    {
        return $this->presentation->isReadingTimeShown();
    }

    /**
     * Reports whether tags are shown
     */
    public function isTagsShown(): bool
    {
        return $this->presentation->areTagsShown();
    }
}
