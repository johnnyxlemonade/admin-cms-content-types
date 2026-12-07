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
use Lemonade\Admin\Cms\Content\CmsDisplaySettings;
use Lemonade\Admin\Editor\AdminEditor\AdminEditorBuilder;
use Lemonade\Admin\Editor\AdminEditor\AdminEditorDefinition;
use Lemonade\Admin\Editor\AdminEditor\Field\Field;
use Lemonade\Admin\Editor\AdminEditor\Field\SelectField;
use Lemonade\Admin\Editor\AdminEditor\Header\AdminEditorHeaderContextDefinition;
use Lemonade\Admin\Editor\AdminEditor\Layout\AdminEditorSidebarDefinition;
use Lemonade\Admin\Editor\AdminEditor\Layout\AdminEditorTab;
use Lemonade\Admin\Editor\AdminEditor\Layout\AdminEditorTabsBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\CmsEditorHeader;
use Lemonade\Admin\Editor\AdminEditor\Layout\CmsEditorSaveBar;
use Lemonade\Admin\Editor\AdminEditor\Layout\CmsMediaSection;
use Lemonade\Admin\Editor\AdminEditor\Layout\CmsOwnershipSection;
use Lemonade\Admin\Editor\AdminEditor\Layout\CmsPublicationSection;
use Lemonade\Admin\Editor\AdminEditor\Layout\CmsTagsField;
use Lemonade\Admin\Editor\AdminEditor\Layout\CustomViewBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\FieldColumn;
use Lemonade\Admin\Editor\AdminEditor\Layout\FieldGroupBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\SectionBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\SeoSection;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Presentation\AdminFileUploadCollection;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Framework\Routing\UrlGenerator;

/**
 * Builds the shared editor for records of one configured content type
 */
final readonly class RecordEditorDefinition
{
    /**
     * Configures record capabilities, fields and route generation
     */
    public function __construct(
        private RecordModule $module,
        private RecordValues $values,
        private FieldTypeRegistry $types,
        private UrlGenerator $urls,
        private AdminModuleRouteResolver $routes,
    ) {}

    /**
     * Creates the record editor with localized metadata and custom fields
     *
     * @param array<string,mixed> $record
     * @param array<int,string> $ownerOptions
     * @param array<int,AdminFileUploadCollection> $mediaUploads
     * @param list<string> $tagOptions
     * @param array<string,mixed> $oldInput
     * @param array<string,string> $errors
     */
    public function create(
        array $record,
        string $contentLocale,
        bool $canPublish,
        bool $canAssignOwner = false,
        bool $otherPublishedLocale = false,
        array $ownerOptions = [],
        array $mediaUploads = [],
        ?AdminEditorHeaderContextDefinition $context = null,
        ?AdminFileUploadCollection $galleryUpload = null,
        ?AdminFileUploadCollection $attachmentUpload = null,
        ?AdminFileUploadCollection $thumbnailUpload = null,
        array $tagOptions = [],
        array $oldInput = [],
        array $errors = [],
    ): AdminEditorDefinition {
        $segment = $this->module->segment();
        $params = ['module' => $segment, 'id' => (int) $record['id'], 'locale' => $contentLocale];
        $builder = AdminEditorBuilder::create($this->module->code())
            ->form(new AdminActionFormDefinition(
                id: 'content-record-editor',
                action: $this->urls->route($this->routes->managementRouteName($segment, 'update'), $params),
                actionUrl: $this->urls->route($this->routes->managementRouteName($segment, 'ajax.entity'), $params),
                actionKey: 'save',
                novalidate: true,
            ))
            ->header(CmsEditorHeader::create(
                module: 'records',
                indexUrl: $this->urls->route($this->routes->managementRouteName($segment, 'index'), ['module' => $segment]),
                context: $context,
                moduleName: $this->module->name(),
            ))
            ->saveBar(CmsEditorSaveBar::create());

        $translation = $record['translations'][0] ?? [];
        $publicationState = (int) ($translation['publication_state'] ?? 0);
        $title = Field::text('title', labelKey: 'records.fields.title')
            ->required()
            ->help('', 'admin.cms_validation.required_help')
            ->placeholder('', 'admin.datagrid.untitled')
            ->attributes(['maxlength' => (string) RecordModule::TITLE_MAXIMUM_LENGTH] + CmsPublicationSection::requiredAttributes($publicationState, $canPublish));
        $author = Field::text('author_name', labelKey: 'records.fields.author_name')->attributes(['maxlength' => '255']);
        $contentColumns = [
            new FieldColumn($title, md: 12),
            new FieldColumn($author, md: 12),
        ];
        if ($this->module->tagsEnabled()) {
            $contentColumns[] = CmsTagsField::column('records', $tagOptions, $translation['tags'] ?? []);
        }
        $contentBlocks = [
            Field::hidden('locale')->defaultValue($contentLocale),
            new FieldGroupBlock($contentColumns),
        ];
        $contentFields = $this->contentFields(
            recordId: (int) $record['id'],
            locale: $contentLocale,
            publicationState: $publicationState,
            canPublish: $canPublish,
            otherPublishedLocale: $otherPublishedLocale,
            mediaUploads: $mediaUploads,
            oldInput: $oldInput,
            errors: $errors,
        );
        if ($contentFields !== null) {
            $contentBlocks[] = $contentFields;
        }

        $builder->tab(new AdminEditorTab(
            id: 'content',
            label: '',
            blocks: $contentBlocks,
            labelKey: 'records.editor.tabs.content',
            default: true,
        ));
        $seoTab = SeoSection::tabForCapabilities(
            pathPrefix: $this->pathPrefix(
                recordId: (int) $record['id'],
                canonicalPath: (string) ($translation['canonical_path'] ?? ''),
                locale: $contentLocale,
            ),
            autoGenerateUrl: trim((string) ($translation['canonical_path'] ?? '')) === '',
            seoEnabled: $this->module->seoEnabled(),
            canonicalUrlEnabled: $this->module->canonicalUrlEnabled(),
        );
        if ($seoTab !== null) {
            $builder->tab($seoTab);
        }
        if ($this->module->displaySettingsEnabled()) {
            $builder->tab(CmsDisplaySettings::tab());
        }
        if ($this->module->galleryEnabled()) {
            $builder->tab(CmsMediaSection::gallery('records', $galleryUpload));
        }
        if ($this->module->attachmentsEnabled()) {
            $builder->tab(CmsMediaSection::attachments('records', $attachmentUpload));
        }

        $sidebar = [];
        $publication = CmsPublicationSection::create('records', $canPublish);
        if ($publication !== null) {
            $sidebar[] = $publication;
        }
        $sidebar[] = CmsOwnershipSection::create('records', $record, $canAssignOwner, $ownerOptions);
        $thumbnail = $this->module->thumbnailEnabled() ? CmsMediaSection::thumbnail('records', $thumbnailUpload) : null;
        if ($thumbnail !== null) {
            $sidebar[] = $thumbnail;
        }

        return $builder->sidebar(new AdminEditorSidebarDefinition($sidebar))->build();
    }

    /**
     * Returns the displayed directory for the current or next canonical URL
     */
    private function pathPrefix(int $recordId, string $canonicalPath, string $locale): string
    {
        $canonicalPath = trim($canonicalPath, '/');
        if ($canonicalPath === '') {
            $prefix = $this->module->routeBaseRelationFieldId() === null
                ? $this->module->routePrefix($locale)
                : ($this->values->findStoredPath($recordId, $locale) ?? '');
        } else {
            $prefix = dirname($canonicalPath);
        }
        if ($prefix === '.') {
            $prefix = '';
        }

        return '/' . ($prefix === '' ? '' : $prefix . '/');
    }

    /**
     * @param array<int,AdminFileUploadCollection> $mediaUploads
     * @param array<string,mixed> $oldInput
     * @param array<string,string> $errors
     */
    private function contentFields(
        int $recordId,
        string $locale,
        int $publicationState,
        bool $canPublish,
        bool $otherPublishedLocale,
        array $mediaUploads,
        array $oldInput,
        array $errors,
    ): ?SectionBlock {
        $rows = [];
        $rowTabs = [];
        $tabs = [];
        $errorTabId = null;
        $tabbedLayout = true;
        $presenceFields = [];
        $relationOptions = $this->values->relationOptionsWithInput($recordId, $locale, $oldInput);
        $repeaterItems = $this->values->repeaterEditorItems($recordId, $locale, $oldInput);
        foreach ($this->values->activeFields() as $definition) {
            if ($definition['kind'] === 'relation') {
                $fieldId = (int) $definition['id'];
                $field = $this->relationField(
                    definition: $definition,
                    options: $relationOptions[$fieldId] ?? [],
                    recordId: $recordId,
                    locale: $locale,
                    publicationState: $publicationState,
                    canPublish: $canPublish,
                    otherPublishedLocale: $otherPublishedLocale,
                );
                $presenceFields[] = Field::hidden('field_' . $fieldId . '_present')->defaultValue('1');
            } elseif (FieldTypeRegistry::isRepeater((string) $definition['kind'])) {
                $fieldId = (int) $definition['id'];
                $field = new CustomViewBlock('content-types::repeater-field', [
                    'definition' => $definition,
                    'items' => $repeaterItems[$fieldId] ?? [],
                    'errors' => isset($errors['field_' . $fieldId]) ? [$errors['field_' . $fieldId]] : [],
                    'moduleCode' => $this->module->code(),
                    'recordId' => $recordId,
                    'publicationState' => $publicationState,
                    'canPublish' => $canPublish,
                    'otherPublishedLocale' => $otherPublishedLocale,
                ]);
            } elseif (FieldTypeRegistry::isMedia((string) $definition['kind'])) {
                $field = new CustomViewBlock('content-types::media-field', [
                    'definition' => $definition,
                    'uploadCollection' => $mediaUploads[(int) $definition['id']] ?? null,
                ]);
            } else {
                $field = $this->types->contentField($definition);
                if ($field->isRequired()) {
                    $attributes = CmsPublicationSection::requiredAttributes(
                        state: $publicationState,
                        canPublish: $canPublish,
                        globallyRequired: (int) $definition['localized'] !== 1 && $otherPublishedLocale,
                        messageKey: 'content-types.validation.required',
                    );
                    $field = $field->attributes($attributes + $field->inputAttributes());
                }
            }
            $rows[(int) $definition['row_id']][] = new FieldColumn(
                $field,
                md: (int) $definition['span'],
            );
            $tabId = $definition['layout_tab_id'] === null ? null : (int) $definition['layout_tab_id'];
            if ($tabId === null) {
                $tabbedLayout = false;
            } else {
                $rowTabs[(int) $definition['row_id']] = $tabId;
                $tabs[$tabId] = [
                    'name' => (string) $definition['layout_tab_name'],
                    'sort_order' => (int) $definition['layout_tab_sort_order'],
                ];
                if ($errorTabId === null && isset($errors['field_' . $definition['id']])) {
                    $errorTabId = $tabId;
                }
            }
        }
        if ($rows === []) {
            return null;
        }

        $blocks = [...$presenceFields];
        if ($tabbedLayout && $tabs !== []) {
            uasort($tabs, static fn(array $left, array $right): int => $left['sort_order'] <=> $right['sort_order']);
            $rowsByTab = [];
            foreach ($rows as $rowId => $columns) {
                $rowsByTab[$rowTabs[$rowId]][$rowId] = $columns;
            }
            $defaultTabId = $errorTabId ?? array_key_first($tabs);
            $editorTabs = [];
            foreach ($tabs as $tabId => $tab) {
                $tabRows = $rowsByTab[$tabId] ?? [];
                if ($tabRows === []) {
                    continue;
                }
                $editorTabs[] = new AdminEditorTab(
                    id: 'layout-' . $tabId,
                    label: $tab['name'],
                    blocks: array_map(
                        static fn(array $columns): FieldGroupBlock => new FieldGroupBlock($columns),
                        array_values($tabRows),
                    ),
                    default: $tabId === $defaultTabId,
                );
            }
            $blocks[] = new AdminEditorTabsBlock('content-fields', $editorTabs);
        } else {
            $blocks = [
                ...$blocks,
                ...array_map(
                    static fn(array $columns): FieldGroupBlock => new FieldGroupBlock($columns),
                    array_values($rows),
                ),
            ];
        }

        return new SectionBlock(
            id: 'content-fields',
            blocks: $blocks,
            descriptionKey: 'records.editor.required_for_publication',
        );
    }

    /**
     * @param array<string,mixed> $definition
     * @param array<int,string> $options
     */
    private function relationField(
        array $definition,
        array $options,
        int $recordId,
        string $locale,
        int $publicationState,
        bool $canPublish,
        bool $otherPublishedLocale,
    ): SelectField {
        $fieldId = (int) $definition['id'];
        $multiple = (int) $definition['relation_multiple'] === 1;
        $required = (int) $definition['required'] === 1;
        $attributes = [
            'data-lemonade-select' => true,
            'data-lemonade-option-source' => 'async',
            'data-lemonade-source' => $this->urls->route('admin.cms.content-types.relation-options', [
                'field' => $fieldId,
                'locale' => $locale,
                'source' => $recordId,
            ]),
            'data-lemonade-min-length' => '0',
            'id' => (string) ($definition['html_id'] ?? 'field-' . $definition['code']),
        ];
        if ($multiple) {
            $attributes['data-lemonade-ordered'] = true;
        } else {
            $attributes['data-lemonade-clearable'] = true;
            $options = ['' => ''] + $options;
        }
        if (($definition['css_class'] ?? '') !== '') {
            $attributes['class'] = (string) $definition['css_class'];
        }
        if ($required) {
            $attributes += CmsPublicationSection::requiredAttributes(
                state: $publicationState,
                canPublish: $canPublish,
                globallyRequired: $otherPublishedLocale,
                messageKey: 'content-types.validation.required',
            );
        }

        return Field::select('field_' . $fieldId, (string) $definition['name'])
            ->help((string) ($definition['help'] ?? ''))
            ->options($options)
            ->optionLabelKeys(['' => 'records.fields.empty_value'])
            ->multiple($multiple)
            ->required($required)
            ->attributes($attributes);
    }
}
