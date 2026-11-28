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

namespace Lemonade\Cms\ContentTypes\Tests\Integration;

use Lemonade\Admin\Action\ModuleActionDefinition;
use Lemonade\Admin\Action\ModuleActionRegistry;
use Lemonade\Admin\Action\Presentation\ModuleActionPresentationFactory;
use Lemonade\Admin\Auth\AuthenticatedUser;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Cms\Content\CmsContentDataGrid;
use Lemonade\Admin\DataGrid\Query\DataGridQuery;
use Lemonade\Admin\Editor\AdminEditor\Field\SelectField;
use Lemonade\Admin\Editor\AdminEditor\Layout\FieldGroupBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\SectionBlock;
use Lemonade\Admin\Editor\AdminEditor\Rendering\AdminEditorFieldRenderer;
use Lemonade\Admin\Editor\AdminEditor\Rendering\AdminEditorRenderContext;
use Lemonade\Admin\Editor\AdminEditor\Rendering\AdminEditorRenderer;
use Lemonade\Admin\Localization\LanguageRegistry;
use Lemonade\Admin\Module\AdminModuleRegistry;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Navigation\AdminNavigationGroupRegistry;
use Lemonade\Admin\Routing\AdminModuleRouteRegistrar;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\ContentTypes\Models\DefinitionModel;
use Lemonade\Cms\ContentTypes\Models\RecordGridProjection;
use Lemonade\Cms\ContentTypes\Models\RecordModel;
use Lemonade\Cms\ContentTypes\Record\RecordData;
use Lemonade\Cms\ContentTypes\Record\RecordDataGrid;
use Lemonade\Cms\ContentTypes\Record\RecordEditorDefinition;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Cms\ContentTypes\Record\RecordValues;
use Lemonade\Cms\ContentTypes\Record\RelationOptionsController;
use Lemonade\Cms\ContentTypes\Record\RelationOptionsRouteRegistrar;
use Lemonade\Cms\ContentTypes\Tests\Integration\Support\ContentTypesIntegrationEnvironment;
use Lemonade\Framework\Cache\CacheManager;
use Lemonade\Framework\Cache\Store\ArrayCacheItemPool;
use Lemonade\Framework\Core\Http\ResponseBuilder;
use Lemonade\Framework\Http\Response\Responses;
use Lemonade\Framework\Localization\Config\LocalizationConfig;
use Lemonade\Framework\Localization\Config\LocalizationUrlConfig;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\Router;
use Lemonade\Framework\Routing\UrlGenerator;
use Lemonade\Framework\Security\Csrf\CsrfTokenManager;
use Lemonade\Framework\Security\Csrf\CsrfViewHelper;
use Lemonade\Framework\Session\Contract\SessionInterface;
use Lemonade\Framework\View\View;
use Lemonade\Framework\View\ViewHelpers;
use Lemonade\Framework\View\ViewResourceRegistry;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Verifies Admin projections, editor rendering and authorized relation options
 */
final class RecordAdminPresentationIntegrationTest extends TestCase
{
    private ?ContentTypesIntegrationEnvironment $environment = null;

    /**
     * Starts each scenario with a fresh dedicated schema and technical services
     */
    protected function setUp(): void
    {
        parent::setUp();

        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);

        $this->environment = new ContentTypesIntegrationEnvironment($translator);
        $this->environment->migrate();
    }

    /**
     * Removes this scenario's schema and releases its database connection
     */
    protected function tearDown(): void
    {
        if (isset($this->environment)) {
            $this->environment->close();
        }

        parent::tearDown();
    }

    /**
     * Applies precise decimal, date and option filters with owner scope
     */
    public function testFiltersScalarGridColumnsWithOwnerScope(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $fieldIdsByKind = [];

        foreach (['decimal', 'date', 'select'] as $kind) {
            $fieldIdsByKind[$kind] = $definitions->saveField($typeId, null, [
                'name' => $kind,
                'code' => $kind,
                'kind' => $kind,
                'row_id' => $rowId,
                'localized' => 1,
            ]);
        }

        $definitions->saveField($typeId, $fieldIdsByKind['decimal'], ['decimal_places' => 8]);
        $definitions->saveOptions($fieldIdsByKind['select'], [['code' => 'first', 'name' => 'First']]);

        $id = $lifecycle->createDraft(7, 'cs');
        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $fieldIdsByKind['decimal'] => '1234567890123456.12345678',
            'field_' . $fieldIdsByKind['date'] => '2028-02-29',
            'field_' . $fieldIdsByKind['select'] => 'first',
        ];

        $lifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));
        $grid = new CmsContentDataGrid($database, $module->contentDefinition());
        $projection = new RecordGridProjection($definitions->fields($typeId), $fieldTypes, new RecordModel($database, $fieldTypes));
        $query = new DataGridQuery(1, 25, 'field_' . $fieldIdsByKind['decimal'], 'desc', '', ['field_' . $fieldIdsByKind['select'] => 'first']);

        self::assertSame(1, $grid->listForDataGrid($query, 'cs', 7, projection: $projection)->total());
        self::assertSame(0, $grid->listForDataGrid($query, 'cs', 9, projection: $projection)->total());

        $numericQuery = new DataGridQuery(
            1,
            25,
            'field_' . $fieldIdsByKind['decimal'],
            'asc',
            '',
            ['field_' . $fieldIdsByKind['decimal'] => '1234567890123456.12345678'],
        );

        self::assertSame(1, $grid->listForDataGrid($numericQuery, 'cs', projection: $projection)->total());

        $dateQuery = new DataGridQuery(1, 25, 'title', 'asc', '', ['field_' . $fieldIdsByKind['date'] => '2028-02-28']);

        self::assertSame(0, $grid->listForDataGrid($dateQuery, 'cs', projection: $projection)->total());
    }

    /**
     * Combines relation and scalar filters before database pagination
     */
    public function testFiltersAndPaginatesRelationGridColumns(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);

        $selectFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Select',
            'code' => 'select',
            'kind' => 'select',
            'row_id' => $rowId,
            'localized' => 1,
        ]);
        $definitions->saveOptions($selectFieldId, [[
            'code' => 'first',
            'name' => 'First',
        ], [
            'code' => 'second',
            'name' => 'Second',
        ]]);
        $fieldIdsByKind = ['select' => $selectFieldId];
        $input = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
            'field_' . $selectFieldId => 'first',
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));
        $grid = new CmsContentDataGrid($database, $module->contentDefinition());

        $relationProjection = new RecordGridProjection($definitions->fields($typeId), $fieldTypes, $recordModel);
        $relationQuery = new DataGridQuery(
            1,
            1,
            'title',
            'asc',
            '',
            [
                'field_' . $relationFieldId => (string) $secondTargetId,
                'field_' . $fieldIdsByKind['select'] => 'first',
                'state' => 'published',
                'locale' => 'cs',
            ],
        );
        $relationPage = $grid->listForDataGrid($relationQuery, 'cs', projection: $relationProjection);

        self::assertSame(1, $relationPage->total());
        self::assertSame([$id], array_map(static fn(array $row): int => (int) $row['id'], $relationPage->items()));

        $nextRelationPage = new DataGridQuery(2, 1, 'title', 'asc', '', $relationQuery->filters());

        self::assertSame([], $grid->listForDataGrid($nextRelationPage, 'cs', projection: $relationProjection)->items());

        $noMatch = new DataGridQuery(
            1,
            25,
            'title',
            'asc',
            '',
            [
                'field_' . $relationFieldId => (string) $secondTargetId,
                'field_' . $fieldIdsByKind['select'] => 'second',
            ],
        );

        self::assertSame(0, $grid->listForDataGrid($noMatch, 'cs', projection: $relationProjection)->total());
    }

    /**
     * Exposes only supported system translation fields to the editor
     */
    public function testAdminTranslationHasNoSystemBodyFields(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);

        $id = $lifecycle->createDraft(7, 'cs');
        $adminTranslation = (new CmsContentReadModel($database, $module->contentDefinition()))->translation($id, 'cs');

        self::assertNotNull($adminTranslation);
        self::assertArrayNotHasKey('summary', $adminTranslation);
        self::assertArrayNotHasKey('content', $adminTranslation);
    }

    /**
     * Renders relation controls and preserves validated old-input order
     */
    public function testRendersRelationFieldsWithOrderedOldInput(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);
        $singleFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Primary',
                'code' => 'primary',
                'kind' => 'relation',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 101,
                'css_class' => 'relation-picker',
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $baseRelationInput = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];
        $relations = [
            'field_' . $singleFieldId . '_present' => '1',
            'field_' . $singleFieldId => (string) $targetId,
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ] + $baseRelationInput;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($relations), RecordData::fromEditor($relations));
        $modules = new AdminModuleRegistry(new AdminNavigationGroupRegistry());
        $modules->register($module);
        $router = new Router();
        (new AdminModuleRouteRegistrar($modules))->registerRoutes($router);
        (new RelationOptionsRouteRegistrar())->registerRoutes($router);
        $editor = (new RecordEditorDefinition(
            $module,
            new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $allowTargets),
            $fieldTypes,
            new UrlGenerator($router),
            new AdminModuleRouteResolver($modules),
        ))
            ->create(['id' => $id, 'translations' => [['publication_state' => 2]]], 'cs', true);
        $renderContext = new AdminEditorRenderContext(values: (new RecordValues(
            $module,
            $definitions,
            $recordModel,
            $fieldTypes,
            $validation,
            $allowTargets,
        ))->editorValues($id, 'cs'));
        $fieldRenderer = new AdminEditorFieldRenderer();
        $renderedRelations = [];

        foreach ($editor->tabs()[0]->blocks() as $block) {
            if (!$block instanceof SectionBlock || $block->id() !== 'content-fields') {
                continue;
            }

            foreach ($block->blocks() as $group) {
                if (!$group instanceof FieldGroupBlock) {
                    continue;
                }

                foreach ($group->columns() as $column) {
                    $field = $column->field();

                    if ($field instanceof SelectField) {
                        $renderedRelations[$field->name()] = $fieldRenderer->render($field, $renderContext, 'record-test');
                    }
                }
            }
        }

        self::assertStringContainsString('data-lemonade-option-source="async"', $renderedRelations['field_' . $singleFieldId]);
        self::assertStringContainsString('relation-picker', $renderedRelations['field_' . $singleFieldId]);
        self::assertStringContainsString('selected', $renderedRelations['field_' . $singleFieldId]);
        self::assertStringContainsString('multiple', $renderedRelations['field_' . $relationFieldId]);
        self::assertStringContainsString('data-lemonade-ordered', $renderedRelations['field_' . $relationFieldId]);

        $oldRelationInput = [
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $targetId, (string) $secondTargetId],
        ];
        $oldOptions = (new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $allowTargets))
            ->relationOptionsWithInput($id, 'cs', $oldRelationInput);

        self::assertSame([$targetId, $secondTargetId], array_keys($oldOptions[$relationFieldId]));

        $forgedInput = ['field_' . $relationFieldId => ['99999999']] + $oldRelationInput;
        $forgedOptions = (new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $allowTargets))
            ->relationOptionsWithInput($id, 'cs', $forgedInput);

        self::assertArrayNotHasKey(99999999, $forgedOptions[$relationFieldId]);

        $oldEditor = (new RecordEditorDefinition(
            $module,
            new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $allowTargets),
            $fieldTypes,
            new UrlGenerator($router),
            new AdminModuleRouteResolver($modules),
        ))
            ->create([
                'id' => $id,
                'translations' => [['publication_state' => 2]],
            ], 'cs', true, oldInput: $oldRelationInput);
        $oldContext = new AdminEditorRenderContext(values: $renderContext->values(), oldInput: $oldRelationInput);

        $oldRelationField = null;

        foreach ($oldEditor->tabs()[0]->blocks() as $block) {
            if (!$block instanceof SectionBlock || $block->id() !== 'content-fields') {
                continue;
            }

            foreach ($block->blocks() as $group) {
                if (!$group instanceof FieldGroupBlock) {
                    continue;
                }

                foreach ($group->columns() as $column) {
                    $field = $column->field();

                    if ($field instanceof SelectField && $field->name() === 'field_' . $relationFieldId) {
                        $oldRelationField = $field;
                    }
                }
            }
        }

        self::assertInstanceOf(SelectField::class, $oldRelationField);

        $html = $fieldRenderer->render($oldRelationField, $oldContext, 'record-test');
        $first = strpos($html, 'value="' . $targetId . '" selected');
        $second = strpos($html, 'value="' . $secondTargetId . '" selected');

        self::assertIsInt($first);
        self::assertIsInt($second);
        self::assertLessThan($second, $first);

        $editorHtml = $this->createEditorRenderer($router)->render($editor, $renderContext);

        self::assertStringContainsString('name="field_' . $relationFieldId . '_present"', $editorHtml);
        self::assertStringContainsString('name="field_' . $relationFieldId . '[]"', $editorHtml);
    }

    /**
     * Renders stored repeater identities through the shared editor
     */
    public function testRendersRepeaterItemsWithStableInputNames(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $id = $lifecycle->createDraft(7, 'cs');
        $relationLifecycle = $lifecycle;

        $repeaterFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Sections',
            'code' => 'sections',
            'kind' => 'repeater',
            'row_id' => $rowId,
            'sort_order' => 200,
        ]);
        $definitions->saveRepeaterFields($repeaterFieldId, [
            [
                'id' => null,
                'name' => 'Title',
                'code' => 'title',
                'kind' => 'text',
                'required' => 1,
                'localized' => 1,
            ],
        ]);
        $titleFieldId = (int) $definitions->repeaterFields($repeaterFieldId)[0]['id'];
        $input = ['locale' => 'cs', 'title' => 'Integration record', 'publication_state' => '2',
            'field_' . $repeaterFieldId . '_present' => '1',
            'field_' . $repeaterFieldId => ['order' => ['new_first'], 'items' => [
                'new_first' => ['field_' . $titleFieldId => 'Section title'],
            ]],
        ];

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($input), RecordData::fromEditor($input));

        $firstItemId = (int) $this->row($database->table('cms_content_repeater_item')->where('record_id', $id)->first())['id'];
        $modules = new AdminModuleRegistry(new AdminNavigationGroupRegistry());
        $modules->register($module);
        $router = new Router();
        (new AdminModuleRouteRegistrar($modules))->registerRoutes($router);
        (new RelationOptionsRouteRegistrar())->registerRoutes($router);
        $editor = (new RecordEditorDefinition(
            $module,
            new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $this->getEnvironment()->createAuthorization(null)),
            $fieldTypes,
            new UrlGenerator($router),
            new AdminModuleRouteResolver($modules),
        ))
            ->create(['id' => $id, 'translations' => [['publication_state' => 2]]], 'cs', true);
        $renderContext = new AdminEditorRenderContext(values: (new RecordValues(
            $module,
            $definitions,
            $recordModel,
            $fieldTypes,
            $validation,
            $this->getEnvironment()->createAuthorization(null),
        ))->editorValues($id, 'cs'));

        $editorHtml = $this->createEditorRenderer($router)->render($editor, $renderContext);

        self::assertStringContainsString('data-lemonade-repeatable-group', $editorHtml);
        self::assertStringContainsString('data-lemonade-sortable', $editorHtml);
        self::assertStringContainsString('name="field_' . $repeaterFieldId . '[order][]"', $editorHtml);
        self::assertStringContainsString(
            'name="field_' . $repeaterFieldId . '[items][' . $firstItemId . '][field_' . $titleFieldId . ']"',
            $editorHtml,
        );
    }

    /**
     * Projects relation labels and async filters without media or repeater columns
     */
    public function testProjectsRelationsAndExcludesNonScalarGridColumns(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);
        $singleFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Primary',
                'code' => 'primary',
                'kind' => 'relation',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 101,
                'css_class' => 'relation-picker',
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $baseRelationInput = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];
        $relations = [
            'field_' . $singleFieldId . '_present' => '1',
            'field_' . $singleFieldId => (string) $targetId,
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ] + $baseRelationInput;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($relations), RecordData::fromEditor($relations));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $secondPublished = [
            'locale' => 'cs',
            'title' => 'Druhý cíl',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $targetId, CmsContentInput::fromEditor($secondPublished), RecordData::fromEditor($secondPublished));

        $repeaterFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Sections',
            'code' => 'sections',
            'kind' => 'repeater',
            'row_id' => $rowId,
        ]);

        foreach (['image', 'gallery', 'file', 'files'] as $kind) {
            $definitions->saveField($typeId, null, [
                'name' => $kind,
                'code' => $kind,
                'kind' => $kind,
                'row_id' => $rowId,
            ]);
        }

        $relationQuery = new DataGridQuery(1, 25, 'title', 'asc', '', ['field_' . $relationFieldId => (string) $secondTargetId]);
        $gridProvider = $this->createGrid($module, $allowTargets);
        $gridDefinition = $gridProvider->dataGridDefinition();

        self::assertNotNull($gridDefinition->filter('field_' . $relationFieldId)?->asyncUrl());

        $columnKeys = array_map(static fn($column): string => $column->key(), $gridDefinition->columns());

        self::assertContains('field_' . $relationFieldId, $columnKeys);
        self::assertNotContains('field_' . $repeaterFieldId, $columnKeys);

        foreach ($definitions->fields($typeId) as $field) {
            if (in_array($field['kind'], ['image', 'gallery', 'file', 'files'], true)) {
                self::assertNotContains('field_' . $field['id'], $columnKeys);
            }
        }

        $gridResult = $gridProvider->execute($relationQuery);

        self::assertSame(1, $gridResult->total());

        $gridCells = $gridResult->items()[0]->toArray()['cells'];

        self::assertArrayHasKey('field_' . $relationFieldId, $gridCells);
        self::assertSame('Cílový záznam, Druhý cíl', $gridCells['field_' . $relationFieldId]);
    }

    /**
     * Returns localized selected options and rejects malformed query parameters
     */
    public function testServesLocalizedSelectedAndValidatedRelationOptions(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);
        $singleFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Primary',
                'code' => 'primary',
                'kind' => 'relation',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 101,
                'css_class' => 'relation-picker',
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $baseRelationInput = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];
        $relations = [
            'field_' . $singleFieldId . '_present' => '1',
            'field_' . $singleFieldId => (string) $targetId,
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ] + $baseRelationInput;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($relations), RecordData::fromEditor($relations));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $secondPublished = [
            'locale' => 'cs',
            'title' => 'Druhý cíl',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $targetId, CmsContentInput::fromEditor($secondPublished), RecordData::fromEditor($secondPublished));

        $psrFactory = new Psr17Factory();
        $languages = new LanguageRegistry($database, new CacheManager(new ArrayCacheItemPool()));
        $optionsController = new RelationOptionsController(
            $definitions,
            $recordModel,
            $languages,
            $allowTargets,
            new Responses(new ResponseBuilder($psrFactory, $psrFactory)),
        );
        $optionsResponse = $optionsController->index((new ServerRequest('GET', '/'))->withQueryParams([
            'field' => $relationFieldId,
            'source' => $id,
            'locale' => 'cs',
            'q' => 'Cílový',
            'page' => 1,
        ]));

        self::assertSame(200, $optionsResponse->getStatusCode());

        $optionsBody = json_decode((string) $optionsResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([[
            'value' => (string) $secondTargetId,
            'label' => 'Cílový záznam',
        ]], $optionsBody['items']);

        $unfilteredOptions = $optionsController->index((new ServerRequest('GET', '/'))->withQueryParams([
            'field' => $relationFieldId,
            'source' => $id,
            'locale' => 'cs',
        ]));
        $unfilteredBody = json_decode((string) $unfilteredOptions->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertCount(2, $unfilteredBody['items']);

        $selectedOptions = $optionsController->index((new ServerRequest('GET', '/'))->withQueryParams([
            'field' => $relationFieldId,
            'locale' => 'cs',
            'selected' => $secondTargetId,
        ]));

        self::assertSame(200, $selectedOptions->getStatusCode());

        $selectedBody = json_decode((string) $selectedOptions->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([[
            'value' => (string) $secondTargetId,
            'label' => 'Cílový záznam',
        ]], $selectedBody['items']);

        foreach ([
            ['locale' => 'xx'],
            ['page' => '0'],
            ['field' => []],
            ['q' => []],
        ] as $invalidQuery) {
            $response = $optionsController->index((new ServerRequest('GET', '/'))->withQueryParams($invalidQuery + [
                'field' => $relationFieldId,
                'source' => $id,
                'locale' => 'cs',
                'page' => '1',
                'q' => '',
            ]));

            self::assertSame(400, $response->getStatusCode());
        }

        self::assertSame('Cílový záznam', $recordModel->relationRowsForSources([$id], [$relationFieldId], 'en')[0]['title']);

        $englishTarget = [
            'locale' => 'en',
            'title' => 'English target',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($englishTarget), RecordData::fromEditor($englishTarget));

        self::assertSame('English target', $recordModel->relationRowsForSources([$id], [$relationFieldId], 'en')[0]['title']);
        self::assertSame(
            (string) $secondTargetId,
            (string) $recordModel->searchRelationTargets($otherTypeId, 'en', 'English', 25, 0)[0]['id'],
        );
    }

    /**
     * Denies new old-input options and both authenticated transport variants
     */
    public function testRestrictsRelationOptionsWithoutPermission(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $withoutPermission = $this->getEnvironment()->createAuthorization(null);
        $psrFactory = new Psr17Factory();
        $languages = new LanguageRegistry($database, new CacheManager(new ArrayCacheItemPool()));
        $deniedInputOptions = (new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $withoutPermission))
            ->relationOptionsWithInput(
                $id,
                'cs',
                [
                    'field_' . $relationFieldId . '_present' => '1',
                    'field_' . $relationFieldId => [(string) $secondTargetId],
                ],
            );

        self::assertArrayNotHasKey($secondTargetId, $deniedInputOptions[$relationFieldId] ?? []);

        $deniedOptions = (new RelationOptionsController(
            $definitions,
            $recordModel,
            $languages,
            $withoutPermission,
            new Responses(new ResponseBuilder($psrFactory, $psrFactory)),
        ))->index(
            (new ServerRequest('GET', '/'))->withQueryParams([
                'field' => $relationFieldId,
                'source' => $id,
                'locale' => 'cs',
            ]),
        );

        self::assertSame(403, $deniedOptions->getStatusCode());

        $deniedGridOptions = (new RelationOptionsController(
            $definitions,
            $recordModel,
            $languages,
            $withoutPermission,
            new Responses(new ResponseBuilder($psrFactory, $psrFactory)),
        ))->index(
            (new ServerRequest('GET', '/'))->withQueryParams(['field' => $relationFieldId, 'locale' => 'cs']),
        );

        self::assertSame(403, $deniedGridOptions->getStatusCode());
    }

    /**
     * Keeps stored deleted targets visible as historical selections and grid filters
     */
    public function testRetainsDeletedRelationSelections(): void
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);

        $typeId = $definitions->createType([
            'code' => 'integration',
            'name' => 'Integration',
            'enabled' => 1,
        ]);
        $module = new RecordModule($typeId, 'Integration', 'integration', true);
        $lifecycle = $this->getEnvironment()->createLifecycle($module);
        $rowId = $definitions->saveRow($typeId, null, 0);

        $validation = $this->getEnvironment()->getValidation();

        $database->statement('INSERT INTO system_role (id, is_super_admin) VALUES (1, 1)');
        $database->statement('INSERT INTO system_user_role (user_id, role_id) VALUES (7, 1)');
        $allowTargets = $this->getEnvironment()->createAuthorization(new AuthenticatedUser(7, 'admin@example.test'));

        $otherTypeId = $definitions->createType([
            'code' => 'other',
            'name' => 'Other',
            'enabled' => 1,
        ]);
        $otherModule = new RecordModule($otherTypeId, 'Other', 'other', true);
        $targetLifecycle = $this->getEnvironment()->createLifecycle($otherModule);

        $id = $lifecycle->createDraft(7, 'cs');
        $targetId = $targetLifecycle->createDraft(7, 'cs');
        $secondTargetId = $targetLifecycle->createDraft(7, 'cs');
        $relationFieldId = $definitions->saveField($typeId, null, [
            'name' => 'Related',
            'code' => 'related',
            'kind' => 'relation',
            'row_id' => $rowId,
            'required' => 0,
            'localized' => 0,
            'sort_order' => 100,
            'relation_target_type_id' => $otherTypeId,
            'relation_multiple' => 1,
        ]);

        $relationLifecycle = $this->getEnvironment()->createLifecycle($module, authorization: $allowTargets);
        $singleFieldId = $definitions->saveField(
            $typeId,
            null,
            [
                'name' => 'Primary',
                'code' => 'primary',
                'kind' => 'relation',
                'row_id' => $rowId,
                'required' => 1,
                'localized' => 0,
                'sort_order' => 101,
                'css_class' => 'relation-picker',
                'relation_target_type_id' => $otherTypeId,
                'relation_multiple' => 0,
            ],
        );

        $baseRelationInput = [
            'locale' => 'cs',
            'title' => 'Integration record',
            'publication_state' => '2',
        ];
        $relations = [
            'field_' . $singleFieldId . '_present' => '1',
            'field_' . $singleFieldId => (string) $targetId,
            'field_' . $relationFieldId . '_present' => '1',
            'field_' . $relationFieldId => [(string) $secondTargetId, (string) $targetId],
        ] + $baseRelationInput;

        $relationLifecycle->save(7, $id, CmsContentInput::fromEditor($relations), RecordData::fromEditor($relations));

        $publishedTarget = [
            'locale' => 'cs',
            'title' => 'Cílový záznam',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $secondTargetId, CmsContentInput::fromEditor($publishedTarget), RecordData::fromEditor($publishedTarget));

        $secondPublished = [
            'locale' => 'cs',
            'title' => 'Druhý cíl',
            'publication_state' => '2',
        ];
        $targetLifecycle->save(7, $targetId, CmsContentInput::fromEditor($secondPublished), RecordData::fromEditor($secondPublished));

        $psrFactory = new Psr17Factory();
        $languages = new LanguageRegistry($database, new CacheManager(new ArrayCacheItemPool()));
        $optionsController = new RelationOptionsController(
            $definitions,
            $recordModel,
            $languages,
            $allowTargets,
            new Responses(new ResponseBuilder($psrFactory, $psrFactory)),
        );

        $gridProvider = $this->createGrid($module, $allowTargets);
        $targetLifecycle->delete(7, $targetId);
        $relationValues = new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $allowTargets);

        self::assertStringContainsString('[deleted]', $relationValues->relationOptions($id, 'cs')[$singleFieldId][$targetId]);

        $deletedTargetQuery = new DataGridQuery(1, 25, 'title', 'asc', '', ['field_' . $singleFieldId => (string) $targetId]);

        self::assertSame(1, $gridProvider->execute($deletedTargetQuery)->total());

        $deletedFilterOptions = $optionsController->index((new ServerRequest('GET', '/'))->withQueryParams([
            'field' => $singleFieldId,
            'locale' => 'cs',
            'selected' => $targetId,
        ]));
        $deletedFilterBody = json_decode((string) $deletedFilterOptions->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([[
            'value' => (string) $targetId,
            'label' => 'Druhý cíl [deleted]',
        ]], $deletedFilterBody['items']);
    }

    /**
     * Requires the database row being asserted
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    private function row(?array $row): array
    {
        self::assertNotNull($row);

        return $row;
    }

    /**
     * Constructs the actual Admin grid without creating domain fixtures
     */
    private function createGrid(RecordModule $module, AuthorizationService $authorization): RecordDataGrid
    {
        $database = $this->getEnvironment()->getDatabase();
        $definitions = new DefinitionModel($database);
        $fieldTypes = $this->getEnvironment()->getFieldTypes();
        $recordModel = new RecordModel($database, $fieldTypes);
        $validation = $this->getEnvironment()->getValidation();
        $modules = new AdminModuleRegistry(new AdminNavigationGroupRegistry());
        $modules->register($module);
        $router = new Router();
        (new AdminModuleRouteRegistrar($modules))->registerRoutes($router);
        (new RelationOptionsRouteRegistrar())->registerRoutes($router);

        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);
        $grid = new CmsContentDataGrid($database, $module->contentDefinition());
        $languages = new LanguageRegistry($database, new CacheManager(new ArrayCacheItemPool()));
        $urls = new UrlGenerator($router);
        $routes = new AdminModuleRouteResolver($modules);
        $actions = new ModuleActionRegistry();
        $actions->register(
            $module->code(),
            new ModuleActionDefinition('delete', $module->code() . '.delete', 'admin.common.delete'),
            'delete',
        );
        $actions->register(
            $module->code(),
            new ModuleActionDefinition('restore', $module->code() . '.restore', 'admin.common.restore'),
            'restore',
        );

        return new RecordDataGrid(
            $module,
            new RecordValues($module, $definitions, $recordModel, $fieldTypes, $validation, $authorization),
            $fieldTypes,
            new CmsContentReadModel($database, $module->contentDefinition()),
            $authorization,
            $translator,
            new ModuleActionPresentationFactory($actions, $routes, $authorization, $translator, $urls),
            $routes,
            $urls,
            $languages,
            $grid,
            $recordModel,
        );
    }

    /**
     * Constructs the shared renderer with package views and test transport services
     */
    private function createEditorRenderer(Router $router): AdminEditorRenderer
    {
        $resources = new ViewResourceRegistry();
        $resources->register('content-types', dirname(__DIR__, 2) . '/src/Resources/views');
        $adminFile = (new ReflectionClass(AdminEditorRenderer::class))->getFileName();

        self::assertIsString($adminFile);

        $resources->register('admin', dirname($adminFile, 4) . '/Resources/views');
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('get')->willReturnArgument(0);
        $helpers = new ViewHelpers(
            new UrlGenerator($router),
            new CsrfViewHelper(new CsrfTokenManager(self::createStub(SessionInterface::class))),
            $translator,
            new LocalizationConfig('cs', 'en', ['cs', 'en'], new LocalizationUrlConfig(false, '', '', 'locale', false)),
        );
        $view = new View(resources: $resources);
        $view->share('helpers', $helpers);

        return new AdminEditorRenderer($view, $helpers);
    }

    /**
     * Returns the environment opened for the current scenario
     */
    private function getEnvironment(): ContentTypesIntegrationEnvironment
    {
        return $this->environment ?? throw new \LogicException('Integration environment is not initialized.');
    }
}
