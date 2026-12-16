# Changelog

## 2.0.1 - 2026-12-16

### Package Metadata

- Added package authors and support contacts and clarified the Composer package description.

## 2.0.0 - 2026-12-16

### Compatibility

- Updated first-party Lemonade dependencies to `^2.0` for the coordinated ecosystem release.
- Aligned media integration fixtures with the unified original-storage contract.

## 1.2.1 - 2026-12-08

### Changed

- Shortened layout-tab action labels in Czech and English.

## 1.2.0 - 2026-12-07

### Added

- Added optional canonical URLs, SEO, display settings and media capabilities per Content Type.
- Added custom sortable layout tabs while preserving the flat layout variant.
- Added static and relation-based canonical route bases with atomic cycle validation.
- Added application-level and database-backed uniqueness for supported dynamic scalar fields.
- Added migrations for layout tabs, optional system features, relation route bases, unique value
  hashes and 255-character record titles.

### Changed

- Simplified definition saving, record value preparation and provider construction without changing
  the public record read API.
- Batched definition usage checks, repeater reads, published relations and scalar, relation,
  repeater and unique-hash writes.
- Reused loaded value state, skipped unchanged scalar writes and bounded LONGTEXT write batches by
  row count and payload size.
- Preserved archived select options, historical values, localized values and repeater identities
  during definition and record updates.
- Serialized route-base graph changes, retained deterministic lock ordering and validated newly
  added relation targets under shared locks.
- Reused Admin Platform date cells and split index and editor page providers so each operation builds
  only its required dependencies.
- Normalized a present but empty repeater to its canonical empty payload before framework validation.

### CI/CD Security

- Pinned external GitHub Actions to verified commit SHAs, disabled persisted checkout credentials in
  read-only workflows and added Dependabot updates for GitHub Actions.

### Development Dependencies

- Pinned PHPStan to `2.4.0`.

### Documentation

- Documented optional Content Type capabilities, layout tabs, unique values and relation-based route
  bases.
- Added a security policy for the current stable release and private vulnerability reporting.
