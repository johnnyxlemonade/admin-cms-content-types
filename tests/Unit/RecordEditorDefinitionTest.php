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

namespace Lemonade\Cms\ContentTypes\Tests\Unit;

use Lemonade\Admin\Editor\AdminEditor\Field\AdminEditorInputFieldDefinition;
use Lemonade\Admin\Editor\AdminEditor\Layout\CustomViewBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\FieldGroupBlock;
use Lemonade\Admin\Editor\AdminEditor\Layout\SectionBlock;
use Lemonade\Admin\Module\AdminModuleRegistry;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Navigation\AdminNavigationGroupRegistry;
use Lemonade\Admin\Presentation\AdminFilePresentation;
use Lemonade\Admin\Presentation\AdminFileUploadCollection;
use Lemonade\Admin\Presentation\AdminFileUploadProfilePresentation;
use Lemonade\Admin\Routing\AdminModuleRouteRegistrar;
use Lemonade\Cms\ContentTypes\Record\RecordEditorDefinition;
use Lemonade\Cms\ContentTypes\Record\RecordModule;
use Lemonade\Framework\Routing\Router;
use Lemonade\Framework\Routing\UrlGenerator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies dynamic record editor layout and publication hints
 */
final class RecordEditorDefinitionTest extends RecordValuesTestCase
{
    /**
     * Provides publication contexts for localized and shared required fields
     *
     * @return iterable<string,array{int,bool,bool,int,string,string|null}>
     */
    public static function publicationContexts(): iterable
    {
        yield 'draft with publish permission' => [1, true, false, 1, '0', 'publication_state'];
        yield 'published without publish permission' => [2, false, false, 1, '1', null];
        yield 'draft without publish permission' => [1, false, false, 1, '0', null];
        yield 'shared field with another published locale' => [1, true, true, 0, '1', null];
        yield 'localized field with another published locale' => [1, true, true, 1, '0', 'publication_state'];
    }

    /**
     * Derives required hints from publication state, permission and field localization
     */
    #[DataProvider('publicationContexts')]
    public function testEditorRequiredHintUsesPublicationContext(
        int $state,
        bool $canPublish,
        bool $otherPublished,
        int $localized,
        string $active,
        ?string $condition,
    ): void {
        $module = new RecordModule(1, 'Type', 'type', true);
        $fieldDefinition = [
            'id' => 8,
            'code' => 'field_8',
            'name' => 'Field 8',
            'kind' => 'richtext',
            'required' => 1,
            'localized' => $localized,
            'archived_at' => null,
            'row_id' => 1,
            'span' => 12,
        ];

        $definition = $this->createEditorDefinition($module, [$fieldDefinition]);
        $editor = $definition->create(
            ['id' => 12, 'translations' => [['publication_state' => $state]]],
            'cs',
            $canPublish,
            otherPublishedLocale: $otherPublished,
        );
        $sections = array_values(array_filter(
            $editor->tabs()[0]->blocks(),
            static fn($block): bool => $block instanceof SectionBlock && $block->id() === 'content-fields',
        ));
        self::assertCount(1, $sections);
        $section = $sections[0];
        self::assertInstanceOf(SectionBlock::class, $section);
        $group = $section->blocks()[0];
        self::assertInstanceOf(FieldGroupBlock::class, $group);
        $field = $group->columns()[0]->field();
        self::assertInstanceOf(AdminEditorInputFieldDefinition::class, $field);
        self::assertTrue($field->isRequired());
        self::assertSame($active, $field->inputAttributes()['data-lemonade-required-active']);
        self::assertSame($condition, $field->inputAttributes()['data-lemonade-required-when'] ?? null);
        self::assertSame('content-types.validation.required', $field->inputAttributes()['data-lemonade-required-message']);
    }

    /**
     * Uses the dynamic module name for empty and existing record breadcrumbs
     */
    public function testEditorBreadcrumbUsesDynamicTypeName(): void
    {
        $modules = new AdminModuleRegistry(new AdminNavigationGroupRegistry());
        $jobOffers = new RecordModule(1, 'Nabídky práce', 'job_offer', true);
        $events = new RecordModule(2, 'Události', 'events', true);
        $modules->register($jobOffers);
        $modules->register($events);
        $router = new Router();
        (new AdminModuleRouteRegistrar($modules))->registerRoutes($router);

        foreach ([$jobOffers, $events] as $module) {
            $definition = new RecordEditorDefinition(
                $module,
                $this->createRecordValues($module, []),
                $this->types(),
                new UrlGenerator($router),
                new AdminModuleRouteResolver($modules),
            );
            foreach ([['id' => 12, 'translations' => []], ['id' => 13, 'translations' => [['title' => 'Existing']]]] as $article) {
                $editor = $definition->create($article, 'cs', false);
                $header = $editor->header();
                self::assertNotNull($header);
                self::assertSame('records.editor.title', $header->titleKey());
                $breadcrumbs = $header->breadcrumbs();
                self::assertSame($module->name(), $breadcrumbs[0]['label']);
                self::assertArrayNotHasKey('labelKey', $breadcrumbs[0]);
                self::assertSame('/content/' . $module->segment(), $breadcrumbs[0]['href'] ?? null);
                self::assertSame('records.editor.title', $breadcrumbs[1]['labelKey'] ?? null);
            }
        }
    }

    /**
     * Provides all combinations of independently enabled system media
     *
     * @return iterable<string,array{bool,bool,bool}>
     */
    public static function mediaCombinations(): iterable
    {
        yield 'none' => [false, false, false];
        yield 'thumbnail' => [true, false, false];
        yield 'gallery' => [false, true, false];
        yield 'attachments' => [false, false, true];
        yield 'thumbnail and gallery' => [true, true, false];
        yield 'thumbnail and attachments' => [true, false, true];
        yield 'gallery and attachments' => [false, true, true];
        yield 'all' => [true, true, true];
    }

    /**
     * Shows system media tabs and thumbnail panels only when enabled
     */
    #[DataProvider('mediaCombinations')]
    public function testSystemMediaCombinations(bool $thumbnail, bool $gallery, bool $attachments): void
    {
        $module = new RecordModule(
            1,
            'Type',
            'type',
            true,
            galleryEnabled: $gallery,
            attachmentsEnabled: $attachments,
            thumbnailEnabled: $thumbnail,
        );
        $definition = $this->createEditorDefinition($module, []);
        $thumbnailUpload = new AdminFileUploadCollection(
            moduleCode: $module->code(),
            entityId: 12,
            usage: 'thumbnail',
            files: [],
            startUrl: '/start',
            appendUrlTemplate: '/append',
            completeUrlTemplate: '/complete',
            abortUrlTemplate: '/abort',
            removeUrlTemplate: '/remove',
            reorderUrl: '/reorder',
            renameModalUrlTemplate: '/rename',
            labelKey: 'records.fields.thumbnail',
            helpKey: 'records.editor.thumbnail.help',
            kind: 'image',
            multiple: false,
            sortable: false,
            editable: true,
            profile: new AdminFileUploadProfilePresentation('image/*', ['png'], 1000, '1 KB'),
            presentation: AdminFilePresentation::Landscape,
            fallback: null,
            alt: '',
        );
        $editor = $definition->create(['id' => 12, 'translations' => []], 'cs', false, thumbnailUpload: $thumbnailUpload);
        $tabs = array_map(static fn($tab): string => $tab->id(), $editor->tabs());
        self::assertSame(
            ['content', 'seo', 'settings', ...($gallery ? ['gallery'] : []), ...($attachments ? ['attachments'] : [])],
            $tabs,
        );
        $sidebarIds = array_map(static fn(SectionBlock $panel): string => $panel->id(), $editor->sidebar()?->panels() ?? []);
        self::assertSame($thumbnail, in_array('thumbnail', $sidebarIds, true));
    }

    /**
     * Provides each custom media field kind
     *
     * @return iterable<string,array{string}>
     */
    public static function mediaKinds(): iterable
    {
        foreach (['image', 'gallery', 'file', 'files'] as $kind) {
            yield $kind => [$kind];
        }
    }

    /**
     * Projects each custom media field into its declared layout column
     */
    #[DataProvider('mediaKinds')]
    public function testMediaUseCustomColumns(string $kind): void
    {
        $module = new RecordModule(1, 'Type', 'type', true);
        $fields = [
            [
                'id' => 8,
                'code' => 'field_8',
                'name' => 'Field 8',
                'kind' => $kind,
                'required' => 1,
                'localized' => 0,
                'archived_at' => null,
                'row_id' => 1,
                'span' => 12,
            ],
            [
                'id' => 9,
                'code' => 'field_9',
                'name' => 'Field 9',
                'kind' => $kind,
                'required' => 1,
                'localized' => 0,
                'archived_at' => null,
                'row_id' => 1,
                'span' => 12,
            ],
        ];
        $definition = $this->createEditorDefinition($module, $fields);
        $editor = $definition->create(['id' => 12, 'translations' => []], 'cs', false);
        $sections = array_values(array_filter($editor->tabs()[0]->blocks(), static fn($block): bool => $block instanceof SectionBlock));
        self::assertCount(1, $sections);
        $group = $sections[0]->blocks()[0];
        self::assertInstanceOf(FieldGroupBlock::class, $group);
        self::assertCount(2, $group->columns());
        foreach ($group->columns() as $index => $column) {
            $block = $column->field();
            self::assertInstanceOf(CustomViewBlock::class, $block);
            self::assertSame(8 + $index, $block->context()['definition']['id']);
            self::assertSame(12, $column->md());
        }
    }

    /**
     * Composes the editor with registered Admin routes and the scenario field rows
     *
     * @param list<array<string,mixed>> $fields
     */
    private function createEditorDefinition(RecordModule $module, array $fields): RecordEditorDefinition
    {
        $modules = new AdminModuleRegistry(new AdminNavigationGroupRegistry());
        $modules->register($module);
        $router = new Router();
        (new AdminModuleRouteRegistrar($modules))->registerRoutes($router);

        return new RecordEditorDefinition(
            $module,
            $this->createRecordValues($module, $fields),
            $this->types(),
            new UrlGenerator($router),
            new AdminModuleRouteResolver($modules),
        );
    }
}
