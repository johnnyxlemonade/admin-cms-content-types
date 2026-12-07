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

namespace Lemonade\Cms\ContentTypes;

use Lemonade\Admin\Audit\AuditEventDefinition;
use Lemonade\Admin\Authorization\PermissionDefinition;
use Lemonade\Admin\Icon\AdminIcon;
use Lemonade\Admin\Module\AdminModuleMetadata;
use Lemonade\Admin\Module\AdminNavigationGroup;
use Lemonade\Admin\Module\Contract\AdminModuleDefinitionInterface;
use Lemonade\Admin\Modules\Manifest\ModuleManifestInterface;
use Lemonade\Admin\Modules\Migration\ModuleMigrationManifestInterface;
use Lemonade\Cms\ContentTypes\Migrations\AddContentFieldUniqueValues;
use Lemonade\Cms\ContentTypes\Migrations\AddContentLayoutTabs;
use Lemonade\Cms\ContentTypes\Migrations\AddContentRecordRelations;
use Lemonade\Cms\ContentTypes\Migrations\AddContentRepeaterFieldLayout;
use Lemonade\Cms\ContentTypes\Migrations\AddContentRepeaters;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeOptionalSystemFeatures;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeRelationRouteBase;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeSortOrder;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeSystemMedia;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeTagsAndRoutePrefixes;
use Lemonade\Cms\ContentTypes\Migrations\AddContentTypeThumbnail;
use Lemonade\Cms\ContentTypes\Migrations\CreateContentFieldDefinitions;
use Lemonade\Cms\ContentTypes\Migrations\CreateContentRecords;
use Lemonade\Cms\ContentTypes\Migrations\CreateContentTypes;
use Lemonade\Cms\ContentTypes\Migrations\ExpandContentRecordTitle;
use Lemonade\Framework\Database\Migration\MigrationInterface;

/**
 * Declares Content Types runtime, Admin metadata and migrations
 */
final readonly class ModuleManifest implements ModuleManifestInterface, ModuleMigrationManifestInterface, AdminModuleDefinitionInterface
{
    public const string CODE = 'cms.content-types';

    public function code(): string
    {
        return self::CODE;
    }

    public function labelKey(): string
    {
        return 'content-types.module.name';
    }

    public function runtimeProvider(): string
    {
        return CmsContentTypesServiceProvider::class;
    }

    /**
     * @return list<class-string<MigrationInterface>>
     */
    public function migrations(): array
    {
        return [
            CreateContentTypes::class,
            CreateContentFieldDefinitions::class,
            CreateContentRecords::class,
            AddContentTypeSystemMedia::class,
            AddContentTypeThumbnail::class,
            AddContentTypeTagsAndRoutePrefixes::class,
            AddContentRecordRelations::class,
            AddContentRepeaters::class,
            AddContentTypeSortOrder::class,
            AddContentRepeaterFieldLayout::class,
            AddContentTypeOptionalSystemFeatures::class,
            ExpandContentRecordTitle::class,
            AddContentTypeRelationRouteBase::class,
            AddContentLayoutTabs::class,
            AddContentFieldUniqueValues::class,
        ];
    }

    public function adminMetadata(): AdminModuleMetadata
    {
        return new AdminModuleMetadata(
            nameKey: $this->labelKey(),
            icon: AdminIcon::Boxes,
            navigationGroup: AdminNavigationGroup::Cms,
            navigationOrder: 50,
            routeSegment: 'content-types',
            navigationPermission: self::CODE . '.view',
            descriptionKey: 'content-types.module.description',
        );
    }

    /**
     * @return list<PermissionDefinition>
     */
    public function permissionDefinitions(): array
    {
        return [
            new PermissionDefinition(self::CODE . '.view', self::CODE, 'content-types.permissions.view'),
            new PermissionDefinition(self::CODE . '.manage_definitions', self::CODE, 'content-types.permissions.manage_definitions', requires: [self::CODE . '.view']),
        ];
    }

    /**
     * @return list<AuditEventDefinition>
     */
    public function auditEventDefinitions(): array
    {
        return [
            new AuditEventDefinition('created', 'content-types.audit.created', AdminIcon::PlusLg),
            new AuditEventDefinition('updated', 'content-types.audit.updated', AdminIcon::PencilSquare),
            new AuditEventDefinition('enabled', 'content-types.audit.enabled', AdminIcon::CheckCircle),
            new AuditEventDefinition('disabled', 'content-types.audit.disabled', AdminIcon::PauseCircle),
            new AuditEventDefinition('deleted', 'content-types.audit.deleted', AdminIcon::Trash3),
            new AuditEventDefinition('restored', 'content-types.audit.restored', AdminIcon::ArrowCounterclockwise),
        ];
    }
}
