# Lemonade CMS Content Types

[![Tests](https://img.shields.io/github/actions/workflow/status/johnnyxlemonade/admin-cms-content-types/phpunit.yml?branch=main&label=Tests&logo=githubactions&logoColor=white&labelColor=0f766e)](https://github.com/johnnyxlemonade/admin-cms-content-types/actions/workflows/phpunit.yml)
[![PHP 8.3–8.6](https://img.shields.io/badge/PHP-8.3%20%7C%208.4%20%7C%208.5%20%7C%208.6-777BB4?logo=php&logoColor=white)](#requirements)
[![PHPStan](https://img.shields.io/github/actions/workflow/status/johnnyxlemonade/admin-cms-content-types/phpstan.yml?branch=main&label=PHPStan&logo=php&logoColor=white&labelColor=5b4baf)](https://github.com/johnnyxlemonade/admin-cms-content-types/actions/workflows/phpstan.yml)
[![License](https://img.shields.io/badge/license-Apache--2.0-green.svg)](LICENSE)

## Introduction

Content Type Builder for Lemonade Admin. Define fields and manage records through
standard CMS editors and DataGrids. The host application owns public rendering.

## Features

- Visual field layout with validation, defaults and localized values.
- Text fields: `text`, `textarea`, `richtext`.
- Scalar fields: `integer`, `decimal`, `boolean`, `date`, `datetime`, `select`.
- Media fields: `image`, `gallery`, `file`, `files`.
- `relation`: single or multiple links to records of a configured Content Type.
- `repeater`: ordered groups with `text`, `textarea` and `richtext` children; no nesting.
- Drafts, publication, SEO, ownership, permissions, audit and soft deletion.
- Optional thumbnail, gallery, attachments and localized tags per type.
- Published record API with filtering, search, pagination, relations and sitemap entries.
- Czech and English Admin interface.

## Requirements

- PHP 8.3 or newer, tested on PHP 8.3–8.6.
- `johnnyxlemonade/framework:dev-main`.
- `johnnyxlemonade/admin-platform:dev-main`.
- `johnnyxlemonade/cms-core:dev-main`.

## Installation

```bash
composer require johnnyxlemonade/admin-cms-content-types:dev-main
```

Composer metadata registers the module automatically. Run the host's migrations,
permission sync and Admin asset publication before use.

Grant `cms.content-types.view` and `cms.content-types.manage_definitions` to
Builder users. Record permissions are separate for each type; permission sync
does not grant access to roles.

## Usage

Open `<admin-base>/cms/content-types` to create a type and arrange its fields.
Enabled types appear in the Content menu. Drafts may be incomplete; publication
requires all required values.

Thumbnail, gallery, attachments and tags are off by default. Enable them in the
type definition. Disabling a capability or archiving a field preserves its data.
Optional localized route prefixes apply to newly reserved URLs.

## Public records

Inject [PublishedRecordReadModel](src/Public/PublishedRecordReadModel.php) and pass
`PublicLocaleResolution` from CMS routing. Type and field codes below are examples
of definitions created in the Builder.

```php
$page = $records->collection(
    typeCode: 'publication',
    locale: $locale,
    filters: ['publisher' => 'Archive'],
    sortBy: 'year',
    perPage: 12,
);

foreach ($page->getItems() as $record) {
    $title = $record->getTitle();
    $year = $record->getField('year')->getValue();
    $url = $record->getPublicUrl();
}

$pagination = $page->getPagination('/publikace', query: ['publisher' => 'Archive']);
```

Reads enforce publication, locale and type availability. `record()` returns
`null` when unavailable; collections and relations return empty results when nothing matches.
A visible record without a canonical route has a `null` public URL.

| Method | Use |
| --- | --- |
| `record()` / `collection()` | One record or a filtered page |
| `related()` / `relatedForRecords()` | Visible relation targets for one or multiple source records |
| `referencing()` | A page of records linking to a target |
| `references()` | Lightweight record references |
| `sitemapEntries()` | Canonical URLs and update times for the host's sitemap provider |

[PublishedRecord](src/Public/PublishedRecord.php) exposes scalar fields, repeaters,
media, tags and SEO through getters. Relations load only when requested.

## Development

From the package root:

```bash
composer install
composer test
composer stan
composer cs:check
composer qa
```

## License

Lemonade CMS Content Types is licensed under the [Apache License 2.0](LICENSE).
