# Changelog

All notable changes to this project will be documented in this file.

The format is based on Keep a Changelog.

## v3.0.0 - 2026-12-17

### v3.0.0

#### ✨ Highlights

##### 🌟 Edit without changing the live form

Administrators can revise questions, access rules and schedules while respondents continue to use the published snapshot. Publish after review or withdraw access while keeping the latest work. Restore an earlier version into the draft without moving existing submissions.

##### 📦 Breaking changes and upgrade

Deploy the Laravel and Nuxt packages together. Back up the database and files, install `evanschleret/formforge:^3.0` and run `php artisan migrate` before accepting writes. The migration adds `is_workspace` and `live_version` without rewriting historical definitions or response links. Review private legacy forms before republishing. Dropping these columns loses live pointers.

- Load the working resource through `GET /forms?key={key}`. Public routes expose only the current live version of managed forms. Use `GET /forms/{key}/published` for management inspection.
- Send the current `revision_id` in `If-Match` for managed PATCH, publish and unpublish requests. Missing preconditions return 428. Conflicts return 409. Preserve local changes and compare before retrying.
- The working version can stay the same across edits. Use complete pages for multi-page changes. An ambiguous flat replacement returns 422.

```http
PATCH /api/formforge/v1/forms/contact
If-Match: "01WORKINGREVISION"
Idempotency-Key: 84eb5b69-ac73-4e3b-bf75-064e5b24f8a2
Content-Type: application/json

{"title":"Contact our team"}
```
Repeat the original key and precondition if the response is lost. Send `{"restore_version":"2"}` or `{"discard_changes":true}` alone to replace the draft after confirmation.

Read the [3.0 migration guide](https://formforge.schleret.ch/docs/getting-started/migration-v3).

#### 🚀 Features

- **Forms** — Reuse working drafts, freeze published snapshots and serialize competing changes. Protect linked responses and quotas, defer attachment removal until commit and support conditional deletion. [(781b1d7)](https://github.com/EvanSchleret/FormForge/commit/781b1d7)

#### 🐛 Bug Fixes

- **Uploads** — Correct the deprecation warning for `staged` and `direct`. Both remain available in 3.0 for compatibility. Use `managed` for new integrations. [(827b332)](https://github.com/EvanSchleret/FormForge/commit/827b332)

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.4.1...v3.0.0](https://github.com/EvanSchleret/FormForge/compare/v2.4.1...v3.0.0)

## v2.4.1 - 2026-12-08

### v2.4.1

#### ✨ Highlights

##### 🛡️ Safer generated field labels

Field labels generated from field names are now sanitized before they appear in normalized schemas and submission statistics. Allowed rich text formatting remains supported.

#### 🐛 Bug Fixes

- **Schema**: sanitize final field labels, including defaults generated after an empty or removed label. [(14fec26)](https://github.com/EvanSchleret/FormForge/commit/14fec26)

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.4.0...main](https://github.com/EvanSchleret/FormForge/compare/v2.4.0...main)

## v2.4.0 - 2026-11-11

### v2.4.0

#### ✨ Highlights

##### 🛡️ PHP-aware upload validation

FormForge now checks uploads against a configurable extension and MIME allowlist and enforces PHP-aware limits. The defaults allow PDF, JPEG, PNG, WebP, and plain text, with a maximum of 10 MiB per file, 20 MiB per submission, and five files. Effective limits are included in form schemas so clients can validate against them.

##### 🦠 Optional virus scanning

Virus scanning remains optional. When phpMussel is configured, FormForge rejects uploads if malware is detected, scanning fails, or signatures exceed the configured age limit, which defaults to seven days.

> 💡 **Tip**
>
Install `phpmussel/core` with Composer, then run `php artisan formforge:scanner:install --scanner=phpmussel`. Laravel’s scheduler refreshes signatures; use `php artisan formforge:scanner:check` to verify scanner readiness.

#### 🚀 Features

- **Uploads**: Add configurable extension and MIME allowlists, PHP-aware file and submission limits, and optional phpMussel and ClamAV REST scanner drivers. The `staged` and `direct` modes remain available but are deprecated and planned for removal in v3.0.0 [(693dc0f)](https://github.com/EvanSchleret/FormForge/commit/693dc0f)

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.3.1...v2.4.0](https://github.com/EvanSchleret/FormForge/compare/v2.3.1...v2.4.0)

## v2.3.1 - 2026-10-25

### v2.3.1

#### ✨ Highlights

##### 🗑️ Delete responses with their form

Deleting a form now also deletes its associated responses and uploaded response files by default. Pass `delete_responses=false` to retain responses; the API reports the number deleted in `data.deleted_responses`.

```http
DELETE /api/formforge/v1/forms/{key}?delete_responses=false



```
#### 🚀 Features

- **Management API**: delete a form’s responses and uploaded files by default, with an option to retain them [(2491fb9)](https://github.com/EvanSchleret/FormForge/commit/2491fb9)

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.3.0...v2.3.1](https://github.com/EvanSchleret/FormForge/compare/v2.3.0...v2.3.1)

## v2.3.0 - 2026-10-25

### v2.3.0

#### ✨ Highlights

##### 🔐 Shared access code challenges

Forms can require a shared access code before revealing their schema. FormForge validates the code through a short-lived, form- and scope-bound challenge, then grants temporary access to the public form endpoints. This is separate from `submission_code`, which continues to protect response submission.

##### ⚙️ Settings-only updates

Integrations can update form settings through a partial `PATCH` without resending the full form schema. Omitted fields remain unchanged.

#### 🚀 Features

- **Management API**: validate settings-only form updates and preserve existing settings when fields are omitted ([ (813489e) ](https://github.com/EvanSchleret/FormForge/commit/813489e694f6beb5ad0ff9556586952e2d15530f))
- **Form access**: add shared-code challenges with configurable expiry and attempt limits, plus temporary authorization scoped to the form and owner ([ (cbb36a1) ](https://github.com/EvanSchleret/FormForge/commit/cbb36a150ee7e8ab50687b75af6f6cb7a67e783e))

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.2.0...v2.3.0](https://github.com/EvanSchleret/FormForge/compare/v2.2.0...v2.3.0)

## v2.2.0 - 2026-10-25

### v2.2.0

#### ✨ Highlights

##### 📊 Question-level response analytics

FormForge now exposes a version-aware statistics endpoint so applications can summarize survey responses without downloading individual submissions. Results include submission totals, daily or weekly trends, and per-question eligibility, answer counts, and response rates. Summaries adapt to each field type, covering choice distributions, numeric and text-length aggregates, temporal buckets, file metadata, and address-part response rates. Raw text answers are not returned, and conditional fields count as eligible only when visible.

```http
GET /api/formforge/v1/forms/{key}/statistics?version=1&granularity=week&timezone=Europe%2FZurich





```
Optional filters include a date range and `is_test`.

##### 🧩 TypeScript-friendly response contracts

The statistics response includes TypeBridge metadata, with Composer scripts to generate and check the TypeScript declarations used by the client package.

#### 🚀 Features

- **Statistics**: add the authorized `GET /forms/{key}/statistics` management route with a dedicated `management.statistics` ability, version/date/test/timezone filters, daily and weekly aggregates processed in chunks, and summaries adapted to each question type. Document the capability in the README. ([#8](https://github.com/EvanSchleret/FormForge/pull/8)) ([(de521d3)](https://github.com/EvanSchleret/FormForge/commit/de521d3)) ([(65ff41c)](https://github.com/EvanSchleret/FormForge/commit/65ff41c))

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.1.1...v2.2.0](https://github.com/EvanSchleret/FormForge/compare/v2.1.1...v2.2.0)

## v2.1.1 - 2026-09-30

### v2.1.1

#### 🐛 Bug Fixes

- **Security**: require authentication and a Gate ability for management routes by default, and raise the minimum supported Laravel versions to patched releases ([#6](https://github.com/EvanSchleret/FormForge/pull/6)) ([(c106f9f)](https://github.com/EvanSchleret/FormForge/commit/c106f9f))

#### ❤️ Contributors

- @EvanSchleret

Full Changelog: [v2.1.0...v2.1.1](https://github.com/EvanSchleret/FormForge/compare/v2.1.0...v2.1.1)

## v2.1.0 - 2026-07-19

### ✨ Highlights

#### 📦 Advanced file upload validation

File fields now support accepted types, maximum file counts, per-file size limits, and cumulative size limits through the DSL and backend validation.

```php
Form::define('documents')
    ->version('1')
    ->file('attachments')
        ->multiple()
        ->accept(['.pdf', 'image/*'])
        ->maxSize(5_000_000)
        ->maxFiles(3)
        ->maxTotalSize(10_000_000);







```
#### 🛡️ Optional ClamAV scanning

Managed and staged uploads can be scanned through a remote ClamAV REST service such as `ajilaag/clamav-rest`, with optional HTTPS Basic Authentication.

```dotenv
FORMFORGE_CLAMAV_ENABLED=true
FORMFORGE_CLAMAV_ENDPOINT=https://clamav.example.com/v2/scan
FORMFORGE_CLAMAV_USERNAME=clamav-client
FORMFORGE_CLAMAV_PASSWORD=secret
FORMFORGE_CLAMAV_TIMEOUT=30







```
### 🚀 Features

- **Uploads**: add file limits and optional ClamAV REST antivirus scanning (`0e52645`)

### ❤️ Contributors

- @EvanSchleret

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v2.0.0...v2.1.0

## v2.0.0 - 2026-06-30

### v2.0.0

We are thrilled to announce FormForge (API) v2.0.0, a major release that strengthens the schema foundation, makes export/import flows reliable, and adds deterministic resolution by form UUID.

##### Added

- Introduced a stable exportable field model for schema-driven CSV template generation, import mapping, and header validation
- Added explicit flattening for composite fields, with `address` expanded into exportable leaf fields
- Added public form resolution by `form_uuid`, with deterministic latest-version selection through `FormManager`, `ScopedFormManager`, and `FormDefinitionRepository`
- Added reusable export/import helper APIs so downstream consumers can rely on the same schema source of truth

##### Changed

- Export and import flows now share one schema-derived representation instead of assuming one field equals one column
- Composite fields are no longer treated as a single CSV column by default
- Latest-by-UUID resolution now uses stable ordering by `version_number DESC` and `id DESC`
- Validation and submission flows continue to use the same normalized schema model

##### Tests

- Added coverage for simple fields, composite fields, `address` expansion, header validation, unknown and missing forms, and latest-by-UUID resolution

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.5.2...v2.0.0

## v1.5.2 - 2026-05-28

### v1.5.2

#### Added

- Backend now accepts submission/validation payload keys by canonical `name` and `field_key` (default mode: `both`)
- New validation config: `formforge.validation.input_key_mode` with:
  - `name_only`
  - `field_key_only`
  - `both` (default)
  

#### Changed

- Input key resolution now follows:
  
  1. exact `name`
  2. fallback exact `field_key`
  
- When both `name` and `field_key` are provided for the same field, `name` takes precedence
  
- Payload sanitization/allowed-fields flow now supports `field_key` inputs through canonical normalization
  

#### Error handling

- Explicit conflict error when multiple aliases target the same field in a conflicting way
- Unknown field behavior unchanged (`reject_unknown_fields` still applies as before)

#### Tests

- Added/updated coverage for:
  - `name`-only payload
  - `field_key`-only payload
  - mixed `name + field_key` payload
  - collision/conflict scenarios
  - unknown field rejection compatibility
  

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.5.1...v1.5.2

## v1.5.1 - 2026-05-28

### v1.5.1

#### Fixed

- Added support for filtering form query routes by linked category slug using `field: "category_slug"`.
- Resolved mismatch where `category` filtering targeted stored category reference (key) and could not match category slug values.

#### Added

- New `category_slug` field support in `http.query_routes.forms.where` predicates.
- Feature test coverage for form query route filtering by category slug.

#### Documentation

- Updated Query Routes docs to clarify:
  - `category` filters by stored category reference/key
  - `category_slug` filters by related category slug
  

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.5.0...v1.5.1

## Unreleased

- Submission/validation payloads now accept `name` and `field_key` input keys (default `formforge.validation.input_key_mode=both`).
- Input key resolution now prefers exact `name`, then exact `field_key`.
- If the same target field receives multiple non-name aliases in one payload, an explicit conflict error is raised.
- Unknown fields handling remains unchanged (`reject_unknown_fields` still applies).

## v1.5.0 - 2026-05-28

### v1.5.0

#### Added

- Introduced `http.query_routes` configuration for reusable, named query routes.
  
- Added new management endpoints:
  
  - `GET /form-routes/{routeKey}`
  - `GET /category-routes/{routeKey}`
  
- Enabled scoped and non-scoped support for query routes.
  
- Added nested predicate DSL with logical groups:
  
  - `all` (AND)
  - `any` (OR)
  
- Added rich operators:
  
  - `eq`, `neq`, `gt`, `gte`, `lt`, `lte`
  - `in`, `not_in`
  - `contains`, `starts_with`, `ends_with`
  - `is_null`, `not_null`
  - `between`
  
- Added aggregate filtering support:
  
  - `responses_count` for form routes
  - `forms_count` for category routes
  

#### Changed

- HTTP route listing command now includes query route endpoints.
- Authorization action map and base policy now include:
  - `management.form_route`
  - `management.category_route`
  

#### Tests

- Added feature coverage for form route resolution and category route resolution.

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.4.0...v1.5.0

## v1.4.0 - 2026-05-27

### v1.4.0

#### Added

- Runtime locale resolution for backend validation flows:
  
  - explicit method locale
  - query param (`formforge_locale`)
  - header (`X-FormForge-Locale`)
  - config/app locale fallback chain
  
- EN/FR translation resources for FormForge backend messages.
  
- Publishable package language files via `formforge-lang`.
  

#### Changed

- Validation and field-level backend responses now use translatable message keys while preserving canonical technical keys.
- Partial validation flows continue to return canonical field keys; only message text is localized.
- Backend docs reorganized with a dedicated Validation section.

#### Notes

- Laravel native rule messages are still resolved by host app translation files.

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.3.0...v1.4.0

## v1.3.0 - 2026-05-26

### v1.3.0

#### Added

- New normalized field descriptor API for FormForge schemas:
  
  - `describeFields()` on `FormInstance`, `FormManager`, `ScopedFormManager`
  
- New centralized field resolution API:
  
  - `resolveField(...)` matching `name`, `field_key`, `key`, `id`
  
- New partial batch validation API:
  
  - `validateFields(...)` for subset-oriented field validation
  - Supports alias identifiers in `onlyFields`
  - Returns errors keyed by canonical field `name`
  - Returns explicit errors for unresolved `onlyFields` identifiers
  

#### Changed

- `validateField(...)` now uses centralized field resolution to avoid divergence in alias matching logic

#### Behavior notes

- Existing APIs remain intact:
  
  - `validate(...)` unchanged (including unknown-field handling)
  - `validateField(...)` signature and response shape unchanged
  
- Partial validation (`validateFields`) is field-oriented:
  
  - Unknown payload keys are ignored
  - No global unknown-fields rejection in this flow
  

#### Tests

- Added coverage for:
  - alias resolution via `name`, `field_key`, `key`, `id`
  - normalized descriptors (`options`, `required`, `lookup_keys`, etc.)
  - partial subset validation (valid/invalid)
  - `onlyFields` alias support
  - unresolved identifier errors
  - non-regression for existing `validate()` / `validateField()` behavior
  

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.2.1...v1.3.0

## v1.2.1 - 2026-05-22

### v1.2.1

#### Fixed

- `SubmissionValidator::validateField()` now resolves fields using aliases, not only `name`.
- Accepted field identifiers are now: `name`, `field_key`, `key`, and `id` (normalized via trim + string cast).
- Validation payload/rules still use the field canonical `name`, preserving existing validation behavior.
- Unknown identifiers still raise `UnknownFieldsException` when no alias matches.

#### Tests

- Added/updated feature tests to cover:
  - `validateField('name', value)` (existing behavior)
  - `validateField('field_key', value)`
  - `validateField('key', value)`
  - `validateField('id', value)`
  - unknown key still throws `UnknownFieldsException`
  

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.2.0...v1.2.1

## v1.2.0 - 2026-05-20

### v1.2.0

#### Added

- Single-field validation capability for FormForge schemas, allowing validation of one input against one question in one form without creating a submission.
  
- New public API methods:
  
  - `FormInstance::validateField(string $field, mixed $value): array`
  - `FormManager::validateField(string $formKey, string $field, mixed $value, ?string $version = null): array`
  - `ScopedFormManager::validateField(string $formKey, string $field, mixed $value, ?string $version = null): array`
  
- New HTTP endpoints (available in both scoped and non-scoped route trees):
  
  - `POST /forms/{key}/validate-field`
  - `POST /forms/{key}/versions/{version}/validate-field`
  
- New validation config option:
  
  - `formforge.validation.field.stop_on_first_failure` (default: `false`)
  

#### Changed

- Resolve endpoint group now also exposes targeted field validation routes, reusing existing endpoint middleware/auth/action routing patterns.
  
- Authorization action map extended with:
  
  - `resolve.validate_field_latest`
  - `resolve.validate_field_version`
  
- Base policy contract extended with:
  
  - `resolve_validate_field_latest(...)`
  - `resolve_validate_field_version(...)`
  

#### Notes

- Field-level validation returns a structured result (`valid`, `errors`, `validated`) instead of persisting data.
- Unknown field names are rejected consistently with existing validation behavior.

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.1.1...v1.2.0

## v1.1.1 - 2026-04-14

## v1.1.1

- Added support for `auto_publish` (and `autoPublish`) in form management `create` and `patch` requests
- `POST /forms` can now immediately publish the created form when `auto_publish` is `true`
- `PATCH /forms/{key}` can now immediately publish the updated form when `auto_publish` is `true`
- Publication now happens as part of the same management flow, returning the published revision in the response

**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.1.0...v1.1.1

## v1.1.0 - 2026-04-13

### v1.1.0

#### Added

- Category name guard via config:
  
  - New key: `formforge.categories.forbidden_names`
    
  - Case-insensitive matching
    
  - Leading/trailing spaces ignored
    
  - Enforced on:
    
    - `POST /api/formforge/v1/categories`
    - `PATCH /api/formforge/v1/categories/{categoryKey}`
    
  - Returns `422` with validation error on `category` when blocked
    
  
- `FormSubmission::meta(string|array $key, mixed $value = null): self`
  
  - Convenience helper to merge and persist submission metadata
  

#### Changed

- Category handling no longer creates implicit default categories during form creation/sync paths
- Added dedicated category creation flow (command-driven) to keep category lifecycle explicit

#### Fixed

- Migration compatibility: shortened FK name for privacy overrides table
- Test fixture compatibility: removed strict dependency on `FormSubmission::meta()` in automation fixture path
- CI changelog updater now has a guaranteed target file (`CHANGELOG.md`) to avoid release job failure

#### Config Migration

```bash
php artisan formforge:install:merge --skip-migrations --no-backup

















```
#### DB Migration

```bash
php artisan migrate

















```
**Full Changelog**: https://github.com/EvanSchleret/FormForge/compare/v1.0.2...v1.1.0
