<p align="center">
  <img src=".github/assets/banner.png" alt="FormForge banner" width="100%" />
</p>

<h1 align="center">FormForge</h1>

<p align="center">
  Deterministic dynamic forms for Laravel.
</p>

> [!IMPORTANT]
> This README is intentionally lightweight.
> For complete, chaptered documentation, go to:
> [formforge.schleret.ch](https://formforge.schleret.ch)

<p align="center">
  <a href="https://packagist.org/packages/evanschleret/formforge"><img src="https://img.shields.io/packagist/v/evanschleret/formforge?label=packagist" alt="Packagist Version" /></a>
  <a href="https://packagist.org/packages/evanschleret/formforge"><img src="https://img.shields.io/packagist/dt/evanschleret/formforge" alt="Packagist Downloads" /></a>
  <a href="https://packagist.org/packages/evanschleret/formforge"><img src="https://img.shields.io/packagist/l/evanschleret/formforge" alt="License" /></a>
  <img src="https://img.shields.io/badge/PHP-%3E%3D8.2-777BB4" alt="PHP >= 8.2" />
  <img src="https://img.shields.io/badge/Laravel-12.x%20%7C%2013.x-FF2D20" alt="Laravel 12.x | 13.x" />
</p>

## What FormForge Is

FormForge is a backend form engine for Laravel (non-UI):

- deterministic form schema
- editable working drafts and immutable published snapshots
- strict server-side validation
- built-in HTTP API
- question-level response statistics
- scoped routes and owner-aware authorization
- submission exports (CSV/JSONL)
- GDPR retention/anonymization tools

## Install

```bash
composer require evanschleret/formforge
php artisan formforge:install
php artisan migrate
```

## Quick Start (Code-First)

```php
<?php

declare(strict_types=1);

use EvanSchleret\FormForge\Facades\Form;

Form::define('contact')
    ->title('Contact')
    ->version('1')
    ->text('name')->required()
    ->email('email')->required()
    ->textarea('message')->required();

Form::sync();

$submission = Form::get('contact')->submit([
    'name' => 'Ada',
    'email' => 'ada@example.com',
    'message' => 'Hello',
]);
```

## HTTP API (Optional)

Enable and configure endpoints in `config/formforge.php`, then use routes under:

- `/api/formforge/v1`

Main endpoint groups:

- schema
- submission
- upload
- resolve
- draft
- management

For scoped tenant/context URLs, use `formforge.http.scoped_routes`.

Management endpoints require an authenticated user and the `formforge.manage` Gate ability by default. Define that ability in the host application or configure per-action abilities under `formforge.http.management.abilities`.

## Common Commands

```bash
php artisan formforge:list
php artisan formforge:describe contact
php artisan formforge:http:routes
php artisan formforge:http:options
php artisan formforge:sync
```

## Full Documentation

Use the full docs for setup patterns, scoped routes, policies, automation resolvers, exports, and GDPR:

- [https://formforge.schleret.ch](https://formforge.schleret.ch)

## License

MIT

## Editing managed definitions in 3.0

Read the [3.0 migration guide](https://formforge.schleret.ch/docs/getting-started/migration-v3) before deploying the Laravel and Nuxt packages.

Upgrade the server and editor together. Run `php artisan migrate` before accepting writes, refresh cached routes and allow `If-Match` and `Idempotency-Key` in the application's HTTP and CORS configuration. The package loads its migrations automatically. If you maintain published migrations, include `2026_12_17_000019_add_workspace_to_formforge_forms.php` once. It adds `is_workspace` (false) and `live_version` (nullable) to the configured definitions table. No existing rows, schema hashes, UUIDs, response links or keys are rewritten. A previously inactive publication stays inactive. Review ambiguous legacy drafts with administrators before explicitly republishing. Rolling back the columns loses the live pointer on working copies. Keep a database backup before a downgrade.

### HTTP lifecycle

Paths below are relative to the configured API prefix and scope. For management calls keep the application's usual authentication and owner context. All write responses carry the resulting definition in `data`. For an exact management lookup use `GET /forms?key={key}` and read `data.data[0]`. The filter accepts the form UUID too. Use the returned key for writes.

| Request | Effect |
| --- | --- |
| POST /forms | Creates a private initial snapshot. A nonblank title is required. Omit both fields and pages for the starter question, or send an explicit empty array for a blank draft. |
| PATCH /forms/{key} | Saves only supplied properties. The first change after a snapshot opens a workspace. Subsequent edits reuse it until publication, unpublication or a linked response requires a new snapshot. |
| GET /forms/{key}/published | Reads the management representation of the live snapshot with the revisions permission. Returns 404 when unpublished. |
| POST /forms/{key}/publish | Validates a title, page and field, freezes work and creates an immutable public snapshot. A current publication is a no-op. |
| POST /forms/{key}/unpublish | Withdraws public access and keeps the latest work. |
| PATCH /forms/{key} with `{"discard_changes":true}` | Copies the last publication into the draft, or the first snapshot before any publication. |
| PATCH /forms/{key} with `{"restore_version":"2"}` | Copies an existing version including its settings into the draft. Does not activate a publication. Send either restore or discard alone. |
| GET /forms/{key}/revisions and /forms/{key}/diff/{from}/{to} | Lists snapshots and the mutable workspace, or compares two versions. The workspace is marked by `is_workspace`. Its content may still change. |

The public schema, versions, access challenges, validation, uploads, respondent drafts and submissions use only the current public version for managed forms. An unpublished form or a different explicit version returns 404, including test submissions. Code-defined runtime forms keep their existing resolution rules. Scheduling, response limits and access codes apply from the published definition. A published form may still be closed to submissions. Historical submissions retain their original `form_key` and `form_version`. The respondent's `/drafts` resource remains separate. The PHP repository's `latestActive()` resolves working state. Use its `publicVersion()` and scoped `find()` for the published snapshot.

### Management fields

- `key` and `form_uuid` identify the form. `version` (string) and `version_number` identify the returned definition. Numbers include creation and lifecycle snapshots, so the first publication can be version 2.
- `is_published` reports whether a public version exists. `published_version` is its string identifier or null. `published_at` is the last publication date, retained after withdrawal. `schema.is_published` describes the returned schema itself.
- `has_draft` and `draft_version` indicate a private working copy. `has_unpublished_changes` is true without a publication or when content differs from it. A discarded draft can match the published version exactly.
- `updated_at`, `updated_by_type` and `updated_by_id` describe the last write when an actor is available. Keep these fields subject to your resource policy. Permissions remain enforced by configured policies. There is no implicit capability grant.
- `revision_id` is an opaque concurrency token. It rotates on each effective workspace write. Never use a version number as the token. Custom management resources should include the token and merge `$definition->editorState()`.

### Conditional writes and partial updates

Send the working resource's latest token for PATCH, publish and unpublish. Use a fresh idempotency key for each operation. Repeat the exact request including its original headers after transport failure. Replay is checked before the token and returns `meta.replayed=true`. Keys are bound to the request path, owner, actor, payload and precondition. Do not reuse keys across upgrades. Idempotency responses include definition data, so apply your retention policy to expired entries.

```http
PATCH /api/formforge/v1/forms/example
If-Match: "01WORKINGREVISION"
Idempotency-Key: 8b548cce-2089-49f8-bbf3-4d98d177022d
Content-Type: application/json

{"title":"Registration","category":null}
```

Missing preconditions on tokenized definitions return 428 (`revision_required`). A stale token or mismatched replay returns 409 (`form_conflict`). Preserve local input, fetch the working definition, compare and explicitly reconcile. Never retry old content automatically with a new token. Validation failures return 422. The write, optional explicit `auto_publish` and replay record share one transaction. Leave `auto_publish` off for autosave.

Omitted properties remain unchanged. Use null to clear category, opening or closing time, response limit or supported codes. Blank strings follow Laravel's empty-string conversion and a blank title fails validation. Supply whole `api`, `meta` and `drafts` objects when changing them. Reserved hashes stay private and locked settings remain locked. Collections replace in order. Pages take precedence over flat fields, including `pages: []`. A fields-only edit preserves a single page’s identity and title. For multiple pages send the full pages array. An ambiguous non-empty fields replacement now returns 422. An explicit empty fields list clears the flat layout. Clear dependent conditions together with removed targets. Structural validation remains active even for unpublished work.


### Concurrent submissions and removal

Use the current working `If-Match` on DELETE to prevent removal after another editor's change. Legacy requests without this header still delete unconditionally, including responses by default. Use `?delete_responses=false` to retain them. Database rollback preserves attachment files. Storage deletion runs after commit and cannot be rolled back with SQL.

Managed HTTP submissions check the live version and response limit again inside the write transaction. Reload the public schema if availability changed. A PHP submission referencing a modified workspace fails with `FormConflictException`. A successful submission freezes that version, so later edits allocate a new workspace. Keep the definition, submission and idempotency models on the same transactional database connection.
