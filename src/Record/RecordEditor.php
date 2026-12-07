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

use DomainException;
use Lemonade\Admin\Authorization\AuthorizationService;
use Lemonade\Admin\Cms\Content\CmsDisplaySettings;
use Lemonade\Admin\Cms\Content\CmsPublicationEditorValues;
use Lemonade\Admin\Editor\Contract\EditorAccessPolicyInterface;
use Lemonade\Admin\Editor\Contract\EditorFieldAccessPolicyInterface;
use Lemonade\Admin\Editor\Contract\EditorProviderInterface;
use Lemonade\Admin\Editor\EditorDefinition;
use Lemonade\Admin\Editor\EditorFieldDefinition;
use Lemonade\Admin\Editor\EditorSaveResult;
use Lemonade\Admin\Editor\Exception\EditorEntityNotFoundException;
use Lemonade\Admin\Editor\Exception\EditorValidationException;
use Lemonade\Admin\Identity\LocalActorGuard;
use Lemonade\Admin\Localization\LanguageRegistry;
use Lemonade\Admin\Module\AdminModuleRouteResolver;
use Lemonade\Cms\Content\CmsContentInput;
use Lemonade\Cms\Content\CmsContentLifecycle;
use Lemonade\Cms\Content\CmsContentReadModel;
use Lemonade\Cms\Content\CmsContentValidationException;
use Lemonade\Cms\ContentTypes\Exception\DefinitionValidationException;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Routing\UrlGenerator;
use Lemonade\Framework\Validation\ValidationSchema;

/**
 * Handles Admin editor access, validation and saves for records
 */
final readonly class RecordEditor implements
    EditorProviderInterface,
    EditorAccessPolicyInterface,
    EditorFieldAccessPolicyInterface
{
    /**
     * @param CmsContentLifecycle<RecordData> $service
     */
    public function __construct(
        private RecordModule $module,
        private RecordValues $values,
        private CmsContentReadModel $content,
        private CmsContentLifecycle $service,
        private LanguageRegistry $languages,
        private LocalActorGuard $actors,
        private RecordEditorValidationSchema $validation,
        private AdminModuleRouteResolver $routes,
        private UrlGenerator $urls,
        private AuthorizationService $authorization,
        private TranslatorInterface $translator,
    ) {}

    public function editorDefinition(): EditorDefinition
    {
        $contentFields = [];
        foreach ($this->values->scalarFields() as $field) {
            $contentFields[] = new EditorFieldDefinition('field_' . $field['id'], 'text', false, null);
        }
        foreach ($this->values->relationFields() as $field) {
            $contentFields[] = new EditorFieldDefinition('field_' . $field['id'], 'text', false, null);
            $contentFields[] = new EditorFieldDefinition('field_' . $field['id'] . '_present', 'text', false, null);
        }
        foreach ($this->values->repeaterFields() as $field) {
            $contentFields[] = new EditorFieldDefinition('field_' . $field['id'], 'text', false, null);
            $contentFields[] = new EditorFieldDefinition('field_' . $field['id'] . '_present', 'text', false, null);
        }

        return new EditorDefinition(
            loadPermission: $this->module->code() . '.view_own',
            savePermission: $this->module->code() . '.edit_own',
            createPermission: $this->module->code() . '.create',
            fields: [
                new EditorFieldDefinition(
                    name: 'publication_state',
                    type: 'text',
                    readOnly: false,
                    permission: $this->module->code() . '.publish_own',
                ),
                new EditorFieldDefinition(name: 'published_at', type: 'text', readOnly: false, permission: $this->module->code() . '.publish_own'),
                new EditorFieldDefinition(name: 'author_name', type: 'text', readOnly: false, permission: null),
                ...($this->module->displaySettingsEnabled() ? CmsDisplaySettings::fields() : []),
                ...$contentFields,
                new EditorFieldDefinition(name: 'locale', type: 'text', readOnly: false, permission: null),
                new EditorFieldDefinition(name: 'title', type: 'text', readOnly: false, permission: null),
                ...($this->module->seoEnabled()
                    ? [
                        new EditorFieldDefinition(name: 'page_title', type: 'text', readOnly: false, permission: null),
                        new EditorFieldDefinition(name: 'meta_description', type: 'text', readOnly: false, permission: null),
                        new EditorFieldDefinition(name: 'keywords', type: 'text', readOnly: false, permission: null),
                    ]
                    : []),
                ...($this->module->tagsEnabled()
                    ? [new EditorFieldDefinition(name: 'tags', type: 'text', readOnly: false, permission: null)]
                    : []),
            ],
        );
    }

    public function loadAccessDecision(int $id): bool
    {
        return $this->authorization->canForOwner(
            globalPermission: $this->module->code() . '.view',
            ownPermission: $this->module->code() . '.view_own',
            ownerId: $this->content->ownerId($id),
        );
    }

    public function saveAccessDecision(int $id): bool
    {
        return $this->authorization->canForOwner(
            globalPermission: $this->module->code() . '.edit',
            ownPermission: $this->module->code() . '.edit_own',
            ownerId: $this->content->ownerId($id),
        );
    }

    public function fieldAccessDecision(int $id, string $field): ?bool
    {
        if (!in_array($field, ['publication_state', 'published_at'], true)) {
            return null;
        }

        return $this->authorization->canForOwner(
            globalPermission: $this->module->code() . '.publish',
            ownPermission: $this->module->code() . '.publish_own',
            ownerId: $this->content->ownerId($id),
        );
    }

    public function updateData(int $id): array
    {
        $record = $this->content->findForEditor($id);
        if ($record === null) {
            throw new EditorEntityNotFoundException('Content record not found.');
        }

        return ['record' => $record, 'locales' => $this->content->editorLocales($id)];
    }

    public function createData(): array
    {
        $locales = $this->languages->enabledLocales();

        return [
            'record' => [
                'id' => null,
                'author_name' => null,
                ...CmsContentInput::DISPLAY_DEFAULTS,
                'translations' => [],
            ],
            'locales' => $locales,
        ];
    }

    public function createValidationSchema(): ValidationSchema
    {
        return ValidationSchema::create();
    }

    public function updateValidationSchema(int $id): ValidationSchema
    {
        $schema = $this->validation->forUpdate(
            seoEnabled: $this->module->seoEnabled(),
            displaySettingsEnabled: $this->module->displaySettingsEnabled(),
        );
        foreach ($this->values->scalarFields() as $field) {
            $schema->field('field_' . $field['id'], (string) $field['name']);
        }
        foreach ($this->values->relationFields() as $field) {
            $schema->field('field_' . $field['id'], (string) $field['name']);
            $schema->field('field_' . $field['id'] . '_present');
        }
        foreach ($this->values->repeaterFields() as $field) {
            $schema->field('field_' . $field['id'], (string) $field['name']);
            $schema->field('field_' . $field['id'] . '_present');
        }
        return $schema;
    }

    public function update(int $id, array $data): EditorSaveResult
    {
        try {
            $actorId = $this->actors->requireLocalUser()->id();
            $data = $this->preserveDisabledCapabilities($id, $data);
            $this->service->save(
                $actorId,
                $id,
                CmsContentInput::fromEditor($data),
                RecordData::fromEditor($data),
            );
        } catch (DefinitionValidationException $exception) {
            throw new EditorValidationException(implode(' ', $exception->errors()), previous: $exception, errors: $exception->errors());
        } catch (CmsContentValidationException $exception) {
            throw new EditorValidationException(
                $exception->getMessage(),
                previous: $exception,
                errors: array_map($this->translator->get(...), $exception->getErrors()),
            );
        } catch (DomainException $exception) {
            throw new EditorValidationException($exception->getMessage(), previous: $exception);
        }

        return new EditorSaveResult(
            data: [
                'id' => $id,
                'editUrl' => $this->editUrl($id, (string) $data['locale']),
                'editorFields' => isset($data['publication_state'])
                    ? CmsPublicationEditorValues::forLocale($this->updateData($id)['record']['translations'], (string) $data['locale'])
                    : [],
            ],
            messageKey: 'records.editor.updated',
        );
    }

    public function create(array $data): EditorSaveResult
    {
        try {
            $actorId = $this->actors->requireLocalUser()->id();
            $locale = $this->languages->defaultLocale();
            $recordId = $this->service->createDraft($actorId, $locale);
        } catch (DefinitionValidationException $exception) {
            throw new EditorValidationException(implode(' ', $exception->errors()), previous: $exception, errors: $exception->errors());
        } catch (CmsContentValidationException $exception) {
            throw new EditorValidationException(
                $exception->getMessage(),
                previous: $exception,
                errors: array_map($this->translator->get(...), $exception->getErrors()),
            );
        } catch (DomainException $exception) {
            throw new EditorValidationException($exception->getMessage(), previous: $exception);
        }

        return new EditorSaveResult(
            data: [
                'id' => $recordId,
                'editUrl' => $this->editUrl($recordId, $locale),
            ],
            messageKey: 'records.editor.created',
        );
    }

    private function editUrl(int $recordId, string $locale): string
    {
        return $this->urls->route(
            $this->routes->managementRouteName($this->module->segment(), 'edit'),
            ['module' => $this->module->segment(), 'id' => $recordId, 'locale' => $locale],
        );
    }

    /**
     * Preserves stored values and rejects submitted changes for disabled capabilities
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function preserveDisabledCapabilities(int $id, array $data): array
    {
        if ($this->module->seoEnabled()
            && $this->module->displaySettingsEnabled()
            && $this->module->tagsEnabled()
        ) {
            return $data;
        }

        $record = $this->content->findForEditor($id)
            ?? throw new EditorEntityNotFoundException('Content record not found.');
        $locale = (string) ($data['locale'] ?? '');
        $translation = null;
        foreach ($record['translations'] ?? [] as $candidate) {
            if (($candidate['locale'] ?? null) === $locale) {
                $translation = $candidate;
                break;
            }
        }

        if (!$this->module->seoEnabled()) {
            foreach (['page_title', 'meta_description', 'keywords'] as $field) {
                $data[$field] = $translation[$field] ?? null;
            }
        }
        if (!$this->module->displaySettingsEnabled()) {
            foreach (CmsContentInput::DISPLAY_DEFAULTS as $field => $default) {
                $data[$field] = (int) ($record[$field] ?? $default);
            }
        }
        if (!$this->module->tagsEnabled()) {
            $tags = $translation['tags'] ?? null;
            $data['tags'] = is_array($tags)
                ? array_values(array_filter($tags, is_string(...)))
                : [];
        }

        return $data;
    }
}
