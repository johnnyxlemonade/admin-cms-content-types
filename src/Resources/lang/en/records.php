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

return [
    'relations' => ['move_earlier' => 'Move earlier', 'move_later' => 'Move later'],
    'repeater' => [
        'add' => 'Add item',
        'remove' => 'Remove item',
        'move' => 'Drag to reorder item',
        'empty' => 'No items yet.',
    ],
    'module' => [
        'name' => 'Content records',
        'description' => 'Manage and publish content records.',
    ],

    'actions' => [
        'create' => 'Add content record',
        'confirm_create' => 'Create',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'restore' => 'Restore',
        'assign_owner' => 'Change owner',
        'assign_owner_submit' => 'Change owner',
        'owner_assigned' => 'Content record owner changed',
        'deleted' => 'Content record deleted',
        'restored' => 'Content record restored as a draft',
    ],

    'fields' => [
        'empty_value' => 'Not specified',
        'title' => 'Record title',
        'title_help' => 'The title shown in records listings and on the record page.',
        'author_name' => 'Author',
        'author_name_help' => 'The author name that can be shown on a published record.',
        'tags' => 'Tags',
        'tags_help' => 'Used to label and filter content records. Select an existing tag or enter a new one.',
        'thumbnail' => 'Thumbnail',
        'recommended' => 'Recommended record',
        'recommended_help' => 'Show this record among recommended records.',
        'show_author' => 'Show author',
        'show_author_help' => 'The record displays the author name.',
        'sharing_enabled' => 'Enable sharing',
        'sharing_enabled_help' => 'Show sharing buttons on the record.',
        'show_published_at' => 'Show publication date',
        'show_published_at_help' => 'The date appears in the record header.',
        'show_thumbnail' => 'Show thumbnail',
        'show_thumbnail_help' => 'Show the main image on the record page.',
        'show_reading_time' => 'Show reading time',
        'show_reading_time_help' => 'Automatically calculated approximate reading time.',
        'show_tags' => 'Show tags',
        'show_tags_help' => 'Show tags for the selected language.',
        'publication_state' => 'Publication status',
        'published_at' => 'Publication date',
        'created_by' => 'Created by',
        'created_at' => 'Created',
        'updated_by' => 'Last updated by',
        'updated_at' => 'Updated',
        'deleted_by' => 'Deleted by',
        'deleted_at' => 'Deleted',
        'owner' => 'Owner',
    ],

    'list' => [
        'title' => 'Content records',
        'description' => 'Published records and drafts',
        'search' => 'Search records…',
        'loading' => 'Loading records…',
        'empty' => 'No content records yet',
        'active' => 'Overview',
        'deleted' => 'Deleted',
        'untitled_locale' => 'Untitled ({locale})',
    ],

    'filters' => [
        'all_values' => 'All values',
        'state' => 'Publication status',
        'all_states' => 'All publication statuses',
        'locale' => 'Language',
        'all_locales' => 'All languages',
    ],

    'editor' => [
        'required_for_publication' => 'Fields marked * are required for publication. You can save an incomplete draft.',
        'title' => 'Edit content record',
        'create_title' => 'New content record',
        'content' => 'Content',
        'publication' => 'Publication',
        'ownership' => 'Authorship and ownership',
        'locale' => [
            'label' => 'Language versions',
            'existing_translation' => 'Translation available',
            'new_translation' => 'Translation missing',
            'disabled' => 'Language unavailable',
        ],
        'tabs' => [
            'content' => 'Content',
            'settings' => 'Settings',
        ],
        'sections' => [
            'localized_content' => 'Content',
            'localized_content_help' => 'Record details',
            'recommendation' => 'Recommendation',
            'recommendation_help' => 'Show among recommended records',
            'display' => 'Display settings',
            'display_help' => 'Record display options',
            'gallery_help' => 'Gallery images',
            'attachments_help' => 'Downloadable files',
            'publication_help' => 'Publication status and date',
            'ownership_help' => 'Change history and owner',
            'thumbnail_help' => 'Image in listings and shared links',
        ],
        'not_implemented' => 'Not available yet',
        'thumbnail' => [
            'title' => 'Main image',
            'help' => 'Used in listings and shared links.',
        ],
        'created' => 'Content record created',
        'updated' => 'Content record saved',
    ],

    'validation' => [
        'type_disabled' => 'This content type is inactive. New records cannot be created.',
        'translation_required' => 'Enter a title in at least one language',
        'locale_required' => 'Select a language',
        'title_required' => 'Title is required',
        'title_max_length' => 'Title must be 255 characters or fewer',
        'author_max_length' => 'Author name must be 255 characters or fewer',
        'page_title_max_length' => 'Page title must be 180 characters or fewer',
        'meta_description_max_length' => 'Meta description must be 255 characters or fewer',
        'keywords_max_length' => 'Keywords must be 180 characters or fewer',
        'tag_max_length' => 'Each tag must be 255 characters or fewer',
        'locale_invalid' => 'The selected language is not enabled',
        'publication_invalid' => 'Select a valid publication status',
        'canonical_route_base_missing' => 'To publish, select a related record with an active public URL in this language.',
        'canonical_route_base_invalid' => 'The public URL cannot be created because the resulting path is invalid or too long.',
        'owner_invalid' => 'The selected owner does not exist or has been deleted',
        'not_found' => 'The content record does not exist',
        'save_failed' => 'The content record could not be saved',
    ],

    'confirm' => [
        'delete' => 'Delete this content record?',
        'restore' => 'Restore this content record as a draft?',
    ],

    'audit' => [
        'events' => [
            'created' => 'Content record created',
            'updated' => 'Content record updated',
            'translation_created' => 'Content record translation added',
            'translation_updated' => 'Content record translation updated',
            'published' => 'Content record published',
            'unpublished' => 'Content record moved to draft',
            'deleted' => 'Content record deleted',
            'restored' => 'Content record restored as a draft',
            'owner_transferred' => 'Content record owner changed',
        ],
    ],

    'permissions' => [
        'view' => 'View content records',
        'view_own' => 'View own content records',
        'create' => 'Create content records',
        'edit' => 'Edit content record',
        'edit_own' => 'Edit own content records',
        'publish' => 'Publish content records',
        'publish_own' => 'Publish own content records',
        'delete' => 'Delete content records',
        'delete_own' => 'Delete own content records',
        'restore' => 'Restore content records',
        'restore_own' => 'Restore own content records',
        'assign_owner' => 'Change content record owners',
    ],
];
