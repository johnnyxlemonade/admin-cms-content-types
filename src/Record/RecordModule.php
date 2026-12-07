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

namespace Lemonade\Cms\ContentTypes\Record;

use Lemonade\Admin\Audit\AuditEventDefinition;
use Lemonade\Admin\Authorization\PermissionDefinition;
use Lemonade\Admin\Authorization\PermissionSection;
use Lemonade\Admin\Icon\AdminIcon;
use Lemonade\Admin\Module\AdminModuleMetadata;
use Lemonade\Admin\Module\AdminNavigationGroup;
use Lemonade\Admin\Module\Contract\AdminModuleDefinitionInterface;
use Lemonade\Admin\Module\Contract\AdminModuleFileCapabilitiesInterface;
use Lemonade\Admin\Presentation\AdminFileCapabilities;
use Lemonade\Admin\Presentation\AdminFilePresentation;
use Lemonade\Cms\Content\CmsContentDefinition;

/**
 * Exposes one relational content type as a standard Admin CMS module
 */
final readonly class RecordModule implements AdminModuleDefinitionInterface, AdminModuleFileCapabilitiesInterface
{
    public const int TITLE_MAXIMUM_LENGTH = 255;

    /**
     * Configures one dynamic content module and its optional capabilities
     *
     * @param array<string,string> $routePrefixes
     */
    public function __construct(
        private int $id,
        private string $name,
        private string $typeCode,
        private bool $enabled,
        private ?string $description = null,
        private bool $galleryEnabled = false,
        private bool $attachmentsEnabled = false,
        private bool $thumbnailEnabled = false,
        private bool $tagsEnabled = false,
        private array $routePrefixes = [],
        private int $navigationOrder = 60,
        private bool $canonicalUrlEnabled = true,
        private bool $seoEnabled = true,
        private bool $displaySettingsEnabled = true,
        private ?int $routeBaseRelationFieldId = null,
    ) {}

    /**
     * Enables shared system media and rich-text uploads for the record editor
     */
    public function fileCapabilities(): AdminFileCapabilities
    {
        return new AdminFileCapabilities(
            thumbnail: $this->thumbnailEnabled ? AdminFilePresentation::Landscape : null,
            gallery: $this->galleryEnabled,
            attachments: $this->attachmentsEnabled,
            richTextImages: true,
            richTextFiles: true,
        );
    }

    public function thumbnailEnabled(): bool
    {
        return $this->thumbnailEnabled;
    }

    public function galleryEnabled(): bool
    {
        return $this->galleryEnabled;
    }

    public function attachmentsEnabled(): bool
    {
        return $this->attachmentsEnabled;
    }

    /**
     * Determines whether records of this type support localized tags
     */
    public function tagsEnabled(): bool
    {
        return $this->tagsEnabled;
    }

    /**
     * Returns the configured canonical path prefix for one locale
     */
    public function routePrefix(string $locale): string
    {
        return $this->routePrefixes[$locale] ?? '';
    }

    public function canonicalUrlEnabled(): bool
    {
        return $this->canonicalUrlEnabled;
    }

    public function seoEnabled(): bool
    {
        return $this->seoEnabled;
    }

    public function displaySettingsEnabled(): bool
    {
        return $this->displaySettingsEnabled;
    }

    public function routeBaseRelationFieldId(): ?int
    {
        return $this->routeBaseRelationFieldId;
    }

    public function code(): string
    {
        return 'cms.type_' . $this->id;
    }

    public function segment(): string
    {
        return 'type-' . str_replace('_', '-', $this->typeCode);
    }

    public function adminMetadata(): AdminModuleMetadata
    {
        return new AdminModuleMetadata(
            'records.module.name',
            AdminIcon::Boxes,
            AdminNavigationGroup::Content,
            $this->navigationOrder,
            $this->segment(),
            $this->code() . '.view_own',
            name: $this->name,
            navigationVisible: $this->enabled,
            permissionSection: PermissionSection::ContentTypes,
            description: $this->description,
        );
    }

    public function contentDefinition(): CmsContentDefinition
    {
        return new CmsContentDefinition(
            moduleCode: $this->code(),
            entityType: 'cms_content_record',
            rootTable: 'cms_content_record',
            translationTable: 'cms_content_record_translation',
            translationForeignKey: 'record_id',
            tagTable: 'cms_content_record_translation_tag',
            translationUniqueConstraint: 'uq_cms_content_record_translation_locale',
            validationPrefix: 'records',
            dataClass: RecordData::class,
            rootScope: ['type_id' => $this->id],
            hasBodyColumns: false,
            routePrefixes: $this->routePrefixes,
            canonicalUrlEnabled: $this->canonicalUrlEnabled,
            titleMaximumLength: self::TITLE_MAXIMUM_LENGTH,
        );
    }

    public function permissionDefinitions(): array
    {
        return [
            new PermissionDefinition($this->code() . '.view_own', $this->code(), 'records.permissions.view_own'),
            new PermissionDefinition($this->code() . '.view', $this->code(), 'records.permissions.view', requires: [$this->code() . '.view_own']),
            new PermissionDefinition(
                $this->code() . '.create',
                $this->code(),
                'records.permissions.create',
                requires: [$this->code() . '.view_own'],
            ),
            new PermissionDefinition(
                $this->code() . '.edit_own',
                $this->code(),
                'records.permissions.edit_own',
                requires: [$this->code() . '.view_own'],
            ),
            new PermissionDefinition(
                $this->code() . '.edit',
                $this->code(),
                'records.permissions.edit',
                requires: [$this->code() . '.edit_own', $this->code() . '.view'],
            ),
            new PermissionDefinition(
                $this->code() . '.publish_own',
                $this->code(),
                'records.permissions.publish_own',
                requires: [$this->code() . '.view_own'],
            ),
            new PermissionDefinition(
                $this->code() . '.publish',
                $this->code(),
                'records.permissions.publish',
                requires: [$this->code() . '.publish_own', $this->code() . '.view'],
            ),
            new PermissionDefinition(
                $this->code() . '.delete_own',
                $this->code(),
                'records.permissions.delete_own',
                requires: [$this->code() . '.view_own'],
            ),
            new PermissionDefinition(
                $this->code() . '.delete',
                $this->code(),
                'records.permissions.delete',
                requires: [$this->code() . '.delete_own', $this->code() . '.view'],
            ),
            new PermissionDefinition(
                $this->code() . '.restore_own',
                $this->code(),
                'records.permissions.restore_own',
                requires: [$this->code() . '.view_own'],
            ),
            new PermissionDefinition(
                $this->code() . '.restore',
                $this->code(),
                'records.permissions.restore',
                requires: [$this->code() . '.restore_own', $this->code() . '.view'],
            ),
            new PermissionDefinition(
                $this->code() . '.assign_owner',
                $this->code(),
                'records.permissions.assign_owner',
                requires: [$this->code() . '.view_own'],
            ),
        ];
    }

    public function auditEventDefinitions(): array
    {
        return [
            new AuditEventDefinition('created', 'records.audit.events.created', AdminIcon::PlusLg),
            new AuditEventDefinition('updated', 'records.audit.events.updated', AdminIcon::PencilSquare),
            new AuditEventDefinition('translation_created', 'records.audit.events.translation_created', AdminIcon::PlusLg),
            new AuditEventDefinition('translation_updated', 'records.audit.events.translation_updated', AdminIcon::PencilSquare),
            new AuditEventDefinition('published', 'records.audit.events.published', AdminIcon::CheckCircle),
            new AuditEventDefinition('unpublished', 'records.audit.events.unpublished', AdminIcon::PauseCircle),
            new AuditEventDefinition('deleted', 'records.audit.events.deleted', AdminIcon::Trash3),
            new AuditEventDefinition('restored', 'records.audit.events.restored', AdminIcon::ArrowCounterclockwise),
            new AuditEventDefinition('owner_transferred', 'records.audit.events.owner_transferred', AdminIcon::PersonGear),
        ];
    }

    public function id(): int
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function typeCode(): string
    {
        return $this->typeCode;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function description(): ?string
    {
        return $this->description;
    }
}
