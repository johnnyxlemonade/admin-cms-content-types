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

use InvalidArgumentException;
use Lemonade\Admin\Action\Contract\ModuleActionHandlerInterface;
use Lemonade\Admin\Action\Presentation\ModuleActionPresentationFactory;
use Lemonade\Admin\Action\StandardEditorAction;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Cms\Content\Action\CmsContentAction;
use Lemonade\Admin\Cms\Content\Action\CmsContentActionType;
use Lemonade\Admin\Cms\Content\CmsAdminRuntime;
use Lemonade\Admin\Cms\Content\CmsContentDataGrid;
use Lemonade\Admin\DataGrid\Contract\DataGridProviderInterface;
use Lemonade\Admin\Editor\Contract\EditorProviderInterface;
use Lemonade\Admin\Editor\EditorDispatcher;
use Lemonade\Admin\Identity\LocalActorGuard;
use Lemonade\Admin\Identity\LocalUserDirectory;
use Lemonade\Admin\Localization\LanguageRegistry;
use Lemonade\Admin\Module\AdminModuleRegistry;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Module\Contract\ModuleProviderFactoryInterface;
use Lemonade\Admin\Page\Contract\ModuleEditorPageProviderInterface;
use Lemonade\Admin\Page\Contract\ModuleIndexPageProviderInterface;
use Lemonade\Admin\Presentation\AdminFileUploadComponent;
use Lemonade\Cms\Content\CmsContentDefinition;
use Lemonade\Cms\Content\CmsContentLifecycle;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\Content\CmsDomainMapping;
use Lemonade\Cms\Content\Models\CmsContentModel;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Field\FieldValidation;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\Routing\Cms\CmsRouteReservationService;
use Lemonade\Framework\Container\ContainerInterface;
use Lemonade\Framework\Database\Database;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\UrlGenerator;
use Lemonade\Framework\Support\Slug\Slugger;

/**
 * Creates standard Admin providers for dynamic Content Types
 */
final readonly class RecordProviderFactory implements ModuleProviderFactoryInterface
{
    public function __construct(private ContainerInterface $container) {}

    public function createProvider(string $moduleCode, string $contract, ?string $action = null): object
    {
        $module = $this->container->get(AdminModuleRegistry::class)->definition($moduleCode);
        if (!$module instanceof RecordModule) {
            throw new InvalidArgumentException('Not a content type runtime.');
        }

        return match ($contract) {
            ModuleActionHandlerInterface::class => $this->createActionProvider(
                module: $module,
                moduleCode: $moduleCode,
                action: $action,
            ),
            EditorProviderInterface::class => $this->createEditorProvider(module: $module),
            DataGridProviderInterface::class => $this->createDataGridProvider(module: $module),
            ModuleIndexPageProviderInterface::class => $this->createIndexPageProvider(module: $module),
            ModuleEditorPageProviderInterface::class => $this->createEditorPageProvider(module: $module),
            default => throw new InvalidArgumentException('Unsupported content runtime capability.'),
        };
    }

    private function createActionProvider(RecordModule $module, string $moduleCode, ?string $action): ModuleActionHandlerInterface
    {
        if ($action === 'create') {
            return StandardEditorAction::create($this->container->get(EditorDispatcher::class), $moduleCode);
        }
        if ($action === 'save') {
            return StandardEditorAction::save($this->container->get(EditorDispatcher::class), $moduleCode);
        }

        $actionType = CmsContentActionType::from((string) $action);
        $definition = $module->contentDefinition();
        $database = $this->container->get(Database::class);
        $routes = $this->container->get(CmsRouteReservationService::class);
        $values = $this->createValues(module: $module, routes: $routes);
        $read = new CmsContentReadModel(database: $database, definition: $definition);

        return new CmsContentAction(
            lifecycle: $this->createLifecycle(
                module: $module,
                values: $values,
                definition: $definition,
                database: $database,
                routes: $routes,
            ),
            content: $read,
            actors: $this->container->get(LocalActorGuard::class),
            authorization: $this->container->get(AuthorizationService::class),
            type: $actionType,
            permissionIdentity: $moduleCode,
            translationGroup: 'records',
        );
    }

    private function createEditorProvider(RecordModule $module): EditorProviderInterface
    {
        $definition = $module->contentDefinition();
        $database = $this->container->get(Database::class);
        $routes = $this->container->get(CmsRouteReservationService::class);
        $values = $this->createValues(module: $module, routes: $routes);
        $read = new CmsContentReadModel(database: $database, definition: $definition);

        return new RecordEditor(
            module: $module,
            values: $values,
            content: $read,
            service: $this->createLifecycle(
                module: $module,
                values: $values,
                definition: $definition,
                database: $database,
                routes: $routes,
            ),
            languages: $this->container->get(LanguageRegistry::class),
            actors: $this->container->get(LocalActorGuard::class),
            validation: $this->container->get(RecordEditorValidationSchema::class),
            routes: $this->container->get(AdminModuleRouteResolver::class),
            urls: $this->container->get(UrlGenerator::class),
            authorization: $this->container->get(AuthorizationService::class),
            translator: $this->container->get(TranslatorInterface::class),
        );
    }

    private function createDataGridProvider(RecordModule $module): DataGridProviderInterface
    {
        $definition = $module->contentDefinition();
        $database = $this->container->get(Database::class);
        $values = $this->createValues(module: $module, routes: null);
        $read = new CmsContentReadModel(database: $database, definition: $definition);

        return $this->createDataGrid(
            module: $module,
            values: $values,
            read: $read,
            database: $database,
            definition: $definition,
        );
    }

    private function createValues(RecordModule $module, ?CmsRouteReservationService $routes): RecordValues
    {
        return new RecordValues(
            module: $module,
            definitions: $this->container->get(DefinitionModel::class),
            model: $this->container->get(RecordModel::class),
            types: $this->container->get(FieldTypeRegistry::class),
            validation: $this->container->get(FieldValidation::class),
            authorization: $this->container->get(AuthorizationService::class),
            routes: $routes,
        );
    }

    /**
     * @return CmsContentLifecycle<RecordData>
     */
    private function createLifecycle(
        RecordModule $module,
        RecordValues $values,
        CmsContentDefinition $definition,
        Database $database,
        CmsRouteReservationService $routes,
    ): CmsContentLifecycle {
        return new CmsContentLifecycle(
            definition: $definition,
            model: new CmsContentModel($database, $definition),
            mapping: new CmsDomainMapping(RecordData::class),
            routes: $routes,
            slugger: $this->container->get(Slugger::class),
            runtime: $this->container->get(CmsAdminRuntime::class),
            valueWriter: $values,
            routeBaseProvider: $module->routeBaseRelationFieldId() === null ? null : $values,
        );
    }

    private function createDataGrid(
        RecordModule $module,
        RecordValues $values,
        CmsContentReadModel $read,
        Database $database,
        CmsContentDefinition $definition,
    ): RecordDataGrid {
        return new RecordDataGrid(
            module: $module,
            values: $values,
            types: $this->container->get(FieldTypeRegistry::class),
            content: $read,
            authorization: $this->container->get(AuthorizationService::class),
            translator: $this->container->get(TranslatorInterface::class),
            actionPresentation: $this->container->get(ModuleActionPresentationFactory::class),
            routes: $this->container->get(AdminModuleRouteResolver::class),
            urls: $this->container->get(UrlGenerator::class),
            languages: $this->container->get(LanguageRegistry::class),
            contentGrid: new CmsContentDataGrid($database, $definition),
            records: $this->container->get(RecordModel::class),
        );
    }

    private function createIndexPageProvider(RecordModule $module): RecordIndexPageProvider
    {
        $definition = $module->contentDefinition();
        $database = $this->container->get(Database::class);
        $values = $this->createValues(module: $module, routes: null);
        $read = new CmsContentReadModel(database: $database, definition: $definition);

        return new RecordIndexPageProvider(
            module: $module,
            grid: $this->createDataGrid(
                module: $module,
                values: $values,
                read: $read,
                database: $database,
                definition: $definition,
            ),
            authorization: $this->container->get(AuthorizationService::class),
            translator: $this->container->get(TranslatorInterface::class),
            urls: $this->container->get(UrlGenerator::class),
            routes: $this->container->get(AdminModuleRouteResolver::class),
        );
    }

    private function createEditorPageProvider(RecordModule $module): RecordPageProvider
    {
        $definition = $module->contentDefinition();
        $database = $this->container->get(Database::class);
        $routeReservations = $this->container->get(CmsRouteReservationService::class);
        $values = $this->createValues(module: $module, routes: $routeReservations);
        $read = new CmsContentReadModel(database: $database, definition: $definition);
        $urls = $this->container->get(UrlGenerator::class);
        $routes = $this->container->get(AdminModuleRouteResolver::class);

        return new RecordPageProvider(
            module: $module,
            values: $values,
            authorization: $this->container->get(AuthorizationService::class),
            translator: $this->container->get(TranslatorInterface::class),
            urls: $urls,
            routes: $routes,
            adminEditorDefinitions: new RecordEditorDefinition(
                module: $module,
                values: $values,
                types: $this->container->get(FieldTypeRegistry::class),
                urls: $urls,
                routes: $routes,
            ),
            users: $this->container->get(LocalUserDirectory::class),
            files: $this->container->get(AdminFileUploadComponent::class),
            content: $read,
        );
    }
}
