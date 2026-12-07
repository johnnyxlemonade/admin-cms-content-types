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

use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Cms\Content\CmsDisplaySettings;
use Lemonade\Admin\Editor\AdminEditor\AdminEditorDefinition;
use Lemonade\Admin\Editor\AdminEditor\Header\AdminEditorHeaderContextDefinition;
use Lemonade\Admin\Editor\AdminEditor\Header\AdminEditorHeaderContextItem;
use Lemonade\Admin\Editor\AdminEditor\Rendering\AdminEditorRenderContext;
use Lemonade\Admin\Editor\EditorLoaded;
use Lemonade\Admin\Editor\Exception\EditorEntityNotFoundException;
use Lemonade\Admin\Identity\LocalUserDirectory;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Admin\Page\Contract\ModuleEditorPageProviderInterface;
use Lemonade\Admin\Page\ModulePage;
use Lemonade\Admin\Presentation\AdminFileUploadCollection;
use Lemonade\Admin\Presentation\AdminFileUploadComponent;
use Lemonade\Cms\CmsPublicationState;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\ContentTypes\Field\FieldTypeRegistry;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\UrlGenerator;

/**
 * Builds the Admin editor page for one Content Type
 */
final readonly class RecordPageProvider implements ModuleEditorPageProviderInterface
{
    public function __construct(
        private RecordModule $module,
        private RecordValues $values,
        private AuthorizationService $authorization,
        private TranslatorInterface $translator,
        private UrlGenerator $urls,
        private AdminModuleRouteResolver $routes,
        private RecordEditorDefinition $adminEditorDefinitions,
        private LocalUserDirectory $users,
        private AdminFileUploadComponent $files,
        private CmsContentReadModel $content,
    ) {}

    /**
     * Creation saves a draft immediately and redirects to its editor.
     *
     * @param array<string,string> $errors
     * @param array<string,mixed> $input
     * @param array<string,mixed> $query
     */
    public function create(EditorLoaded $editor, array $errors, array $input, string $locale, array $query = []): ModulePage
    {
        throw new EditorEntityNotFoundException('Content records do not provide a full-page create editor.');
    }

    /**
     * @param array<string,string> $errors
     * @param array<string,mixed> $input
     * @param array<string,mixed> $query
     */
    public function editor(EditorLoaded $editor, array $errors, array $input, string $locale, array $query = []): ModulePage
    {
        $locales = $editor->data()['locales'];
        $selectedLocale = $this->resolveContentLocale($locales, $query);
        $record = $editor->data()['record'];
        $otherPublishedLocale = array_filter(
            $record['translations'],
            static fn(array $translation): bool => $translation['locale'] !== $selectedLocale['code']
                && (int) $translation['publication_state'] === CmsPublicationState::Published->value,
        ) !== [];
        $record['translations'] = array_values(array_filter(
            $record['translations'],
            static fn(array $translation): bool => $translation['locale'] === $selectedLocale['code'],
        ));
        $context = $this->localeContext(
            locales: $locales,
            selectedLocale: $selectedLocale['code'],
            recordId: $record['id'],
        );

        return new ModulePage(
            view: 'admin::editor',
            title: $this->translator->get('records.editor.title'),
            data: [
                'adminEditor' => $this->editorDefinition(
                    record: $record,
                    contentLocale: $selectedLocale['code'],
                    otherPublishedLocale: $otherPublishedLocale,
                    context: $context,
                    oldInput: $input,
                    errors: $errors,
                ),
                'adminEditorContext' => new AdminEditorRenderContext(
                    values: $this->editorValues($record, $selectedLocale['code']),
                    oldInput: $input,
                    errors: $errors,
                    mode: 'edit',
                    moduleCode: $this->module->code(),
                    entityId: (int) $record['id'],
                ),
                'locale' => $locale,
            ],
        );
    }

    /**
     * Builds the editor for the selected translation and submitted values
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $oldInput
     * @param array<string,string> $errors
     */
    private function editorDefinition(
        array $record,
        string $contentLocale,
        bool $otherPublishedLocale,
        AdminEditorHeaderContextDefinition $context,
        array $oldInput,
        array $errors,
    ): AdminEditorDefinition {
        $ownerId = $record['owner_id'] === null ? null : (int) $record['owner_id'];
        $canAssignOwner = $this->authorization->hasPermission($this->module->code() . '.assign_owner')
            && $this->authorization->canForOwner($this->module->code() . '.view', $this->module->code() . '.view_own', $ownerId);
        $canEdit = $this->authorization->canForOwner(
            globalPermission: $this->module->code() . '.edit',
            ownPermission: $this->module->code() . '.edit_own',
            ownerId: $ownerId,
        );

        $canPublish = $this->authorization->canForOwner(
            globalPermission: $this->module->code() . '.publish',
            ownPermission: $this->module->code() . '.publish_own',
            ownerId: $ownerId,
        );
        $ownerOptions = $canAssignOwner ? $this->ownerOptions() : [];
        $recordId = (int) $record['id'];
        $galleryUpload = $this->module->galleryEnabled()
            ? $this->files->collection(
                module: $this->module->code(),
                entityId: $recordId,
                usage: 'gallery',
                labelKey: 'admin.file_upload.gallery',
                helpKey: 'admin.file_upload.gallery_help',
                editable: $canEdit,
            )
            : null;
        $attachmentUpload = $this->module->attachmentsEnabled()
            ? $this->files->collection(
                module: $this->module->code(),
                entityId: $recordId,
                usage: 'attachment',
                labelKey: 'admin.file_upload.attachments',
                helpKey: 'admin.file_upload.attachments_help',
                editable: $canEdit,
            )
            : null;
        $thumbnailUpload = $this->module->thumbnailEnabled()
            ? $this->files->collection(
                module: $this->module->code(),
                entityId: $recordId,
                usage: 'thumbnail',
                labelKey: 'records.fields.thumbnail',
                helpKey: 'records.editor.thumbnail.help',
                editable: $canEdit,
                alt: (string) ($record['translations'][0]['title'] ?? ''),
            )
            : null;

        return $this->adminEditorDefinitions->create(
            record: $record,
            contentLocale: $contentLocale,
            canPublish: $canPublish,
            canAssignOwner: $canAssignOwner,
            otherPublishedLocale: $otherPublishedLocale,
            ownerOptions: $ownerOptions,
            mediaUploads: $this->mediaUploads($recordId, $canEdit),
            context: $context,
            galleryUpload: $galleryUpload,
            attachmentUpload: $attachmentUpload,
            thumbnailUpload: $thumbnailUpload,
            tagOptions: $this->module->tagsEnabled()
                ? $this->content->tagNamesForLocale($contentLocale)
                : [],
            oldInput: $oldInput,
            errors: $errors,
        );
    }

    /**
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private function editorValues(array $record, string $contentLocale): array
    {
        $translation = $record['translations'][0] ?? [];
        $canonicalPath = trim((string) ($translation['canonical_path'] ?? ''), '/');
        $ownerId = $record['owner_id'] === null ? null : (int) $record['owner_id'];
        $publicationState = CmsPublicationState::from((int) ($translation['publication_state'] ?? CmsPublicationState::New->value));

        return [
            ...$this->values->editorValues((int) $record['id'], $contentLocale),
            'title' => (string) ($translation['title'] ?? ''),
            'author_name' => (string) ($record['author_name'] ?? ''),
            'tags' => $translation['tags'] ?? [],
            'page_title' => (string) ($translation['page_title'] ?? ''),
            'meta_description' => (string) ($translation['meta_description'] ?? ''),
            'keywords' => (string) ($translation['keywords'] ?? ''),
            'url_segment' => $canonicalPath === '' ? '' : basename($canonicalPath),
            ...CmsDisplaySettings::values($record),
            'publication_state' => $publicationState->getEditorValue(),
            'published_at' => (string) ($translation['published_at'] ?? ''),
            'created_by_name' => (string) ($record['created_by_name'] ?? '—'),
            'created_at' => (string) ($record['created_at'] ?? ''),
            'updated_by_name' => (string) ($record['updated_by_name'] ?? '—'),
            'updated_at' => (string) ($record['updated_at'] ?? ''),
            'owner_name' => (string) ($record['owner_name'] ?? '—'),
            'owner_id' => $ownerId === null ? '' : (string) $ownerId,
            'deleted_by_name' => (string) ($record['deleted_by_name'] ?? '—'),
            'deleted_at' => (string) ($record['deleted_at'] ?? ''),
        ];
    }

    /**
     * @return array<int,string>
     */
    private function ownerOptions(): array
    {
        $options = [];
        foreach ($this->users->assignableUsers() as $user) {
            $options[$user['id']] = $user['label'];
        }

        return $options;
    }

    /**
     * @param list<array<string,mixed>> $locales
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private function resolveContentLocale(array $locales, array $query): array
    {
        $requested = strtolower(trim((string) ($query['locale'] ?? '')));
        if ($requested !== '') {
            foreach ($locales as $locale) {
                if ($locale['code'] === $requested) {
                    return $locale;
                }
            }

            throw new EditorEntityNotFoundException('Content locale is not available.');
        }

        foreach ($locales as $locale) {
            if ((int) ($locale['is_default'] ?? 0) === 1) {
                return $locale;
            }
        }

        return $locales[0] ?? throw new EditorEntityNotFoundException('Content locale is not available.');
    }

    /**
     * @param list<array<string,mixed>> $locales
     */
    private function localeContext(array $locales, string $selectedLocale, ?int $recordId): AdminEditorHeaderContextDefinition
    {
        $items = [];
        foreach ($locales as $locale) {
            $code = (string) $locale['code'];
            $enabled = (int) ($locale['enabled'] ?? 1) === 1;
            $hasTranslation = (int) ($locale['has_translation'] ?? 0) === 1;
            $statusKey = match (true) {
                !$enabled => 'records.editor.locale.disabled',
                $hasTranslation => 'records.editor.locale.existing_translation',
                default => 'records.editor.locale.new_translation',
            };
            $items[] = new AdminEditorHeaderContextItem(
                label: (string) $locale['name'],
                href: $this->urls->route(
                    name: $this->routes->managementRouteName($this->module->segment(), 'edit'),
                    params: ['module' => $this->module->segment(), 'id' => $recordId, 'locale' => $code],
                ),
                active: $code === $selectedLocale,
                secondary: $this->translator->get($statusKey),
                code: $code,
                translationExists: $hasTranslation,
            );
        }

        return new AdminEditorHeaderContextDefinition(
            label: $this->translator->get('records.editor.locale.label'),
            items: $items,
        );
    }

    /**
     * @return array<int,AdminFileUploadCollection>
     */
    private function mediaUploads(int $id, bool $editable): array
    {
        $collections = [];
        foreach ($this->values->activeFields() as $field) {
            if (!in_array($field['kind'], ['image', 'gallery', 'file', 'files'], true)) {
                continue;
            }
            $fieldId = (int) $field['id'];
            $image = in_array($field['kind'], ['image', 'gallery'], true);
            $collections[$fieldId] = $this->files->collection(
                module: $this->module->code(),
                entityId: $id,
                usage: FieldTypeRegistry::mediaUsage($fieldId),
                labelKey: 'content-types.kinds.' . $field['kind'],
                helpKey: $image ? 'admin.file_upload.gallery_help' : 'admin.file_upload.attachments_help',
                editable: $editable,
                alt: (string) $field['name'],
            );
        }
        return $collections;
    }
}
