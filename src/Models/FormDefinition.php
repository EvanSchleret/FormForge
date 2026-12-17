<?php

declare(strict_types=1);

namespace EvanSchleret\FormForge\Models;

use EvanSchleret\FormForge\Support\ModelClassResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class FormDefinition extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'is_workspace' => 'boolean',
        'schema' => 'array',
        'meta' => 'array',
        'is_active' => 'boolean',
        'is_published' => 'boolean',
        'published_at' => 'datetime',
        'version_number' => 'integer',
        'deleted_at' => 'datetime',
    ];

    public function publicVersion(): ?string
    {
        return $this->is_published ? (string) $this->version : $this->live_version;
    }

    public function editorState(): array
    {
        $published = $this->publicVersion();
        $last = $this->is_published ? $this : static::query()
            ->where('key', $this->key)->where('owner_type', $this->owner_type)->where('owner_id', $this->owner_id)
            ->where('is_published', true)->orderByDesc('id')->first();

        return [
            'is_published' => $published !== null,
            'published_version' => $published,
            'published_at' => $last?->published_at?->toIso8601String(),
            'has_draft' => ! $this->is_published,
            'draft_version' => $this->is_published ? null : (string) $this->version,
            'has_unpublished_changes' => $published === null || ! $last || ! $this->matchesContent($last->schema, $last->meta ?? []),
        ];
    }

    public function matchesContent(array $schema, array $meta): bool
    {
        $current = $this->schema;
        unset($current['version'], $current['is_published'], $schema['version'], $schema['is_published']);

        return \EvanSchleret\FormForge\Support\Schema::encode([$current, $this->meta ?? []])
            === \EvanSchleret\FormForge\Support\Schema::encode([$schema, $meta]);
    }

    public function getTable(): string
    {
        return (string) config('formforge.database.forms_table', 'formforge_forms');
    }

    public function scopeForKey(Builder $query, string $key): Builder
    {
        return $query->where('key', $key);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    public function scopeInCategory(Builder $query, string $category): Builder
    {
        return $query->where('category', $category);
    }

    public function categoryModel(): BelongsTo
    {
        return $this->belongsTo(ModelClassResolver::formCategory(), 'form_category_id');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'owner_type', 'owner_id');
    }
}
