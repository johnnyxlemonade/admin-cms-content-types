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

use Lemonade\Admin\Action\Presentation\ModuleActionPresentationFactory;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Cms\Content\CmsContentDataGrid;
use Lemonade\Admin\DataGrid\Action\DataGridRowActionDefinition;
use Lemonade\Admin\DataGrid\Cell\DateTimeCell;
use Lemonade\Admin\DataGrid\Cell\ScalarCell;
use Lemonade\Admin\DataGrid\Cell\StackedCell;
use Lemonade\Admin\DataGrid\Cell\StatusCell;
use Lemonade\Admin\DataGrid\Cell\StatusVariant;
use Lemonade\Admin\DataGrid\Contract\DataGridProviderInterface;
use Lemonade\Admin\DataGrid\DataGridColumnDefinition;
use Lemonade\Admin\DataGrid\DataGridDefinition;
use Lemonade\Admin\DataGrid\DataGridFilterDefinition;
use Lemonade\Admin\DataGrid\DataGridResult;
use Lemonade\Admin\DataGrid\DataGridRowDefinition;
use Lemonade\Admin\DataGrid\Query\DataGridQuery;
use Lemonade\Admin\Icon\AdminIcon;
use Lemonade\Admin\Localization\LanguageRegistry;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Select\SelectOptionDefinition;
use Lemonade\Admin\Select\StaticSelectOptionSource;
use Lemonade\Cms\CmsPublicationState;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Cms\ContentTypes\Models\RecordGridProjection;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\UrlGenerator;

/**
 * Provides the Admin grid for records of one Content Type
 */
final readonly class RecordDataGrid implements DataGridProviderInterface
{
    public function __construct(
        private RecordModule $module,
        private RecordValues $values,
        private FieldTypeRegistry $types,
        private CmsContentReadModel $content,
        private AuthorizationService $authorization,
        private TranslatorInterface $translator,
        private ModuleActionPresentationFactory $actionPresentation,
        private AdminModuleRouteResolver $routes,
        private UrlGenerator $urls,
        private LanguageRegistry $languages,
        private CmsContentDataGrid $contentGrid,
        private RecordModel $records,
    ) {}

    public function permission(): string
    {
        return $this->module->code() . '.view_own';
    }

    public function dataGridDefinition(): DataGridDefinition
    {
        $fields = $this->gridFields();

        return new DataGridDefinition(
            id: $this->module->code(),
            columns: [
                new DataGridColumnDefinition('title', 'records.fields.title', 'title'),
                new DataGridColumnDefinition('state', 'records.fields.publication_state', 'state'),
                new DataGridColumnDefinition('publishedAt', 'records.fields.published_at', 'publishedAt', configurable: true),
                new DataGridColumnDefinition(
                    key: 'owner',
                    translationKey: 'records.fields.owner',
                    class: 'd-none d-xl-table-cell',
                    configurable: true,
                    visibleByDefault: false,
                ),
                new DataGridColumnDefinition('createdAt', 'records.fields.created_at', configurable: true, visibleByDefault: false),
                new DataGridColumnDefinition(
                    key: 'updatedAt',
                    translationKey: 'records.fields.updated_at',
                    sortKey: 'updatedAt',
                    class: 'd-none d-xl-table-cell',
                    configurable: true,
                    visibleByDefault: false,
                ),
                new DataGridColumnDefinition('deletedAt', 'records.fields.deleted_at', configurable: true, visibleByDefault: false),
                ...$this->customColumns($fields),
                new DataGridColumnDefinition('actions', 'admin.common.actions'),
            ],
            searchEnabled: true,
            filters: [
                ...$this->customFilters($fields),
                new DataGridFilterDefinition(
                    key: 'status',
                    optionSource: new StaticSelectOptionSource(
                        options: [
                            new SelectOptionDefinition('active', $this->translator->get('records.list.active')),
                            new SelectOptionDefinition('deleted', $this->translator->get('records.list.deleted')),
                        ],
                    ),
                ),
                new DataGridFilterDefinition('state', new StaticSelectOptionSource([
                    new SelectOptionDefinition('new', $this->translator->get('admin.status.new')),
                    new SelectOptionDefinition('draft', $this->translator->get('admin.status.draft')),
                    new SelectOptionDefinition('published', $this->translator->get('admin.status.published')),
                ])),
                new DataGridFilterDefinition('locale', new StaticSelectOptionSource(array_map(
                    fn(array $language): SelectOptionDefinition => new SelectOptionDefinition($language['code'], $language['name']),
                    $this->content->dataGridLocales(),
                ))),
            ],
            defaultSortKey: 'publishedAt',
            defaultSortDirection: 'desc',
            defaultPageSize: 25,
            maximumPageSize: 100,
            defaultView: 'active',
            showAllView: false,
        );
    }

    public function execute(DataGridQuery $query): DataGridResult
    {
        $canViewAll = $this->authorization->hasPermission($this->module->code() . '.view');
        $ownerId = $canViewAll ? null : $this->authorization->currentUserId();
        if (!$canViewAll && $ownerId === null) {
            return new DataGridResult([], $query->page(), $query->pageSize(), 0);
        }

        $gridFields = [];
        $relationFields = [];
        $scalarFields = [];
        $storageByFieldId = [];
        $optionLabelsByFieldId = [];
        foreach ($this->values->activeFields() as $field) {
            $fieldId = (int) $field['id'];
            if ($field['kind'] === 'relation') {
                $gridFields[] = $field;
                $relationFields[] = $field;
                continue;
            }

            $storage = $this->types->get((string) $field['kind'])->storage();
            if ($storage === null) {
                continue;
            }
            $gridFields[] = $field;
            $scalarFields[] = $field;
            $storageByFieldId[$fieldId] = $storage;
            if ($storage === 'option') {
                $optionLabelsByFieldId[$fieldId] = array_column($field['options'], 'name', 'id');
            }
        }

        $targetIdsByType = [];
        foreach ($relationFields as $field) {
            $filter = $query->filter('field_' . $field['id']);
            if ($filter === null) {
                continue;
            }
            $targetId = filter_var($filter, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($targetId)) {
                return new DataGridResult([], $query->page(), $query->pageSize(), 0);
            }
            $targetTypeId = (int) $field['relation_target_type_id'];
            $targetIdsByType[$targetTypeId][$targetId] = true;
        }
        foreach ($targetIdsByType as $targetTypeId => $targetIds) {
            $targetModule = 'cms.type_' . $targetTypeId;
            $targets = $this->records->relationTargets(
                typeId: $targetTypeId,
                ids: array_map(intval(...), array_keys($targetIds)),
            );
            foreach (array_keys($targetIds) as $targetId) {
                $target = $targets[$targetId] ?? null;
                if ($target === null) {
                    return new DataGridResult([], $query->page(), $query->pageSize(), 0);
                }
                $targetOwnerId = $target['owner_id'] === null ? null : (int) $target['owner_id'];
                if (!$this->authorization->canForOwner($targetModule . '.view', $targetModule . '.view_own', $targetOwnerId)) {
                    return new DataGridResult([], $query->page(), $query->pageSize(), 0);
                }
            }
        }
        $page = $this->contentGrid->listForDataGrid(
            $query,
            $this->languages->defaultLocale(),
            $ownerId,
            projection: new RecordGridProjection(
                fields: $gridFields,
                types: $this->types,
                records: $this->records,
            ),
        );
        $records = $page->items();
        if ($records === []) {
            return new DataGridResult([], $page->page(), $page->perPage(), $page->total());
        }
        $ids = [];
        foreach ($records as $record) {
            $ids[] = (int) $record['id'];
        }
        $locale = $query->filter('locale') ?? $this->languages->defaultLocale();
        $relations = $this->values->relationOptionsForRecords(
            sourceIds: $ids,
            locale: $locale,
            fields: $relationFields,
        );
        $booleanLabels = in_array('boolean', $storageByFieldId, true) ? [
            0 => $this->translator->get('content-types.editor.no'),
            1 => $this->translator->get('content-types.editor.yes'),
        ] : [];
        $rows = [];
        foreach ($records as $record) {
            $customCells = $this->customCells(
                row: $record,
                relations: $relations[(int) $record['id']] ?? [],
                relationFields: $relationFields,
                scalarFields: $scalarFields,
                storageByFieldId: $storageByFieldId,
                optionLabelsByFieldId: $optionLabelsByFieldId,
                booleanLabels: $booleanLabels,
            );
            $rows[] = $this->row(record: $record, customCells: $customCells);
        }

        return new DataGridResult($rows, $page->page(), $page->perPage(), $page->total());
    }

    /**
     * Builds one grid row with authorized relation labels
     *
     * @param array<string,mixed> $record
     * @param array<string,ScalarCell> $customCells
     */
    private function row(array $record, array $customCells): DataGridRowDefinition
    {
        $recordId = (int) $record['id'];
        $locale = (string) $record['locale'];
        $title = trim((string) ($record['title'] ?? ''));
        $displayTitle = $title === ''
            ? $this->translator->get('admin.datagrid.untitled')
            : $title;
        $deleted = $record['deleted_at'] !== null;
        $ownerId = $record['owner_id'] === null ? null : (int) $record['owner_id'];
        $editable = !$deleted && $this->authorization->canForOwner(
            $this->module->code() . '.edit',
            $this->module->code() . '.edit_own',
            $ownerId,
        );

        return new DataGridRowDefinition(
            id: $recordId,
            cells: [
                ...$customCells,
                'title' => new StackedCell(
                    value: $displayTitle,
                    secondary: (string) ($record['canonical_path'] ?? ''),
                    url: $editable ? $this->editUrl($recordId, $locale) : null,
                ),
                'state' => new StatusCell(
                    value: $this->publicationStateLabel((int) $record['publication_state']),
                    variant: (int) $record['publication_state'] === CmsPublicationState::Published->value ? StatusVariant::Success : StatusVariant::Muted,
                ),
                'publishedAt' => DateTimeCell::fromDatabase(
                    value: $record['published_at'] ?? null,
                    locale: $this->translator->locale(),
                    includeSeconds: false,
                ),
                'owner' => new ScalarCell((string) ($record['owner_name'] ?? '—')),
                'createdAt' => $this->auditMetadataCell($record['created_at'] ?? null, $record['created_by_name'] ?? null),
                'updatedAt' => $this->auditMetadataCell($record['updated_at'] ?? null, $record['updated_by_name'] ?? null),
                'deletedAt' => $this->auditMetadataCell($record['deleted_at'] ?? null, $record['deleted_by_name'] ?? null),
            ],
            actions: $this->rowActions(
                recordId: $recordId,
                ownerId: $ownerId,
                contentLocale: $locale,
                deleted: $deleted,
            ),
        );
    }

    private function publicationStateLabel(int $value): string
    {
        $state = CmsPublicationState::tryFrom($value) ?? CmsPublicationState::New;

        return $this->translator->get('admin.status.' . match ($state) {
            CmsPublicationState::New => 'new',
            CmsPublicationState::Draft => 'draft',
            CmsPublicationState::Published => 'published',
        });
    }

    /**
     * @return list<DataGridRowActionDefinition>
     */
    private function rowActions(
        int $recordId,
        ?int $ownerId,
        string $contentLocale,
        bool $deleted,
    ): array {
        $actions = [];
        if (!$deleted && $this->authorization->canForOwner($this->module->code() . '.edit', $this->module->code() . '.edit_own', $ownerId)) {
            $actions[] = (new DataGridRowActionDefinition(
                key: 'edit',
                label: $this->translator->get('admin.common.edit'),
                url: $this->editUrl($recordId, $contentLocale),
                method: 'GET',
            ))->withIcon(AdminIcon::PencilSquare);
        }
        $lifecycleAction = $deleted ? 'restore' : 'delete';
        $permission = $this->module->code() . '.' . $lifecycleAction;
        $canChangeLifecycle = $this->authorization->canForOwner($permission, $permission . '_own', $ownerId);
        if ($canChangeLifecycle) {
            $action = $this->actionPresentation->rowAction(
                moduleCode: $this->module->code(),
                action: $lifecycleAction,
                entityId: $recordId,
            );
            if ($action !== null) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    private function auditMetadataCell(mixed $date, mixed $actor): StackedCell
    {
        $date = trim((string) $date);
        $actor = trim((string) $actor);
        $dateCell = DateTimeCell::fromDatabase(
            value: $date,
            locale: $this->translator->locale(),
            includeSeconds: false,
        );

        return new StackedCell(
            value: (string) $dateCell->displayValue(),
            secondary: $date === '' || $actor === '' ? '—' : $actor,
        );
    }

    private function editUrl(int $recordId, ?string $contentLocale = null): string
    {
        $url = $this->urls->route(
            $this->routes->managementRouteName($this->module->segment(), 'edit'),
            ['module' => $this->module->segment(), 'id' => $recordId],
        );

        return $contentLocale === null ? $url : $url . '?locale=' . rawurlencode($contentLocale);
    }

    /**
     * @param list<array<string,mixed>> $fields
     * @return list<DataGridColumnDefinition>
     */
    private function customColumns(array $fields): array
    {
        return array_map(static fn(array $field): DataGridColumnDefinition => new DataGridColumnDefinition(
            'field_' . $field['id'],
            '',
            in_array($field['kind'], ['richtext', 'relation'], true) ? null : 'field_' . $field['id'],
            configurable: true,
            visibleByDefault: false,
            label: (string) $field['name'],
        ), $fields);
    }

    /**
     * @param list<array<string,mixed>> $fields
     * @return list<DataGridFilterDefinition>
     */
    private function customFilters(array $fields): array
    {
        $filters = [];
        foreach ($fields as $field) {
            if ($field['kind'] === 'relation') {
                $filters[] = new DataGridFilterDefinition(
                    'field_' . $field['id'],
                    new StaticSelectOptionSource([]),
                    label: (string) $field['name'],
                    allLabelKey: 'records.filters.all_values',
                    valuePattern: '/^[1-9][0-9]{0,18}$/D',
                    asyncUrl: $this->urls->route('admin.cms.content-types.relation-options', [
                        'field' => $field['id'],
                        'locale' => $this->translator->locale() ?? $this->languages->defaultLocale(),
                    ]),
                );
                continue;
            }
            $storage = $this->types->get((string) $field['kind'])->storage();
            $options = [];
            if ($storage === 'boolean') {
                foreach (['0' => 'no', '1' => 'yes'] as $value => $key) {
                    $options[] = new SelectOptionDefinition((string) $value, $field['name'] . ': ' . $this->translator->get('content-types.editor.' . $key));
                }
            } elseif ($storage === 'option') {
                foreach ($field['options'] as $option) {
                    if ($option['archived_at'] === null) {
                        $options[] = new SelectOptionDefinition((string) $option['code'], $field['name'] . ': ' . $option['name']);
                    }
                }
            }
            if (isset(RecordModel::FILTERS[$storage])) {
                [$inputType, $pattern] = RecordModel::FILTERS[$storage];
                $filters[] = new DataGridFilterDefinition(
                    'field_' . $field['id'],
                    new StaticSelectOptionSource([]),
                    label: (string) $field['name'],
                    inputType: $inputType,
                    valuePattern: $pattern,
                );
            }
            if ($options !== []) {
                $filters[] = new DataGridFilterDefinition(
                    'field_' . $field['id'],
                    new StaticSelectOptionSource($options),
                    label: (string) $field['name'],
                    allLabelKey: 'records.filters.all_values',
                );
            }
        }
        return $filters;
    }

    /**
     * Renders configured scalar and relation cells for one row
     *
     * @param array<string,mixed> $row
     * @param array<int,array<int,string>> $relations
     * @param list<array<string,mixed>> $relationFields
     * @param list<array<string,mixed>> $scalarFields
     * @param array<int,string> $storageByFieldId
     * @param array<int,array<int|string,string>> $optionLabelsByFieldId
     * @param array<int,string> $booleanLabels
     * @return array<string,ScalarCell>
     */
    private function customCells(
        array $row,
        array $relations,
        array $relationFields,
        array $scalarFields,
        array $storageByFieldId,
        array $optionLabelsByFieldId,
        array $booleanLabels,
    ): array {
        $cells = [];
        foreach ($relationFields as $field) {
            $fieldId = (int) $field['id'];
            $labels = array_values($relations[$fieldId] ?? []);
            $cells['field_' . $fieldId] = new ScalarCell($labels === [] ? '—' : implode(', ', $labels));
        }
        foreach ($scalarFields as $field) {
            $fieldId = (int) $field['id'];
            $key = 'field_' . $fieldId;
            $value = $row[$key] ?? null;
            $storage = $storageByFieldId[$fieldId];
            if ($storage === 'option' && $value !== null) {
                $value = $optionLabelsByFieldId[$fieldId][$value] ?? '';
            } elseif ($storage === 'boolean' && $value !== null) {
                $value = $booleanLabels[(int) $value === 1 ? 1 : 0];
            } elseif ($storage === 'decimal' && $value !== null) {
                $value = $this->formatDecimal((string) $value);
            }
            $cells[$key] = new ScalarCell($value === null ? '—' : strip_tags((string) $value));
        }
        return $cells;
    }

    /**
     * Formats an exact stored decimal without losing significant digits
     */
    private function formatDecimal(string $value): string
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        if ($value === '-0') {
            $value = '0';
        }

        return match ($this->translator->locale()) {
            'en' => $value,
            default => str_replace('.', ',', $value),
        };
    }

    /**
     * Returns active fields supported by grid projection
     *
     * @return list<array<string,mixed>>
     */
    private function gridFields(): array
    {
        return array_values(array_filter(
            $this->values->activeFields(),
            fn(array $field): bool => $field['kind'] === 'relation'
                || $this->types->get((string) $field['kind'])->storage() !== null,
        ));
    }
}
