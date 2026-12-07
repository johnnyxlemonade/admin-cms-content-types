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

use Lemonade\Admin\Action\ModuleActionDefinition;
use Lemonade\Admin\Action\ModuleActionRegistry;
use Lemonade\Admin\Action\Presentation\ConfirmationDefinition;
use Lemonade\Admin\DataGrid\DataGridRegistry;
use Lemonade\Admin\Editor\EditorRegistry;
use Lemonade\Admin\Localization\ClientTranslationGroupRegistry;
use Lemonade\Admin\Module\AdminModuleContributionLoader;
use Lemonade\Admin\Page\ModulePageRegistry;
use Lemonade\Admin\Routing\AdminRouteRegistrarRegistry;
use Lemonade\Cms\ContentTypes\DataGrid\ContentTypesDataGrid;
use Lemonade\Cms\ContentTypes\Editor\ContentTypesEditor;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\UniqueValueIdentity;
use Lemonade\Cms\ContentTypes\Models\ContentTypeModel;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Public\PublishedRecordReadModel;
use Lemonade\Cms\ContentTypes\Record\ContentTypeBootstrapSnapshot;
use Lemonade\Cms\ContentTypes\Record\RecordProviderFactory;
use Lemonade\Cms\ContentTypes\Record\RecordRegistration;
use Lemonade\Cms\ContentTypes\Record\RelationOptionsController;
use Lemonade\Cms\ContentTypes\Record\RelationOptionsRouteRegistrar;
use Lemonade\Cms\ContentTypes\Validation\UniqueFieldValuesRule;
use Lemonade\Framework\Container\ContainerBuilderInterface;
use Lemonade\Framework\Container\ContainerInterface;
use Lemonade\Framework\Core\BootableServiceProviderInterface;
use Lemonade\Framework\Core\ServiceProviderInterface;
use Lemonade\Framework\Localization\TranslationResourceRegistry;
use Lemonade\Framework\Validation\Rule\RuleRegistry;
use Lemonade\Framework\View\ViewResourceRegistry;

/**
 * Registers Content Types services and runtime integrations
 */
final readonly class CmsContentTypesServiceProvider implements ServiceProviderInterface, BootableServiceProviderInterface
{
    private CmsContentTypesServiceFactory $services;

    /**
     * Prepares service construction without resolving runtime dependencies
     */
    public function __construct()
    {
        $this->services = new CmsContentTypesServiceFactory();
    }

    /**
     * Declares scoped Content Types services and shared field and route definitions
     */
    public function register(ContainerBuilderInterface $container): void
    {
        $container->scoped(RecordProviderFactory::class, $this->services->makeRecordProviderFactory(...));
        $container->scoped(RelationOptionsController::class, RelationOptionsController::class);
        $container->scoped(PublishedRecordReadModel::class, PublishedRecordReadModel::class);
        $container->scoped(ContentTypeBootstrapSnapshot::class, $this->services->makeBootstrapSnapshot(...));
        $container->scoped(DefinitionModel::class, $this->services->makeDefinitionModel(...));
        $container->scoped(RecordModel::class, $this->services->makeRecordModel(...));
        $container->scoped(UniqueFieldValuesRule::class, UniqueFieldValuesRule::class);

        $container->singleton(RelationOptionsRouteRegistrar::class, RelationOptionsRouteRegistrar::class);
        $container->singleton(FieldTypeRegistry::class, $this->services->makeFieldTypeRegistry(...));
        $container->singleton(UniqueValueIdentity::class, UniqueValueIdentity::class);

        $container->scoped('content-types.create', $this->services->makeCreateAction(...));
        $container->scoped('content-types.save', $this->services->makeSaveAction(...));
        $container->scoped('content-types.enable', $this->services->makeEnableAction(...));
        $container->scoped('content-types.disable', $this->services->makeDisableAction(...));
        $container->scoped('content-types.delete', $this->services->makeDeleteAction(...));
        $container->scoped('content-types.restore', $this->services->makeRestoreAction(...));

        $container->scoped(ContentTypesEditor::class, ContentTypesEditor::class);
        $container->scoped(ContentTypeModel::class, ContentTypeModel::class);
        $container->scoped(ContentTypesDataGrid::class, ContentTypesDataGrid::class);
        $container->scoped(ContentTypesModulePageProvider::class, ContentTypesModulePageProvider::class);
    }

    /**
     * Connects static Admin integrations and defers dynamic record contributions
     */
    public function boot(ContainerInterface $container): void
    {
        $container->get(TranslationResourceRegistry::class)->register(__DIR__ . '/Resources/lang', ModuleManifest::CODE);
        $container->get(RuleRegistry::class)->addRule(
            UniqueFieldValuesRule::NAME,
            UniqueFieldValuesRule::class,
        );
        $container->get(ViewResourceRegistry::class)->register('content-types', __DIR__ . '/Resources/views');
        $container->get(AdminRouteRegistrarRegistry::class)->register($container->get(RelationOptionsRouteRegistrar::class));
        $container->get(EditorRegistry::class)->register(ModuleManifest::CODE, ContentTypesEditor::class);
        $container->get(ModulePageRegistry::class)->registerEditor(ModuleManifest::CODE, ContentTypesModulePageProvider::class);

        foreach (['create', 'save'] as $action) {
            $container->get(ModuleActionRegistry::class)->register(
                ModuleManifest::CODE,
                new ModuleActionDefinition(
                    key: $action,
                    permission: ModuleManifest::CODE . '.manage_definitions',
                    labelKey: 'content-types.actions.' . $action,
                ),
                'content-types.' . $action,
            );
        }

        foreach (['enable', 'disable', 'delete', 'restore'] as $action) {
            $container->get(ModuleActionRegistry::class)->register(
                ModuleManifest::CODE,
                new ModuleActionDefinition(
                    key: $action,
                    permission: ModuleManifest::CODE . '.manage_definitions',
                    labelKey: 'content-types.actions.' . $action,
                    confirmation: new ConfirmationDefinition(
                        messageKey: 'content-types.confirm.' . $action,
                        titleKey: 'content-types.actions.' . $action,
                    ),
                    refreshGrid: true,
                ),
                'content-types.' . $action,
            );
        }

        $container->get(ClientTranslationGroupRegistry::class)->register('content-types');
        $container->get(ClientTranslationGroupRegistry::class)->register('records');

        $services = $this->services;
        $container->get(AdminModuleContributionLoader::class)->defer(
            static function (?ContainerInterface $scope) use ($container, $services): void {
                $runtime = $scope ?? $container;
                $snapshot = $scope === null
                    ? $services->makeBootstrapSnapshot($runtime)
                    : $scope->get(ContentTypeBootstrapSnapshot::class);

                RecordRegistration::register($runtime, $snapshot->modules(), $snapshot->fields());
            },
        );

        $container->get(DataGridRegistry::class)->register(ModuleManifest::CODE, ContentTypesDataGrid::class);
        $container->get(ModulePageRegistry::class)->registerIndex(ModuleManifest::CODE, ContentTypesModulePageProvider::class);
    }
}
