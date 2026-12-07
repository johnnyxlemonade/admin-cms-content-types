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

use Lemonade\Admin\Action\Presentation\AdminActionFormDefinition;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\DataGrid\DataGridIndexViewModel;
use Lemonade\Admin\DataGrid\DataGridPrimaryAction;
use Lemonade\Admin\Icon\AdminIcon;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Page\Contract\ModuleIndexPageProviderInterface;
use Lemonade\Admin\Page\ModulePage;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\UrlGenerator;

/**
 * Builds the Admin index page for one Content Type
 *
 * @internal
 */
final readonly class RecordIndexPageProvider implements ModuleIndexPageProviderInterface
{
    public function __construct(
        private RecordModule $module,
        private RecordDataGrid $grid,
        private AuthorizationService $authorization,
        private TranslatorInterface $translator,
        private UrlGenerator $urls,
        private AdminModuleRouteResolver $routes,
    ) {}

    public function indexPermission(): string
    {
        return $this->module->code() . '.view_own';
    }

    public function index(string $locale): ModulePage
    {
        $viewModel = new DataGridIndexViewModel(
            moduleCode: $this->module->segment(),
            title: $this->module->name(),
            description: $this->translator->get('records.list.description'),
            endpoint: $this->urls->route(
                name: 'admin.api.datagrid.index',
                params: ['module' => $this->module->segment()],
            ),
            definition: $this->grid->dataGridDefinition(),
            primaryAction: $this->createAction(),
            loadingText: $this->translator->get('records.list.loading'),
            emptyText: $this->translator->get('records.list.empty'),
            errorText: $this->translator->get('admin.datagrid.errorDescription'),
            translationGroup: 'records',
            translateTitle: false,
        );

        return new ModulePage(
            view: 'admin::datagrid.index',
            title: $viewModel->title(),
            data: ['dataGrid' => $viewModel, 'locale' => $locale],
        );
    }

    private function createAction(): ?DataGridPrimaryAction
    {
        if (!$this->module->enabled() || !$this->authorization->hasPermission($this->module->code() . '.create')) {
            return null;
        }

        return DataGridPrimaryAction::action(
            translationKey: 'records.actions.create',
            icon: AdminIcon::PlusLg,
            form: new AdminActionFormDefinition(
                id: 'content-record-create-form',
                action: $this->urls->route(
                    name: $this->routes->managementRouteName($this->module->segment(), 'store'),
                    params: ['module' => $this->module->segment()],
                ),
                actionUrl: $this->urls->route(
                    name: $this->routes->managementRouteName($this->module->segment(), 'ajax.create'),
                    params: ['module' => $this->module->segment()],
                ),
                actionKey: 'create',
                navigateToEditAfterCreate: true,
            ),
        );
    }
}
