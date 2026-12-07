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

use Lemonade\Admin\Action\StandardEditorAction;
use Lemonade\Admin\Editor\EditorDispatcher;
use Lemonade\Cms\ContentTypes\Actions\SetDeletedAction;
use Lemonade\Cms\ContentTypes\Actions\SetEnabledAction;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\Types\BooleanFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\DateFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\DateTimeFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\DecimalFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\FileFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\FilesFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\GalleryFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\ImageFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\IntegerFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\RelationFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\RepeaterFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\RichTextFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\SelectFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\TextareaFieldType;
use Lemonade\Cms\ContentTypes\Field\Types\TextFieldType;
use Lemonade\Cms\ContentTypes\Field\UniqueValueIdentity;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\ContentTypeBootstrapSnapshot;
use Lemonade\Cms\ContentTypes\Record\ContentTypeDefinitionCache;
use Lemonade\Cms\ContentTypes\Record\RecordProviderFactory;
use Lemonade\Framework\Cache\CacheManager;
use Lemonade\Framework\Container\ContainerInterface;
use Lemonade\Framework\Database\Config\DatabaseRuntimeConfig;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Database\DatabaseDriverInterface;

/**
 * Constructs Content Types services with their runtime catalog and action configuration
 *
 * @internal
 */
final readonly class CmsContentTypesServiceFactory
{
    /**
     * Binds dynamic Admin provider construction to the resolving runtime scope
     */
    public function makeRecordProviderFactory(ContainerInterface $container): RecordProviderFactory
    {
        return new RecordProviderFactory($container);
    }

    /**
     * Creates one lazy catalog shared by models and Admin contributions within a runtime scope
     */
    public function makeBootstrapSnapshot(ContainerInterface $container): ContentTypeBootstrapSnapshot
    {
        $snapshot = new ContentTypeBootstrapSnapshot();
        $snapshot->defer(static function () use ($container): array {
            if (!$container->has(DatabaseDriverInterface::class)) {
                return ['modules' => [], 'fields' => []];
            }

            if (
                $container->has(DatabaseRuntimeConfig::class)
                && $container->get(DatabaseRuntimeConfig::class)->connections === []
            ) {
                return ['modules' => [], 'fields' => []];
            }

            $load = static function () use ($container): array {
                $database = $container->get(Database::class);
                $definitions = new DefinitionModel(database: $database);
                $modules = $definitions->modules();

                return [
                    'modules' => $modules,
                    'fields' => $definitions->fieldsForTypes(array_map(
                        static fn($module): int => $module->id(),
                        $modules,
                    )),
                ];
            };

            return $container->has(CacheManager::class)
                ? $container->get(ContentTypeDefinitionCache::class)->remember($load)
                : $load();
        });

        return $snapshot;
    }

    /**
     * Seeds definition reads from the shared runtime field catalog
     */
    public function makeDefinitionModel(ContainerInterface $container): DefinitionModel
    {
        return new DefinitionModel(
            database: $container->get(Database::class),
            snapshot: $container->get(ContentTypeBootstrapSnapshot::class),
        );
    }

    /**
     * Creates record persistence with the shared unique value identity
     */
    public function makeRecordModel(ContainerInterface $container): RecordModel
    {
        return new RecordModel(
            database: $container->get(Database::class),
            types: $container->get(FieldTypeRegistry::class),
            uniqueValues: $container->get(UniqueValueIdentity::class),
        );
    }

    /**
     * Assembles the supported field types in their established order
     */
    public function makeFieldTypeRegistry(): FieldTypeRegistry
    {
        return new FieldTypeRegistry([
            new TextFieldType(),
            new TextareaFieldType(),
            new RichTextFieldType(),
            new IntegerFieldType(),
            new DecimalFieldType(),
            new BooleanFieldType(),
            new DateFieldType(),
            new DateTimeFieldType(),
            new SelectFieldType(),
            new ImageFieldType(),
            new GalleryFieldType(),
            new FileFieldType(),
            new FilesFieldType(),
            new RelationFieldType(),
            new RepeaterFieldType(),
        ]);
    }

    /**
     * Creates the standard editor action for a new Content Type definition
     */
    public function makeCreateAction(ContainerInterface $container): StandardEditorAction
    {
        return StandardEditorAction::create($container->get(EditorDispatcher::class), ModuleManifest::CODE);
    }

    /**
     * Creates the standard editor action for saving Content Type definitions
     */
    public function makeSaveAction(ContainerInterface $container): StandardEditorAction
    {
        return StandardEditorAction::save($container->get(EditorDispatcher::class), ModuleManifest::CODE);
    }

    /**
     * Creates the action that enables a Content Type definition
     */
    public function makeEnableAction(ContainerInterface $container): SetEnabledAction
    {
        return new SetEnabledAction($container->get(DefinitionService::class), true);
    }

    /**
     * Creates the action that disables a Content Type definition
     */
    public function makeDisableAction(ContainerInterface $container): SetEnabledAction
    {
        return new SetEnabledAction($container->get(DefinitionService::class), false);
    }

    /**
     * Creates the action that soft deletes a Content Type definition
     */
    public function makeDeleteAction(ContainerInterface $container): SetDeletedAction
    {
        return new SetDeletedAction($container->get(DefinitionService::class), true);
    }

    /**
     * Creates the action that restores a Content Type definition
     */
    public function makeRestoreAction(ContainerInterface $container): SetDeletedAction
    {
        return new SetDeletedAction($container->get(DefinitionService::class), false);
    }
}
