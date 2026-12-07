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

use Lemonade\Admin\Cms\Content\CmsDisplaySettings;
use Lemonade\Cms\CmsPublicationState;
use Lemonade\Framework\Localization\TranslatorInterface;
use Lemonade\Framework\Validation\ValidationSchema;

final readonly class RecordEditorValidationSchema
{
    public function __construct(private TranslatorInterface $translator) {}

    public function forUpdate(bool $seoEnabled = true, bool $displaySettingsEnabled = true): ValidationSchema
    {
        $schema = ValidationSchema::create()
            ->field('locale', $this->translator->get('records.editor.content'))
                ->required($this->translator->get('records.validation.locale_required'))
            ->field('title', $this->translator->get('records.fields.title'))
                ->maxLength(RecordModule::TITLE_MAXIMUM_LENGTH, $this->translator->get('records.validation.title_max_length'))
            ->field('author_name', $this->translator->get('records.fields.author_name'))
                ->maxLength(255, $this->translator->get('records.validation.author_max_length'))
            ->field('publication_state', $this->translator->get('records.fields.publication_state'))
                ->inList(array_keys(CmsPublicationState::editorOptionLabelKeys()), $this->translator->get('records.validation.publication_invalid'))
            ->field('published_at', $this->translator->get('records.fields.published_at'))
            ->field('tags', $this->translator->get('records.fields.tags'));
        if ($seoEnabled) {
            $schema
                ->field('page_title', $this->translator->get('admin.seo.page_title'))
                    ->maxLength(180, $this->translator->get('records.validation.page_title_max_length'))
                ->field('meta_description', $this->translator->get('admin.seo.meta_description'))
                    ->maxLength(255, $this->translator->get('records.validation.meta_description_max_length'))
                ->field('keywords', $this->translator->get('admin.seo.keywords'))
                    ->maxLength(180, $this->translator->get('records.validation.keywords_max_length'));
        }

        $schema = $schema->end();

        return $displaySettingsEnabled
            ? CmsDisplaySettings::validation($schema, $this->translator)
            : $schema;
    }
}
