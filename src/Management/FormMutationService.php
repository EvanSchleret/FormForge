<?php

declare(strict_types=1);

namespace EvanSchleret\FormForge\Management;

use EvanSchleret\FormForge\Definition\FormBlueprint;
use EvanSchleret\FormForge\Exceptions\FormForgeException;
use EvanSchleret\FormForge\Exceptions\FormNotFoundException;
use EvanSchleret\FormForge\Models\FormCategory;
use EvanSchleret\FormForge\Models\FormDefinition;
use EvanSchleret\FormForge\Ownership\OwnershipManager;
use EvanSchleret\FormForge\Ownership\OwnershipReference;
use EvanSchleret\FormForge\Persistence\FormDefinitionRepository;
use EvanSchleret\FormForge\Support\ModelClassResolver;
use EvanSchleret\FormForge\Support\FormSchemaLayout;
use EvanSchleret\FormForge\Support\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class FormMutationService
{
    public function __construct(
        private readonly FormDefinitionRepository $repository,
        private readonly FormCategoryService $categories,
        private readonly OwnershipManager $ownership,
    ) {
    }

    public function create(array $input, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {
        $title = trim((string) ($input['title'] ?? ''));
        $fields = $input['fields'] ?? (isset($input['pages']) ? [] : [['type' => 'text', 'name' => 'short_text', 'required' => false]]);
        $pages = $input['pages'] ?? [];
        $conditions = $input['conditions'] ?? [];
        $drafts = $input['drafts'] ?? [];
        $categoryModel = array_key_exists('category', $input)
            ? $this->resolveOptionalCategoryModel($input['category'], $owner)
            : null;
        $api = $this->normalizedArray($input['api'] ?? []);
        $meta = $this->normalizedArray($input['meta'] ?? []);
        unset($meta['submission_code_hash']);
        unset($meta['access_code_hash']);
        $settingsLocked = $this->resolveSettingsLocked($input);
        [$meta, $submissionCodeRequired] = $this->resolveSubmissionCodeMeta($input, $meta, null, $settingsLocked);
        [$meta] = $this->resolveAccessCodeMeta($input, $meta, $settingsLocked);
        [$publishAt, $pauseAt, $responseLimit] = $this->resolveLifecycleSettings($input, null, $settingsLocked);
        $meta = $this->sanitizeSettingsMeta($meta, $settingsLocked);
        $key = $this->buildGeneratedKey();
        $versionNumber = 1;
        $formUuid = $key;

        $schema = $this->normalizeSchema(
            key: $key,
            versionNumber: $versionNumber,
            title: $title,
            fields: $fields,
            pages: $pages,
            conditions: $conditions,
            drafts: $drafts,
            category: $categoryModel?->key,
            api: $api,
            publishAt: $publishAt,
            pauseAt: $pauseAt,
            responseLimit: $responseLimit,
            submissionCodeRequired: $submissionCodeRequired,
            settingsLocked: $settingsLocked,
            published: false,
        );

        return DB::transaction(function () use ($key, $schema, $versionNumber, $formUuid, $actor, $meta, $categoryModel, $owner): FormDefinition {
            return $this->createRevision(
                key: $key,
                schema: $schema,
                formUuid: $formUuid,
                versionNumber: $versionNumber,
                published: false,
                actor: $actor,
                meta: $meta,
                category: $categoryModel,
                owner: $owner,
            );
        });
    }

    public function patch(string $key, array $input, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {
        return DB::transaction(function () use ($key, $input, $actor, $owner): FormDefinition {
            return $this->patchLocked($this->lock($key, $owner), $key, $input, $actor, $owner);
        });
    }

    private function patchLocked(FormDefinition $latest, string $key, array $input, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {
        $currentSchema = is_array($latest->schema) ? $latest->schema : [];
        $effectiveOwner = $owner ?? $this->ownership->fromModel($latest);
        $nextVersion = $this->repository->nextVersionNumber($key, true, $effectiveOwner);

        $title = array_key_exists('title', $input)
            ? trim((string) $input['title'])
            : (string) ($currentSchema['title'] ?? '');

        $fields = array_key_exists('fields', $input)
            ? $this->normalizedArray($input['fields'])
            : ($currentSchema['fields'] ?? []);

        $pages = array_key_exists('pages', $input)
            ? $this->normalizedArray($input['pages'])
            : $this->normalizedArray($currentSchema['pages'] ?? []);

        $conditions = array_key_exists('conditions', $input)
            ? $this->normalizedArray($input['conditions'])
            : $this->normalizedArray($currentSchema['conditions'] ?? []);

        $drafts = array_key_exists('drafts', $input)
            ? $this->normalizedArray($input['drafts'])
            : $this->normalizedArray($currentSchema['drafts'] ?? []);

        $categoryModel = array_key_exists('category', $input)
            ? $this->resolveOptionalCategoryModel($input['category'], $effectiveOwner)
            : $this->resolveCurrentCategoryModel($latest, $currentSchema, $effectiveOwner);

        $api = array_key_exists('api', $input)
            ? $this->normalizedArray($input['api'])
            : $this->normalizedArray($currentSchema['api'] ?? []);
        if (isset($input['pages']) && $pages === []) {
            $fields = [];
        } elseif (isset($input['fields']) && ! isset($input['pages']) && $fields !== ($currentSchema['fields'] ?? [])) {
            if ($fields === []) {
                $pages = [];
            } elseif (count($pages) === 1) {
                $pages[0]['fields'] = $fields;
            } elseif (count($pages) > 1) {
                throw new FormForgeException('Send complete pages to update fields in a multi-page form.');
            }
        }

        $currentApi = $this->normalizedArray($currentSchema['api'] ?? []);

        if ($this->settingsLockedFromApi($currentApi)) {
            $formforgeApi = $this->normalizedArray($api['formforge'] ?? []);
            $formforgeApi['settings_locked'] = true;
            $api['formforge'] = $formforgeApi;
        }

        $currentMeta = $this->normalizedArray($latest->meta ?? []);
        $meta = array_key_exists('meta', $input)
            ? $this->normalizedArray($input['meta'])
            : $currentMeta;
        unset($meta['submission_code_hash']);
        unset($meta['access_code_hash']);

        if (is_string($currentMeta['submission_code_hash'] ?? null) && trim((string) $currentMeta['submission_code_hash']) !== '') {
            $meta['submission_code_hash'] = $currentMeta['submission_code_hash'];
        }
        if (is_string($currentMeta['access_code_hash'] ?? null) && trim((string) $currentMeta['access_code_hash']) !== '') {
            $meta['access_code_hash'] = $currentMeta['access_code_hash'];
        }
        $settingsLocked = $this->resolveSettingsLocked($input, $currentSchema);
        [$meta, $submissionCodeRequired] = $this->resolveSubmissionCodeMeta($input, $meta, $currentSchema, $settingsLocked);
        [$meta] = $this->resolveAccessCodeMeta($input, $meta, $settingsLocked);
        [$publishAt, $pauseAt, $responseLimit] = $this->resolveLifecycleSettings($input, $currentSchema, $settingsLocked);
        $meta = $this->sanitizeSettingsMeta($meta, $settingsLocked);

        $schema = $this->normalizeSchema(
            key: $key,
            versionNumber: $nextVersion,
            title: $title,
            fields: $fields,
            pages: $pages,
            conditions: $conditions,
            drafts: $drafts,
            category: $categoryModel?->key,
            api: $api,
            publishAt: $publishAt,
            pauseAt: $pauseAt,
            responseLimit: $responseLimit,
            submissionCodeRequired: $submissionCodeRequired,
            settingsLocked: $settingsLocked,
            published: false,
        );

        return $this->writeDraft($latest, $schema, $meta, $categoryModel, $actor, $effectiveOwner);
    }

    private function writeDraft(FormDefinition $latest, array $schema, array $meta, ?FormCategory $category, ?Model $actor, ?OwnershipReference $owner): FormDefinition
    {
        if ($latest->matchesContent($schema, $meta)) {
            return $latest;
        }

        $reuse = $latest->is_workspace && ! $latest->is_published && ! ModelClassResolver::formSubmission()::query()
            ->where('form_key', $latest->key)->where('form_version', $latest->version)->exists();
        $version = $reuse ? $latest->version_number : $this->repository->nextVersionNumber($latest->key, true, $owner);
        $schema['version'] = (string) $version;
        $schema['is_published'] = false;

        if (! $reuse) {
            return $this->createRevision($latest->key, $schema, (string) $latest->form_uuid, $version, false,
                $actor, $meta, $category, $owner, true, $latest->publicVersion());
        }

        $latest->forceFill([
            'revision_id' => (string) Str::ulid(),
            'title' => $schema['title'],
            'schema' => $schema,
            'schema_hash' => Schema::hash($schema),
            'meta' => $meta,
            'category' => (string) $category?->key,
            'form_category_id' => $category?->getKey(),
            'updated_by_type' => $actor?->getMorphClass(),
            'updated_by_id' => $actor?->getKey(),
        ])->save();

        return $latest->refresh();
    }

    public function restore(string $key, ?string $version, ?Model $actor, ?OwnershipReference $owner): FormDefinition
    {
        return DB::transaction(function () use ($key, $version, $actor, $owner): FormDefinition {
            return $this->restoreLocked($this->lock($key, $owner), $key, $version, $actor, $owner);
        });
    }

    private function restoreLocked(FormDefinition $current, string $key, ?string $version, ?Model $actor, ?OwnershipReference $owner): FormDefinition
    {
        $owner ??= $this->ownership->fromModel($current);
        if ($version === null) {
            $history = $this->repository->byKey($key, false, $owner);
            $source = $history->where('is_published', true)->sortByDesc('id')->first() ?? $history->first();
        } else {
            $source = $this->repository->find($key, $version, owner: $owner);
        }
        if (! $source) {
            throw FormNotFoundException::forKey($key, $version);
        }
        if ($this->resolveSettingsLocked([], $current->schema) && ! $this->resolveSettingsLocked([], $source->schema)) {
            throw new FormForgeException('Cannot restore unlocked settings.');
        }

        return $this->writeDraft($current, $source->schema, $source->meta ?? [],
            $this->resolveCurrentCategoryModel($source, $source->schema, $owner), $actor, $owner);
    }

    public function publish(string $key, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {
        return DB::transaction(function () use ($key, $actor, $owner): FormDefinition {
            return $this->publishLocked($this->lock($key, $owner), $key, $actor, $owner);
        });
    }

    private function publishLocked(FormDefinition $latest, string $key, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {

        if (! $latest->editorState()['has_unpublished_changes']) {
            return $latest;
        }

        $currentSchema = is_array($latest->schema) ? $latest->schema : [];
        $title = trim((string) ($currentSchema['title'] ?? ''));
        $pages = $this->normalizedArray($currentSchema['pages'] ?? []);
        $fields = $currentSchema['fields'] ?? [];
        $settingsLocked = $this->resolveSettingsLocked([], $currentSchema);

        if (! $this->isPublishable($title, $pages, $fields)) {
            throw new FormForgeException('Form cannot be published: title, at least one page, and one field are required.');
        }

        $effectiveOwner = $owner ?? $this->ownership->fromModel($latest);
        $nextVersion = $this->repository->nextVersionNumber($key, true, $effectiveOwner);

        $categoryModel = $this->resolveCurrentCategoryModel($latest, $currentSchema, $effectiveOwner);
        $schema = $this->normalizeSchema(
            key: (string) $latest->key,
            versionNumber: $nextVersion,
            title: $title,
            fields: $fields,
            pages: $pages,
            conditions: $this->normalizedArray($currentSchema['conditions'] ?? []),
            drafts: $this->normalizedArray($currentSchema['drafts'] ?? []),
            category: $categoryModel?->key,
            api: $this->normalizedArray($currentSchema['api'] ?? []),
            publishAt: $currentSchema['publish_at'] ?? null,
            pauseAt: $currentSchema['pause_at'] ?? null,
            responseLimit: $currentSchema['response_limit'] ?? null,
            submissionCodeRequired: (bool) ($currentSchema['submission_code_required'] ?? false),
            settingsLocked: $settingsLocked,
            published: true,
        );

        $meta = $this->sanitizeSettingsMeta($this->normalizedArray($latest->meta ?? []), $settingsLocked);

        return $this->createRevision(
            key: (string) $latest->key,
            schema: $schema,
            formUuid: (string) $latest->form_uuid,
            versionNumber: $nextVersion,
            published: true,
            actor: $actor,
            meta: $meta,
            category: $categoryModel,
            owner: $effectiveOwner,
        );
    }

    public function unpublish(string $key, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {
        return DB::transaction(function () use ($key, $actor, $owner): FormDefinition {
            return $this->unpublishLocked($this->lock($key, $owner), $key, $actor, $owner);
        });
    }

    private function unpublishLocked(FormDefinition $latest, string $key, ?Model $actor = null, ?OwnershipReference $owner = null): FormDefinition
    {

        if ($latest->publicVersion() === null) {
            return $latest;
        }

        $currentSchema = is_array($latest->schema) ? $latest->schema : [];
        $effectiveOwner = $owner ?? $this->ownership->fromModel($latest);
        $nextVersion = $this->repository->nextVersionNumber($key, true, $effectiveOwner);
        $settingsLocked = $this->resolveSettingsLocked([], $currentSchema);

        $categoryModel = $this->resolveCurrentCategoryModel($latest, $currentSchema, $effectiveOwner);
        $schema = $this->normalizeSchema(
            key: (string) $latest->key,
            versionNumber: $nextVersion,
            title: trim((string) ($currentSchema['title'] ?? '')),
            fields: $currentSchema['fields'] ?? [],
            pages: $this->normalizedArray($currentSchema['pages'] ?? []),
            conditions: $this->normalizedArray($currentSchema['conditions'] ?? []),
            drafts: $this->normalizedArray($currentSchema['drafts'] ?? []),
            category: $categoryModel?->key,
            api: $this->normalizedArray($currentSchema['api'] ?? []),
            publishAt: $currentSchema['publish_at'] ?? null,
            pauseAt: $currentSchema['pause_at'] ?? null,
            responseLimit: $currentSchema['response_limit'] ?? null,
            submissionCodeRequired: (bool) ($currentSchema['submission_code_required'] ?? false),
            settingsLocked: $settingsLocked,
            published: false,
        );

        $meta = $this->sanitizeSettingsMeta($this->normalizedArray($latest->meta ?? []), $settingsLocked);

        return $this->createRevision(
            key: (string) $latest->key,
            schema: $schema,
            formUuid: (string) $latest->form_uuid,
            versionNumber: $nextVersion,
            published: false,
            actor: $actor,
            meta: $meta,
            category: $categoryModel,
            owner: $effectiveOwner,
        );
    }

    public function softDelete(string $key, ?Model $actor = null, ?OwnershipReference $owner = null): int
    {
        return DB::transaction(function () use ($key, $actor, $owner): int {
            $this->lock($key, $owner);

            return $this->deleteLocked($key, $actor, $owner);
        });
    }

    private function deleteLocked(string $key, ?Model $actor, ?OwnershipReference $owner): int
    {
        $definitions = $this->repository->byKey($key, false, $owner);

        if ($definitions->isEmpty()) {
            throw FormNotFoundException::forKey($key);
        }

        $updates = [];
        $userType = $actor?->getMorphClass();
        $userId = $actor?->getKey();

        if ($userType !== null) {
            $updates['updated_by_type'] = $userType;
        }

        if ($userId !== null) {
            $updates['updated_by_id'] = (string) $userId;
        }

        if ($updates !== []) {
            $updateQuery = ModelClassResolver::formDefinition()::query()
                ->where('key', $key);
            $this->ownership->applyScope($updateQuery, $owner);
            $updateQuery->where('is_active', true)->update($updates);
        }

        return $this->repository->softDeleteKey($key, $owner);
    }

    public function revisions(string $key, bool $includeDeleted = true, ?OwnershipReference $owner = null): array
    {
        $definitions = $this->repository->byKey($key, $includeDeleted, $owner);

        if ($definitions->isEmpty()) {
            throw FormNotFoundException::forKey($key);
        }

        return $definitions
            ->map(fn (FormDefinition $definition): array => $this->toSummaryArray($definition))
            ->values()
            ->all();
    }

    public function diff(string $key, int $fromVersion, int $toVersion, bool $includeDeleted = true, ?OwnershipReference $owner = null): array
    {
        $from = $this->repository->find($key, (string) $fromVersion, includeDeleted: $includeDeleted, owner: $owner);
        $to = $this->repository->find($key, (string) $toVersion, includeDeleted: $includeDeleted, owner: $owner);

        if (! $from instanceof FormDefinition) {
            throw FormNotFoundException::forKey($key, (string) $fromVersion);
        }

        if (! $to instanceof FormDefinition) {
            throw FormNotFoundException::forKey($key, (string) $toVersion);
        }

        $fromSchema = is_array($from->schema) ? $from->schema : [];
        $toSchema = is_array($to->schema) ? $to->schema : [];

        $fromFlat = $this->flatten($fromSchema);
        $toFlat = $this->flatten($toSchema);

        $added = [];
        $removed = [];
        $changed = [];

        foreach ($toFlat as $path => $value) {
            if (! array_key_exists($path, $fromFlat)) {
                $added[] = ['path' => $path, 'value' => $value];
                continue;
            }

            if ($this->jsonValue($fromFlat[$path]) !== $this->jsonValue($value)) {
                $changed[] = [
                    'path' => $path,
                    'from' => $fromFlat[$path],
                    'to' => $value,
                ];
            }
        }

        foreach ($fromFlat as $path => $value) {
            if (! array_key_exists($path, $toFlat)) {
                $removed[] = ['path' => $path, 'value' => $value];
            }
        }

        return [
            'key' => $key,
            'from_version' => (int) $fromVersion,
            'to_version' => (int) $toVersion,
            'summary' => [
                'added' => count($added),
                'removed' => count($removed),
                'changed' => count($changed),
            ],
            'changes' => [
                'added' => $added,
                'removed' => $removed,
                'changed' => $changed,
            ],
        ];
    }

    public function paginateActive(int $perPage = 15, array $filters = [], ?OwnershipReference $owner = null): LengthAwarePaginator
    {
        $query = $this->queryActive($filters, $owner);

        $paginator = $query->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()
                ->map(fn (FormDefinition $definition): array => $this->toDetailArray($definition))
                ->values(),
        );

        return $paginator;
    }

    public function queryActive(array $filters = [], ?OwnershipReference $owner = null): Builder
    {
        $query = ModelClassResolver::formDefinition()::query()
            ->where('is_active', true)
            ->with('categoryModel')
            ->orderByDesc('updated_at')
            ->orderByDesc('id');
        $this->ownership->applyScope($query, $owner);

        $key = $this->normalizedOptionalString($filters['key'] ?? null);

        if ($key !== null) {
            $query->where(function (Builder $builder) use ($key): void {
                $builder
                    ->where('key', $key)
                    ->orWhere('form_uuid', $key);
            });
        }

        $category = $this->normalizedOptionalString($filters['category'] ?? null);

        if ($category !== null) {
            $query->where(function (Builder $builder) use ($category): void {
                $builder
                    ->where('category', $category)
                    ->orWhereHas('categoryModel', static function (Builder $categoryQuery) use ($category): void {
                        $categoryQuery->where('slug', $category);
                    });
            });
        }

        $published = $this->normalizeOptionalBool($filters['is_published'] ?? null);

        if ($published !== null) {
            $query->where(fn (Builder $query) => self::filterPublication($query, $published));
        }

        return $query;
    }

    public static function filterPublication(Builder $query, bool $published): void
    {
        $query->where('is_published', $published);
        if ($published) {
            $query->orWhereNotNull('live_version');
        } else {
            $query->whereNull('live_version');
        }
    }

    public function toDetailArray(FormDefinition $definition): array
    {
        $schema = is_array($definition->schema) ? $definition->schema : [];
        $meta = is_array($definition->meta) ? $definition->meta : [];
        $categoryModel = $definition->relationLoaded('categoryModel')
            ? $definition->getRelation('categoryModel')
            : $definition->categoryModel()->first();
        $schemaCategory = $this->normalizedOptionalString($schema['category'] ?? null);
        $legacyCategory = $this->normalizedOptionalString($definition->category ?? null);
        $categoryKey = $categoryModel instanceof FormCategory
            ? (string) $categoryModel->key
            : ($schemaCategory ?? $legacyCategory);

        return [
            'key' => (string) $definition->key,
            'form_uuid' => (string) ($definition->form_uuid ?? ''),
            'revision_id' => (string) ($definition->revision_id ?? ''),
            'version' => (string) $definition->version,
            'version_number' => (int) ($definition->version_number ?? 0),
            'title' => (string) ($definition->title ?? ''),
            'category' => $categoryKey,
            'category_item' => $categoryModel instanceof FormCategory ? $this->categories->toArray($categoryModel) : null,
            'is_active' => (bool) $definition->is_active,
            ...$definition->editorState(),
            'schema_hash' => (string) $definition->schema_hash,
            'schema' => $schema,
            'has_submission_code' => is_string($meta['submission_code_hash'] ?? null)
                && trim((string) $meta['submission_code_hash']) !== '',
            'has_access_code' => is_string($meta['access_code_hash'] ?? null)
                && trim((string) $meta['access_code_hash']) !== '',
            'meta' => $this->publicManagementMeta($meta),
            'created_by_type' => $definition->created_by_type,
            'created_by_id' => $definition->created_by_id,
            'updated_by_type' => $definition->updated_by_type,
            'updated_by_id' => $definition->updated_by_id,
            'owner_type' => $definition->owner_type,
            'owner_id' => $definition->owner_id,
            'created_at' => $definition->created_at?->toIso8601String(),
            'updated_at' => $definition->updated_at?->toIso8601String(),
            'deleted_at' => $definition->deleted_at?->toIso8601String(),
        ];
    }

    private function createRevision(
        string $key,
        array $schema,
        string $formUuid,
        int $versionNumber,
        bool $published,
        ?Model $actor,
        array $meta = [],
        ?FormCategory $category = null,
        ?OwnershipReference $owner = null,
        bool $workspace = false,
        ?string $liveVersion = null,
    ): FormDefinition {
        $deactivate = ModelClassResolver::formDefinition()::query()
            ->where('key', $key);
        $this->ownership->applyScope($deactivate, $owner);
        $deactivate->where('is_active', true)->toBase()->update(['is_active' => false, 'is_workspace' => false]);

        $publishedAt = $published ? Carbon::now() : null;

        $definition = ModelClassResolver::formDefinition()::query()->make([
            'key' => $key,
            'form_uuid' => $formUuid,
            'revision_id' => (string) Str::ulid(),
            'version' => (string) $versionNumber,
            'version_number' => $versionNumber,
            'title' => (string) ($schema['title'] ?? ''),
            'category' => (string) ($category?->key ?? ''),
            'form_category_id' => $category?->getKey(),
            'schema' => $schema,
            'meta' => $meta,
            'schema_hash' => Schema::hash($schema),
            'is_active' => true,
            'is_workspace' => $workspace,
            'live_version' => $liveVersion,
            'is_published' => $published,
            'published_at' => $publishedAt,
            'created_by_type' => $actor?->getMorphClass(),
            'created_by_id' => $actor?->getKey(),
            'updated_by_type' => $actor?->getMorphClass(),
            'updated_by_id' => $actor?->getKey(),
        ]);

        $this->ownership->assignToModel($definition, $owner);
        $definition->save();

        return $definition->refresh();
    }

    private function normalizeSchema(
        string $key,
        int $versionNumber,
        string $title,
        mixed $fields,
        mixed $pages,
        mixed $conditions,
        mixed $drafts,
        ?string $category,
        array $api,
        mixed $publishAt,
        mixed $pauseAt,
        mixed $responseLimit,
        bool $submissionCodeRequired,
        bool $settingsLocked,
        bool $published,
    ): array {
        if ($title === '') {
            throw new FormForgeException('Form title cannot be empty.');
        }

        if (! is_array($fields)) {
            throw new FormForgeException('Form fields payload must be an array.');
        }

        if (! is_array($pages)) {
            throw new FormForgeException('Form pages payload must be an array.');
        }

        if (! is_array($conditions)) {
            throw new FormForgeException('Form conditions payload must be an array.');
        }

        if (! is_array($drafts)) {
            throw new FormForgeException('Form drafts payload must be an object.');
        }

        $normalizedFields = $fields;

        if ($pages !== []) {
            $normalizedFields = FormSchemaLayout::flattenFields([
                'pages' => $pages,
            ]);
        }

        $schema = [
            'key' => $key,
            'version' => (string) $versionNumber,
            'schema_version' => FormSchemaLayout::LATEST_SCHEMA_VERSION,
            'title' => $title,
            'fields' => $normalizedFields,
            'is_published' => $published,
        ];

        if ($category !== null) {
            $schema['category'] = $category;
        }

        if ($api !== []) {
            $schema['api'] = $api;
        }

        $normalized = FormBlueprint::fromSchemaArray($schema)->toSchemaArray();
        $normalizedPages = $pages === []
            ? $this->normalizedArray($normalized['pages'] ?? [])
            : $this->applyNormalizedFieldsToPages($pages, $this->normalizedArray($normalized['fields'] ?? []));

        $normalized['pages'] = $normalizedPages;
        $normalized['conditions'] = $conditions;
        $normalized['drafts'] = $drafts;
        $normalized = FormSchemaLayout::normalize($normalized);
        $normalized['is_published'] = $published;

        if ($settingsLocked) {
            $normalized['publish_at'] = null;
            $normalized['pause_at'] = null;
            $normalized['response_limit'] = null;
            $normalized['submission_code_required'] = false;
        } else {
            $normalized['publish_at'] = $this->normalizedDateTime($publishAt);
            $normalized['pause_at'] = $this->normalizedDateTime($pauseAt);
            $normalized['response_limit'] = $this->normalizedResponseLimit($responseLimit);
            $normalized['submission_code_required'] = $submissionCodeRequired;
        }

        return $normalized;
    }

    private function applyNormalizedFieldsToPages(array $pages, array $fields): array
    {
        $byName = [];
        $byFieldKey = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $name = trim((string) ($field['name'] ?? ''));
            $fieldKey = trim((string) ($field['field_key'] ?? ''));

            if ($name !== '') {
                $byName[$name] = $field;
            }

            if ($fieldKey !== '') {
                $byFieldKey[$fieldKey] = $field;
            }
        }

        $resolved = [];

        foreach ($pages as $page) {
            if (! is_array($page)) {
                continue;
            }

            $sourceFields = $this->normalizedArray($page['fields'] ?? []);

            if ($sourceFields === [] && is_array($page['sections'] ?? null)) {
                foreach ($this->normalizedArray($page['sections'] ?? []) as $section) {
                    if (! is_array($section)) {
                        continue;
                    }

                    foreach ($this->normalizedArray($section['fields'] ?? []) as $fieldRaw) {
                        if (is_array($fieldRaw)) {
                            $sourceFields[] = $fieldRaw;
                        }
                    }
                }
            }

            $resolvedFields = [];

            foreach ($sourceFields as $fieldRaw) {
                if (! is_array($fieldRaw)) {
                    continue;
                }

                $name = trim((string) ($fieldRaw['name'] ?? ''));
                $fieldKey = trim((string) ($fieldRaw['field_key'] ?? ''));
                $normalizedField = $byFieldKey[$fieldKey] ?? ($byName[$name] ?? null);

                if (! is_array($normalizedField)) {
                    continue;
                }

                $resolvedFields[] = array_merge($fieldRaw, $normalizedField);
            }

            $page['fields'] = $resolvedFields;
            unset($page['sections']);
            $resolved[] = $page;
        }

        return $resolved;
    }

    private function isPublishable(string $title, array $pages, mixed $fields): bool
    {
        if ($title === '') {
            return false;
        }

        if (! is_array($fields) || $fields === []) {
            return false;
        }

        if ($pages === []) {
            return false;
        }

        $hasFieldInPage = false;

        foreach ($pages as $page) {
            if (! is_array($page)) {
                continue;
            }

            $pageFields = $page['fields'] ?? [];

            if (is_array($pageFields) && $pageFields !== []) {
                $hasFieldInPage = true;
                break;
            }
        }

        return $hasFieldInPage;
    }

    private function buildGeneratedKey(): string
    {
        do {
            $candidate = (string) Str::uuid();
        } while ($this->repository->keyExists($candidate, true));

        return $candidate;
    }

    public function lock(string $key, ?OwnershipReference $owner): FormDefinition
    {
        $latest = $this->repository->lockActive($key, $owner);

        if (! $latest instanceof FormDefinition) {
            throw FormNotFoundException::forKey($key);
        }

        return $latest;
    }

    private function normalizedArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function normalizedDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            $value = (string) $value;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            throw new FormForgeException('Invalid form date value provided.');
        }
    }

    private function normalizedResponseLimit(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return null;
            }
        }

        if (! is_numeric($value)) {
            throw new FormForgeException('Response limit must be numeric.');
        }

        $limit = (int) $value;

        if ($limit <= 0) {
            throw new FormForgeException('Response limit must be greater than zero.');
        }

        return $limit;
    }

    private function resolveLifecycleSettings(array $input, ?array $currentSchema = null, bool $settingsLocked = false): array
    {
        if ($settingsLocked) {
            return [null, null, null];
        }

        $publishAt = array_key_exists('publish_at', $input)
            ? $input['publish_at']
            : ($currentSchema['publish_at'] ?? null);

        $pauseAt = array_key_exists('pause_at', $input)
            ? $input['pause_at']
            : ($currentSchema['pause_at'] ?? null);

        $responseLimit = array_key_exists('response_limit', $input)
            ? $input['response_limit']
            : ($currentSchema['response_limit'] ?? null);

        return [$publishAt, $pauseAt, $responseLimit];
    }

    /**
     * @return array{0: array, 1: bool}
     */
    private function resolveSubmissionCodeMeta(array $input, array $meta, ?array $currentSchema = null, bool $settingsLocked = false): array
    {
        if ($settingsLocked) {
            unset($meta['submission_code_hash']);

            return [$meta, false];
        }

        $requiredOverride = array_key_exists('submission_code_required', $input)
            ? (bool) $input['submission_code_required']
            : null;

        if ($requiredOverride === false) {
            unset($meta['submission_code_hash']);

            return [$meta, false];
        }

        if (array_key_exists('submission_code', $input)) {
            $submissionCode = trim((string) $input['submission_code']);

            if ($submissionCode === '') {
                if ($requiredOverride === true) {
                    throw new FormForgeException('A submission code is required when protection is enabled.');
                }

                unset($meta['submission_code_hash']);

                return [$meta, false];
            }

            $meta['submission_code_hash'] = Hash::make($submissionCode);

            return [$meta, true];
        }

        if ($requiredOverride === true && (! is_string($meta['submission_code_hash'] ?? null) || trim((string) $meta['submission_code_hash']) === '')) {
            throw new FormForgeException('A submission code is required when protection is enabled.');
        }

        $required = (bool) ($currentSchema['submission_code_required'] ?? false);

        if (! $required && is_string($meta['submission_code_hash'] ?? null) && trim((string) $meta['submission_code_hash']) !== '') {
            $required = true;
        }

        return [$meta, $required];
    }

    private function resolveAccessCodeMeta(array $input, array $meta, bool $settingsLocked = false): array
    {
        if ($settingsLocked) {
            unset($meta['access_code_hash']);

            return [$meta];
        }

        $requiredOverride = array_key_exists('access_code_required', $input)
            ? (bool) $input['access_code_required']
            : null;

        if ($requiredOverride === false) {
            unset($meta['access_code_hash']);

            return [$meta];
        }

        if (array_key_exists('access_code', $input)) {
            $accessCode = trim((string) $input['access_code']);

            if ($accessCode === '') {
                if ($requiredOverride === true) {
                    throw new FormForgeException('An access code is required when protection is enabled.');
                }

                unset($meta['access_code_hash']);

                return [$meta];
            }

            $meta['access_code_hash'] = Hash::make($accessCode);

            return [$meta];
        }

        if ($requiredOverride === true && (! is_string($meta['access_code_hash'] ?? null) || trim((string) $meta['access_code_hash']) === '')) {
            throw new FormForgeException('An access code is required when protection is enabled.');
        }

        return [$meta];
    }

    private function sanitizeSettingsMeta(array $meta, bool $settingsLocked): array
    {
        if ($settingsLocked) {
            unset($meta['submission_code_hash']);
            unset($meta['access_code_hash']);
        }

        return $meta;
    }

    private function publicManagementMeta(array $meta): array
    {
        unset($meta['submission_code_hash']);
        unset($meta['access_code_hash']);

        return $meta;
    }

    private function resolveSettingsLocked(array $input, ?array $currentSchema = null): bool
    {
        $inputApi = array_key_exists('api', $input)
            ? $this->normalizedArray($input['api'])
            : [];
        $currentApi = $currentSchema !== null
            ? $this->normalizedArray($currentSchema['api'] ?? [])
            : [];

        return $this->settingsLockedFromApi($inputApi) || $this->settingsLockedFromApi($currentApi);
    }

    private function settingsLockedFromApi(array $api): bool
    {
        $formforge = $this->normalizedArray($api['formforge'] ?? []);

        return ($formforge['settings_locked'] ?? null) === true;
    }

    private function normalizedOptionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function normalizeOptionalBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value !== 0.0;
        }

        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return null;
    }

    private function resolveOptionalCategoryModel(mixed $value, ?OwnershipReference $owner = null): ?FormCategory
    {
        $normalized = $this->normalizedOptionalString($value);

        if ($normalized === null) {
            return null;
        }

        return $this->categories->ensureForForms($normalized, $owner);
    }

    private function resolveCurrentCategoryModel(FormDefinition $definition, array $schema, ?OwnershipReference $owner = null): ?FormCategory
    {
        $loaded = $definition->relationLoaded('categoryModel')
            ? $definition->getRelation('categoryModel')
            : $definition->categoryModel()->first();

        if ($loaded instanceof FormCategory) {
            return $loaded;
        }

        $schemaCategory = $this->normalizedOptionalString($schema['category'] ?? null);

        if ($schemaCategory !== null) {
            return $this->categories->ensureForForms($schemaCategory, $owner);
        }

        $legacyCategory = $this->normalizedOptionalString($definition->category ?? null);

        if ($legacyCategory !== null) {
            return $this->categories->ensureForForms($legacyCategory, $owner);
        }

        return null;
    }

    private function toSummaryArray(FormDefinition $definition): array
    {
        return [
            'revision_id' => (string) ($definition->revision_id ?? ''),
            'version' => (string) $definition->version,
            'version_number' => (int) ($definition->version_number ?? 0),
            'is_workspace' => (bool) $definition->is_workspace,
            'is_active' => (bool) $definition->is_active,
            'is_published' => (bool) $definition->is_published,
            'published_at' => $definition->published_at?->toIso8601String(),
            'deleted_at' => $definition->deleted_at?->toIso8601String(),
            'created_at' => $definition->created_at?->toIso8601String(),
            'updated_at' => $definition->updated_at?->toIso8601String(),
        ];
    }

    private function flatten(mixed $value, string $prefix = ''): array
    {
        if (! is_array($value)) {
            return [$prefix === '' ? '$' : $prefix => $value];
        }

        if ($value === []) {
            return [$prefix === '' ? '$' : $prefix => []];
        }

        $result = [];

        foreach ($value as $key => $entry) {
            $path = $prefix === ''
                ? '$.' . (string) $key
                : $prefix . '.' . (string) $key;

            foreach ($this->flatten($entry, $path) as $entryPath => $entryValue) {
                $result[$entryPath] = $entryValue;
            }
        }

        return $result;
    }

    private function jsonValue(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : 'null';
    }
}
