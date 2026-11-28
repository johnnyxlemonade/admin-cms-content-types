# Integration contract migration map

Prepared before implementation from `RecordLifecycleTest.php` (2,135 lines after
readability cleanup; original execution: 1 test, 392 assertions). Line references
below identify that frozen source, not the replacement files. This is a test
migration inventory, not a new production contract. Test files are under
`tests/Integration`; all names in the table include the `test` method prefix.

Each test method starts with a fresh schema in the explicitly selected
`content_types_test_*` database. No enclosing transaction hides lifecycle commits
or DDL. The environment provides connections, schema, field services and service
construction only. Content types, fields, records, publication and relation data
are created visibly in each scenario. No test depends on another test's state.

| Old block / contract | New file | New method | Required visible setup | Important assertions | Exceptions / rollback / SQL |
| --- | --- | --- | --- | --- | --- |
| 200–223 legacy ordering migration | ContentTypeMigrationIntegrationTest.php | testBackfillsSortOrderForLegacyTypes | Pre-sort-order schema, two legacy types | Catalog works before migration; backfilled 0/1 order and IDs | Apply actual AddContentTypeSortOrder migration |
| 224–228, 2027–2030 no system body columns | ContentTypeMigrationIntegrationTest.php | testCreatesRecordsWithoutSystemBodyColumns | Current migrations | No summary/content columns | information_schema assertion |
| 230–267 definition order and disabled catalog | ContentTypeDefinitionIntegrationTest.php | testOrdersTypesAndRetainsDisabledDefinitions | Two types | Default order, explicit order, ID tie-break, disabled remains known, thumbnail defaults off | Revision-aware updates |
| 1831–1853 disabled type | ContentTypeDefinitionIntegrationTest.php | testDisablingTypePreventsDraftCreation | Type and existing record | Existing Admin record survives; no extra draft | DomainException records.validation.type_disabled |
| 1855–1860 per-type locales | ContentTypeDefinitionIntegrationTest.php | testListsLocalesPerTypeIncludingInactiveContentLocale | Two types, cs/de drafts, disable de | Locales stay type-scoped; existing content locale retained | Admin locale contract |
| 348–375 empty draft / no-op / missing title | RecordLifecycleIntegrationTest.php | testSavesEmptyDraftWithoutRouteOrDuplicateAudit | Required text definition, empty draft | No route; identical content/audit snapshot on repeated save | Untitled publication rejected |
| 376–438 scalar publication / validation / no-op | RecordLifecycleIntegrationTest.php | testPublishesTypedValuesAndRejectsInvalidChangesAtomically | Explicit required scalar definitions and valid/invalid values | Exact stored values, option code, decimal precision, no-op audit | Required/invalid fields; snapshot unchanged |
| 439–456 shared values and translation | RecordLifecycleIntegrationTest.php | testPreservesRequiredSharedValuesAcrossTranslations | Required shared integer plus localized text | English save preserves Czech localized value; shared value changes both | Empty required shared value rejected; no new translation |
| 458–472 foreign type access | RecordLifecycleIntegrationTest.php | testRejectsForeignTypeReadsAndDeletion | Two types, record in first | Editor/translation/owner lookup null; root survives | DomainException |
| 526–569 audit rollback | RecordLifecycleIntegrationTest.php | testRollsBackContentAndValuesWhenAuditFails | Draft with shared integer and localized decimal; failing audit writer | Root, publication state, routes, scalar values and audit unchanged | RuntimeException after write; full rollback |
| 514–525 delete/restore | RecordLifecycleIntegrationTest.php | testRestoresDeletedRecordAsDraft | Published record and grid | Deleted omitted; restored translation is draft | Lifecycle delete/restore |
| 488–513 relational value integrity | RecordLifecycleIntegrationTest.php | testDatabaseRejectsInvalidScalarValueOwnership | Localized text, shared integer, select option | Duplicate, wrong type and wrong storage rejected | Real MySQL constraints |
| 571–630 custom media definitions | RecordMediaIntegrationTest.php | testCustomMediaSurvivesDefinitionArchiveAndRestore | Four custom media kinds | No scalar values; usage follows archival state; file identity retained | Rename/layout changes preserve storage |
| 631–720 system media capabilities | RecordMediaIntegrationTest.php | testSystemMediaCapabilitiesPreserveFilesAndOrdering | Thumbnail, gallery, attachments | Source replacement, capability combinations, attachment order, removal isolation | Same usage registrations; no browser |
| 1095–1126 public media | RecordMediaIntegrationTest.php | testPublicMediaSeparatesSystemAndCustomUsages | Published record, system media, custom thumbnail field | Valid images/files, null missing thumbnail, field lookup independent, replacement visible in fresh reader | Unknown media field InvalidArgumentException |
| 302–347 relation DB integrity | RecordRelationIntegrationTest.php | testDatabaseRejectsInvalidRelationIdentity | Two types and a link | Original target retained | Duplicate, self/wrong target type, wrong source type constraint failures |
| 740–803 required relation / ordered links / fallback | RecordRelationIntegrationTest.php | testSavesRequiredSingleAndOrderedMultipleRelations | Required single and optional multiple fields; two targets | Missing required fails; single/multiple order; fallback title and source identity | DefinitionValidationException |
| 1644–1696 reorder / locale / invalid / clearing | RecordRelationIntegrationTest.php | testPreservesSharedRelationsAndRejectsInvalidTargets | Published source, two targets, single/multiple fields | Reordering, translation preservation, explicit clearing, multiplicity flag | Duplicate/self/string/missing targets; required clearing rejected |
| 1697–1713 relation write rollback | RecordRelationIntegrationTest.php | testRollsBackScalarAndRelationChangesWhenInsertFails | Shared scalar, relation, failing INSERT trigger | Full content/route/audit snapshot unchanged; no link | DatabaseException after scalar write; trigger removed finally |
| 1761–1782 authorization and scalar failure | RecordRelationIntegrationTest.php | testRejectsUnauthorizedTargetsAndInvalidScalarChanges | Source, target, integer; allowed and denied authorization | Links unchanged on each failure; allowed write succeeds | DefinitionValidationException |
| 1783–1832 deleted target / archival | RecordRelationIntegrationTest.php | testPreservesStoredLinksWhenTargetsOrFieldsAreArchived | Required single and multiple fields | Existing deleted target retained, new assignment rejected, required clearing rejected, field archival retains links | DefinitionValidationException |
| 1861–1903 same-type relations | RecordRelationIntegrationTest.php | testRejectsSelfAndForeignTypeTargets | Self-targeting field, two same-type records and foreign record | Invalid links absent | DefinitionValidationException |
| 1973–2021 relation multiplicity | RecordRelationIntegrationTest.php | testChangesMultiplicityWithoutDiscardingLinks | Self relation, DefinitionService, two targets | Single→multiple retains links; multiple→single rejected until one remains | DefinitionValidationException; persisted links unchanged |
| 854–1009 repeater creation/localization/order | RecordRepeaterIntegrationTest.php | testRejectsMissingRequiredRepeaterChild, testLocalizesAndReordersRepeaterItems | Required repeater; localized title/richtext and shared note | Stable IDs, global ordering, localized values, shared note, public read | Missing child rejected without inserts |
| 1011–1075 repeater removal/archive | RecordRepeaterIntegrationTest.php | testRemovesRepeaterItemsAndTheirValues, testArchivesChildDefinitionsWithoutLosingValues | Two repeater items with translated children | Removed item values deleted; archived child's historical values retained; public fields omit repeater scalar | Separate removal and definition archival checks |
| 1064–1094 public object / scalar selection | PublishedRecordIntegrationTest.php | testReadsPublishedFieldsAndFilteredCollections | Published text/integer record | Identity/title/URL/display, typed scalar values; search/range/sort result | Unknown field rejected |
| 1178–1202 unavailable module / locale | PublishedRecordIntegrationTest.php | testHidesUnavailableModuleAndUnpublishedTranslations | Published cs, draft en, enabled/disabled module resolvers | Empty record/collection/others/sitemap; isPublic false | Existing public signatures |
| 1208–1229 ID selection / multi-type records | PublishedRecordIntegrationTest.php | testSelectsIdsAndHydratesMultipleTypes | Scalar filter, relation target, published/draft records | Filtered IDs, requested type grouping, draft omitted, object identity reused | ID-selection semantics |
| 1282–1354 public errors / relation presence / search | PublishedRecordIntegrationTest.php | testFiltersRelationPresenceAndSearchAndRejectsInvalidFilters | Relation, scalar option and repeater | Presence true/false, title search, related-title sort, out-of-range page | Unknown type/relation, invalid option/repeater filter |
| 1365–1421 publication windows / locale / optional route | PublishedRecordIntegrationTest.php | testAppliesPublicationVisibilityAndOptionalRoutes | Two published targets with fixed dates; en translation | others excludes current before limit; future/disabled locale hidden; no route gives null URL | isPublicInAnyLocale; unsupported tag empty |
| 1835–1843, 2022–2025 disabled/deleted public | PublishedRecordIntegrationTest.php | testHidesDisabledTypesAndDeletedRoots | Published routed record | record/collection/sitemap omit disabled/deleted content | Fresh reader scope after state changes |
| 1203–1207, 1255–1271, 1297–1308, 1363–1364 | PublishedRecordRelationsIntegrationTest.php | testReturnsOnlyVisibleRelatedAndReferencingRecords | Published source, published and draft targets; foreign source ID | related, relatedIds, relatedForRecords, referencing, referencingIdsForTypes; stored order | Draft targets and foreign sources omitted |
| 1255–1266 batched field ID requests | PublishedRecordRelationsIntegrationTest.php | testMapsRelationFieldsAcrossRequestedRecordSets | Two fields/types with visible and unavailable sources | Every requested source retains empty/default slot; field and type grouping | Typed requests exercised through facade |
| 1932–1953 relation batching | PublishedRecordRelationsIntegrationTest.php | testBatchRelationsDoNotExceedSingleSourceQueryCount | Reciprocal published same-type links; separate fresh readers | Exact related IDs in both directions | Batch query count <= one source read |
| 1961–1970 stored links batch | PublishedRecordRelationsIntegrationTest.php | testLoadsMultipleSourceFieldsInOneQuery | Two source/type/field combinations | Two rows and identities | Exactly 1 relationRowsForSources query |
| 1231–1254 request-local reuse | PublishedRecordRelationsIntegrationTest.php | testReusesHydratedRecordsWithoutSkippingUnknownTargetVisibility | Hydrated source/visible target, stored link to draft target | Same objects and grouped records | 0 repeat hydration queries; then 2 relation/unknown-target queries |
| 1128–1146 sitemap projection | PublishedRecordProjectionIntegrationTest.php | testSitemapUsesLightweightProjection | Published routed record; preloaded metadata | URL, type code, immutable timestamp | Exactly 2 queries; no full hydration |
| 1147–1177 sitemap freshness/routing | PublishedRecordProjectionIntegrationTest.php | testSitemapUsesLatestTimestampAndExcludesDeletedRoutes | Root/translation/route with distinct timestamps | max timestamp, removed route omitted | Locale and route availability |
| 1272–1281 references | PublishedRecordProjectionIntegrationTest.php | testProjectsReferenceLabelSortAndOptionGroup | Text/integer/select fields and canonical route | Title, label, URL, option code group | Lightweight reference API |
| 474–487, 804–837 Admin filtering | RecordAdminPresentationIntegrationTest.php | testFiltersScalarGridColumnsWithOwnerScope, testFiltersAndPaginatesRelationGridColumns | Text/numeric/date/select/relation fields and two targets | Owner scope, scalar/date/relation filters, total, next page empty | Database pagination |
| 1198–1201 Admin translation contract | RecordAdminPresentationIntegrationTest.php | testAdminTranslationHasNoSystemBodyFields | One draft | No summary/content in Admin translation | Same root/translation schema |
| 1427–1549 editor and old input | RecordAdminPresentationIntegrationTest.php | testRendersRelationFieldsWithOrderedOldInput, testRendersRepeaterItemsWithStableInputNames | Single/multiple relation, repeater, router and view resources | async/ordered/multiple markers, CSS, selected order, presence marker, repeater names | Forged target removed; no browser |
| 1550–1595 grid presentation | RecordAdminPresentationIntegrationTest.php | testProjectsRelationsAndExcludesNonScalarGridColumns | Relation, repeater, media fields | Async filter URL, relation labels, excluded repeater/media columns | Existing grid provider |
| 1597–1643 async options | RecordAdminPresentationIntegrationTest.php | testServesLocalizedSelectedAndValidatedRelationOptions | Two targets, localized titles and controller | Search, selected item, full list, translated search | 200 and invalid-input 400 |
| 1715–1760, 1799–1812 denied/deleted options | RecordAdminPresentationIntegrationTest.php | testRestrictsRelationOptionsWithoutPermission, testRetainsDeletedRelationSelections | Allowed/denied principals, soft-deleted target | Denied old input removed; existing deleted selection labelled; grid filters stored links | Both controller variants 403 |

## Coverage reconciliation

All listed contracts have passing replacements; the original scenario has been
removed after the replacement suite passed. Repeated `assertNotNull` checks used only to narrow database result types
need not retain an identical count. Typed scalar normalization remains covered by
`tests/Unit/PublishedRecordBaseRowTest.php`; persistence, publication and media
behavior remain integration contracts. No assertion is weakened to accommodate a
failure. SQL budgets above remain separate tests, not incidental assertions in
larger scenarios. Run the whole integration directory in normal and randomized
order to verify independence, then package QA. Production files are hash-checked
against their pre-task contents.

### Implementation refinement

The first split exposed a few methods that still combined independent contracts.
Before the final move, split these further within the same owning classes:

- Admin scalar/owner filtering and relation pagination use separate methods and
  only their required field definitions.
- Relation editor rendering and repeater editor rendering use separate fixtures.
- Unauthorized option access and retained deleted selections are separate tests.
- Repeater required-child rejection, localization/order, item removal and child
  archival have independent database state.

This adds methods, not shared domain fixtures or new test-support classes. The
batch relation budget is the original stronger contract: a two-source batch uses
no more queries than a one-source read, each with a fresh reader.

### Assertion reconciliation

The assertion review compares behavior and fixture preconditions, not only the
aggregate count:

- Empty-draft and published no-op snapshots, invalid scalar writes, foreign-type
  access, MySQL ownership constraints and both post-write rollback paths remain.
- The audit failure still occurs after publication/content/value writes; a full
  pre-write snapshot now also explicitly protects the draft state and routes. The relation trigger
  still fails after a scalar mutation; content, routes and audit are compared
  against the full pre-write snapshot, and stored links are asserted separately.
- Delete/restore uses a minimal unfiltered grid instead of unrelated scalar
  filters; it still asserts zero deleted rows and restoration to draft state.
- Public media uses two gallery images to retain ordering coverage, soft-deleted
  thumbnail/attachment identities to retain exclusion coverage, a valid custom
  thumbnail and an image identity without a source to retain hydration rules.
- Repeater public assertions use the local `$record` variable; retained item IDs,
  exclusion from scalar fields and archived-child history are still checked.
- The disabled-type record count is one instead of three because unrelated target
  records are no longer created; the assertion still proves that failed creation
  did not insert another root. No exception expectation was weakened.
- Unknown media field errors use PHPUnit's `expectException` instead of a manual
  fail/catch block. Dedicated-database validation is enforced by the environment
  before any destructive operation.
- Shared typed scalar normalization remains in the existing BaseRow unit test;
  no database assertion was removed on the assumption that getters prove storage.

## Completed verification (2026-11-28)

Executed through DEMO DDEV and the package's local Composer installation on PHP
8.3.36 / PHPUnit 12.5.45:

| Check | Result |
| --- | --- |
| PHP-CS-Fixer | Clean |
| PHPStan | No errors |
| Default DB-free PHPUnit suite | 159 tests, 1,015 assertions |
| Full replacement integration directory | 50 tests, 420 assertions |
| Integration in random order, seed 20261128 | 50 tests, 420 assertions |
| Contract map reconciliation | All 50 test methods mapped; no stale method names |
| Production SHA-256 comparison | All 86 source files unchanged from task start |
| Diff whitespace checks | Clean, including new integration files |

The original baseline was one integration test with 392 assertions. The increase
comes from independent setup checks and explicit boundary assertions, not from
using assertion count as a substitute for the contract reconciliation above.
The default suite configuration remains DB-free. No browser/E2E tests were run.
