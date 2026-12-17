<?php

declare(strict_types=1);

use EvanSchleret\FormForge\Facades\Form;
use EvanSchleret\FormForge\Http\Authorization\FormForgeAuthorizationContext;
use EvanSchleret\FormForge\Management\FormMutationService;
use EvanSchleret\FormForge\Models\FormCategory;
use EvanSchleret\FormForge\Ownership\NullOwnershipResolver;
use EvanSchleret\FormForge\Tests\Fixtures\Controllers\CustomFormManagementController;
use EvanSchleret\FormForge\Tests\Fixtures\FormForgeOwnershipResolver;
use EvanSchleret\FormForge\Tests\Fixtures\MarkSubmissionMiddleware;
use EvanSchleret\FormForge\Tests\Fixtures\MutateRouteKeyMiddleware;
use EvanSchleret\FormForge\Tests\Fixtures\Policies\UserScopedFormForgePolicy;
use EvanSchleret\FormForge\Tests\Fixtures\User;
use EvanSchleret\FormForge\Tests\Fixtures\UserSummaryResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('formforge.http.management.auth', 'public');
    config()->set('formforge.http.management.ability', null);
});

it('exposes schema endpoints over HTTP', function (): void {
    $key = 'schema_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->title('Schema')
        ->version('1')
        ->text('name')->required();

    Form::define($key)
        ->title('Schema')
        ->version('2')
        ->text('name')->required()
        ->text('email')->required()->rules('email');

    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertOk()
        ->assertJsonPath('data.key', $key)
        ->assertJsonPath('data.version', '2');

    $this->getJson("/api/formforge/v1/forms/{$key}/versions")
        ->assertOk()
        ->assertJsonPath('data.key', $key)
        ->assertJsonPath('data.versions.0', '1')
        ->assertJsonPath('data.versions.1', '2');

    $this->getJson("/api/formforge/v1/forms/{$key}/versions/1")
        ->assertOk()
        ->assertJsonPath('data.key', $key)
        ->assertJsonPath('data.version', '1');
});

it('accepts form submissions over HTTP', function (): void {
    $key = 'submit_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Evan',
    ])
        ->assertCreated()
        ->assertJsonPath('data.form_key', $key)
        ->assertJsonPath('data.form_version', '1')
        ->assertJsonPath('data.payload.name', 'Evan');

    $this->assertDatabaseHas('formforge_submissions', [
        'form_key' => $key,
        'form_version' => '1',
    ]);
});

it('accepts managed single and multiple file fields over HTTP', function (): void {
    Storage::fake('local');
    config()->set('formforge.uploads.mode', 'managed');
    config()->set('formforge.uploads.disk', 'local');

    $key = 'multipart_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required()
        ->file('documents')->multiple()->required()
        ->file('attachment')->required();

    foreach ([1, 2] as $count) {
        $files = [];
        for ($index = 0; $index < $count; $index++) {
            $files[] = UploadedFile::fake()->create("document{$index}.txt", 1, 'text/plain');
        }

        $response = $this->post("/api/formforge/v1/forms/{$key}/submit", [
            'payload' => ['name' => 'Evan'],
            'documents' => $files,
            'attachment' => UploadedFile::fake()->create('attachment.txt', 1, 'text/plain'),
        ])->assertCreated()
            ->assertJsonPath('data.payload.name', 'Evan')
            ->assertJsonCount($count, 'data.payload.documents');

        expect($response->json('data.payload.attachment'))->toBeArray()
            ->and($response->json('data.payload.attachment.path'))->toBeString();
    }
});

it('accepts field_key indexed submissions over HTTP', function (): void {
    $key = 'submit_http_field_key_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required()
        ->text('email')->required()->rules('email');

    $schema = Form::get($key, '1')->toArray();
    $nameField = collect($schema['fields'])->firstWhere('name', 'name');
    $emailField = collect($schema['fields'])->firstWhere('name', 'email');
    $nameFieldKey = (string) ($nameField['field_key'] ?? '');
    $emailFieldKey = (string) ($emailField['field_key'] ?? '');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'payload' => [
            $nameFieldKey => 'Evan',
            $emailFieldKey => 'evan@example.com',
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.payload.name', 'Evan')
        ->assertJsonPath('data.payload.email', 'evan@example.com');
});

it('rejects submission when endpoint auth is required and request is unauthenticated', function (): void {
    config()->set('formforge.http.submission.auth', 'required');

    $key = 'submit_auth_required_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Evan',
    ])->assertUnauthorized();
});

it('supports optional submission auth for guests and authenticated users', function (): void {
    config()->set('formforge.http.submission.auth', 'optional');

    $key = 'submit_auth_optional_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $guestResponse = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Guest',
    ]);

    $guestResponse
        ->assertCreated()
        ->assertJsonPath('data.submitted_by_type', null)
        ->assertJsonPath('data.submitted_by_id', null);

    $user = User::query()->create([
        'name' => 'Evan',
    ]);

    $authResponse = $this->actingAs($user)->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Member',
    ]);

    $authResponse->assertCreated();

    expect((string) $authResponse->json('data.submitted_by_type'))->toBe($user->getMorphClass());
    expect((string) $authResponse->json('data.submitted_by_id'))->toBe((string) $user->getKey());
});

it('supports configurable submitter resource serialization for submissions', function (): void {
    config()->set('formforge.http.submission.auth', 'optional');
    config()->set('formforge.http.resources.submitter', UserSummaryResource::class);

    $key = 'submitter_resource_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $user = User::query()->create([
        'name' => 'Evan',
    ]);

    $submit = $this->actingAs($user)->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Member',
    ]);

    $submit
        ->assertCreated()
        ->assertJsonPath('data.submitted_by.id', $user->getKey())
        ->assertJsonPath('data.submitted_by.name', 'Evan');

    $this->getJson("/api/formforge/v1/forms/{$key}/responses")
        ->assertOk()
        ->assertJsonPath('data.data.0.submitted_by.id', $user->getKey())
        ->assertJsonPath('data.data.0.submitted_by.name', 'Evan');
});

it('enriches file metadata with urls when enabled', function (): void {
    config()->set('formforge.uploads.mode', 'direct');
    config()->set('formforge.http.resources.file_urls.enabled', true);
    config()->set('formforge.http.resources.file_urls.temporary', true);
    config()->set('formforge.http.resources.file_urls.ttl_seconds', 600);
    config()->set('formforge.uploads.disk', 'local');

    Storage::disk('local')->put('formforge-tests/incoming/identity.pdf', 'content');
    Storage::disk('local')->buildTemporaryUrlsUsing(
        static fn (string $path, \DateTimeInterface $expiration): string => 'https://signed.example.test/' . ltrim($path, '/') . '?expires=' . $expiration->getTimestamp(),
    );

    $key = 'signed_urls_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->file('identity_document')->required()->storageDisk('local');

    $response = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'identity_document' => [
            'disk' => 'local',
            'path' => 'formforge-tests/incoming/identity.pdf',
        ],
    ])->assertCreated();

    $payloadUrl = (string) $response->json('data.payload.identity_document.url');
    $fileUrl = (string) $response->json('data.files.0.url');

    expect($payloadUrl)->not->toBe('');
    expect($payloadUrl)->toContain('formforge-tests/incoming/identity.pdf');
    expect($fileUrl)->toBe($payloadUrl);
});

it('allows per-form submission auth override to public', function (): void {
    config()->set('formforge.http.submission.auth', 'required');

    $key = 'submit_form_public_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->api([
            'submission' => [
                'auth' => 'public',
            ],
        ])
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Evan',
    ])->assertCreated();
});

it('allows per-form submission auth override to required', function (): void {
    config()->set('formforge.http.submission.auth', 'public');

    $key = 'submit_form_required_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->api([
            'submission' => [
                'auth' => 'required',
            ],
        ])
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Evan',
    ])->assertUnauthorized();
});

it('runs per-form dynamic middleware for submissions', function (): void {
    app('router')->aliasMiddleware('formforge.test.header', MarkSubmissionMiddleware::class);

    $key = 'submit_form_middleware_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->api([
            'submission' => [
                'middleware' => ['formforge.test.header'],
            ],
        ])
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Evan',
    ])
        ->assertCreated()
        ->assertHeader('X-FormForge-Test', '1');
});

it('registers HTTP helper commands', function (): void {
    $key = 'http_cmd_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->artisan('formforge:http:options')
        ->assertExitCode(0);

    $this->artisan('formforge:http:routes')
        ->assertExitCode(0);

    $this->artisan("formforge:http:resolve {$key} --endpoint=submission")
        ->expectsOutputToContain("Form: {$key}@1")
        ->assertExitCode(0);
});

it('allows overriding package HTTP controllers via configuration', function (): void {
    config()->set('formforge.http.controllers.management', CustomFormManagementController::class);
    $this->app['router']->setRoutes(new RouteCollection());
    require dirname(__DIR__, 2) . '/routes/formforge.php';

    $this->getJson('/api/formforge/v1/forms')
        ->assertOk()
        ->assertJsonPath('meta.custom_controller', true);
});

it('allows disabling specific package HTTP endpoint groups', function (): void {
    config()->set('formforge.http.endpoints.management', false);
    $this->app['router']->setRoutes(new RouteCollection());
    require dirname(__DIR__, 2) . '/routes/formforge.php';

    $key = 'schema_only_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertOk()
        ->assertJsonPath('data.key', $key);

    $this->getJson('/api/formforge/v1/forms')
        ->assertNotFound();
});

it('supports scoped management routes with policy authorization', function (): void {
    config()->set('formforge.http.endpoints.management', false);
    config()->set('formforge.ownership.enabled', false);
    config()->set('formforge.http.scoped_routes', [[
        'name' => 'user',
        'prefix' => 'users/{user}',
        'owner' => [
            'route_param' => 'user',
            'model' => User::class,
        ],
        'authorization' => [
            'mode' => 'policy',
            'policy' => UserScopedFormForgePolicy::class,
        ],
        'endpoints' => [
            'management' => true,
            'schema' => false,
            'submission' => false,
            'upload' => false,
            'resolve' => false,
            'draft' => false,
        ],
    ]]);

    $this->app['router']->setRoutes(new RouteCollection());
    require dirname(__DIR__, 2) . '/routes/formforge.php';

    $owner = User::query()->create(['name' => 'Owner']);
    $other = User::query()->create(['name' => 'Other']);

    $create = $this->actingAs($owner)->postJson("/api/formforge/v1/users/{$owner->getKey()}/forms", [
        'title' => 'Scoped Form',
        'fields' => [
            ['type' => 'text', 'name' => 'name'],
        ],
    ]);

    $create
        ->assertCreated()
        ->assertJsonPath('data.owner_type', $owner->getMorphClass())
        ->assertJsonPath('data.owner_id', (string) $owner->getKey());

    $this->actingAs($owner)->getJson("/api/formforge/v1/users/{$owner->getKey()}/forms")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->actingAs($other)->getJson("/api/formforge/v1/users/{$owner->getKey()}/forms")
        ->assertForbidden();

    $this->getJson('/api/formforge/v1/forms')
        ->assertNotFound();
});

it('supports scoped management routes with gate authorization', function (): void {
    config()->set('formforge.http.endpoints.management', false);
    config()->set('formforge.ownership.enabled', false);
    config()->set('formforge.http.scoped_routes', [[
        'name' => 'user',
        'prefix' => 'users/{user}',
        'owner' => [
            'route_param' => 'user',
            'model' => User::class,
        ],
        'authorization' => [
            'mode' => 'gate',
            'abilities' => [
                'management.index' => 'formforge.scoped.index',
                'management.create' => 'formforge.scoped.create',
            ],
        ],
        'endpoints' => [
            'management' => true,
            'schema' => false,
            'submission' => false,
            'upload' => false,
            'resolve' => false,
            'draft' => false,
        ],
    ]]);

    Gate::define('formforge.scoped.index', static function (?User $user, FormForgeAuthorizationContext $context): bool {
        $owner = $context->ownerModel();

        if (! $user instanceof User || ! $owner instanceof User) {
            return false;
        }

        return (int) $user->getKey() === (int) $owner->getKey();
    });

    Gate::define('formforge.scoped.create', static function (?User $user, FormForgeAuthorizationContext $context): bool {
        $owner = $context->ownerModel();

        if (! $user instanceof User || ! $owner instanceof User) {
            return false;
        }

        return (int) $user->getKey() === (int) $owner->getKey();
    });

    $this->app['router']->setRoutes(new RouteCollection());
    require dirname(__DIR__, 2) . '/routes/formforge.php';

    $owner = User::query()->create(['name' => 'Owner']);
    $other = User::query()->create(['name' => 'Other']);

    $this->actingAs($owner)->postJson("/api/formforge/v1/users/{$owner->getKey()}/forms", [
        'title' => 'Scoped Gate Form',
        'fields' => [
            ['type' => 'text', 'name' => 'name'],
        ],
    ])->assertCreated();

    $this->actingAs($owner)->getJson("/api/formforge/v1/users/{$owner->getKey()}/forms")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->actingAs($other)->getJson("/api/formforge/v1/users/{$owner->getKey()}/forms")
        ->assertForbidden();
});

it('uses original route form key when middleware mutates key parameter', function (): void {
    app('router')->aliasMiddleware('formforge.test.mutate.key', MutateRouteKeyMiddleware::class);

    config()->set('formforge.http.endpoints.schema', false);
    config()->set('formforge.http.scoped_routes', [[
        'name' => 'user',
        'prefix' => 'users/{user}',
        'middleware' => ['formforge.test.mutate.key'],
        'owner' => [
            'route_param' => 'user',
            'model' => User::class,
        ],
        'authorization' => [
            'mode' => 'none',
        ],
        'endpoints' => [
            'schema' => true,
            'management' => false,
            'submission' => false,
            'upload' => false,
            'resolve' => false,
            'draft' => false,
        ],
    ]]);

    $this->app['router']->setRoutes(new RouteCollection());
    require dirname(__DIR__, 2) . '/routes/formforge.php';

    $user = User::query()->create(['name' => 'Owner']);
    $key = 'scoped_schema_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->getJson("/api/formforge/v1/users/{$user->getKey()}/forms/{$key}")
        ->assertOk()
        ->assertJsonPath('data.key', $key);
});

it('fails closed on management endpoints when ownership is enabled and unresolved', function (): void {
    config()->set('formforge.ownership.enabled', true);
    config()->set('formforge.ownership.required', false);
    config()->set('formforge.ownership.endpoints', ['management']);
    config()->set('formforge.ownership.resolver', NullOwnershipResolver::class);

    $this->getJson('/api/formforge/v1/forms')
        ->assertForbidden();
});

it('allows unresolved ownership on management when fail-closed endpoints are disabled', function (): void {
    config()->set('formforge.ownership.enabled', true);
    config()->set('formforge.ownership.required', false);
    config()->set('formforge.ownership.endpoints', ['management']);
    config()->set('formforge.ownership.fail_closed_endpoints', []);
    config()->set('formforge.ownership.resolver', NullOwnershipResolver::class);

    $this->getJson('/api/formforge/v1/forms')
        ->assertOk();
});

it('blocks live submission for unpublished forms and allows test submissions', function (): void {
    $key = 'unpublished_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->unpublished()
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Live',
    ])->assertStatus(422);

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        '_formforge_test' => true,
        'name' => 'Debug',
    ])
        ->assertCreated()
        ->assertJsonPath('data.is_test', true)
        ->assertJsonPath('data.meta.mode', 'test');
});

it('blocks live submission outside the configured availability window', function (): void {
    config()->set('formforge.http.submission.require_published', false);

    $futureCreate = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Future',
        'publish_at' => Carbon::now()->addDay()->toIso8601String(),
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
        'pages' => [],
        'conditions' => [],
    ])->assertCreated();

    $futureKey = (string) $futureCreate->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$futureKey}/submit", [
        'name' => 'Future',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('form');

    $pausedCreate = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Paused',
        'publish_at' => Carbon::now()->subDay()->toIso8601String(),
        'pause_at' => Carbon::now()->subMinute()->toIso8601String(),
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
        'pages' => [],
        'conditions' => [],
    ])->assertCreated();

    $pausedKey = (string) $pausedCreate->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$pausedKey}/submit", [
        'name' => 'Paused',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('form');
});

it('requires the submission code and closes after the response limit', function (): void {
    config()->set('formforge.http.submission.require_published', false);

    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Protected',
        'submission_code' => 'open-sesame',
        'response_limit' => 1,
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
        'pages' => [],
        'conditions' => [],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Denied',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('form');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Denied',
        'meta' => [
            'submission_code' => 'wrong-code',
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors('form');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Allowed',
        'meta' => [
            'submission_code' => 'open-sesame',
        ],
    ])->assertCreated()
        ->assertJsonPath('data.meta.submission_code_present', true);

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Closed',
        'meta' => [
            'submission_code' => 'open-sesame',
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors('form');
});

it('requires a successful access challenge before returning the form schema or public operations', function (): void {
    config()->set('formforge.http.submission.require_published', false);
    config()->set('formforge.http.upload.auth', 'public');
    config()->set('formforge.uploads.mode', 'staged');
    config()->set('formforge.uploads.disk', 'local');
    config()->set('formforge.uploads.temporary_disk', 'local');
    Storage::fake('local');

    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Access protected',
        'access_code' => 'before-schema-pin',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
            ['type' => 'file', 'name' => 'attachment', 'storage' => ['disk' => 'local', 'directory' => 'formforge-tests']],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.has_access_code', true)
        ->assertJsonMissingPath('data.meta.access_code_hash');

    $key = (string) $create->json('data.key');
    config()->set('formforge.http.management.auth', 'required');
    $definitionHash = app(\EvanSchleret\FormForge\Persistence\FormDefinitionRepository::class)
        ->latestActive($key)?->meta['access_code_hash'] ?? null;

    expect($definitionHash)->toBeString()->not->toBe('before-schema-pin');
    expect($create->getContent())->not->toContain('before-schema-pin')->not->toContain((string) $definitionHash);

    $this->getJson("/api/formforge/v1/forms/{$key}/access")
        ->assertOk()
        ->assertExactJson(['data' => ['required' => true]])
        ->assertDontSee('fields');

    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertUnauthorized()
        ->assertJsonPath('code', 'access_required')
        ->assertJsonMissingPath('data.fields');

    $challenge = $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")
        ->assertCreated()
        ->assertJsonMissingPath('data.schema')
        ->assertJsonMissingPath('data.fields');
    $challengeId = (string) $challenge->json('data.challenge_id');

    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$challengeId}/verify", [
        'code' => 'wrong-pin',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'invalid_code')
        ->assertJsonPath('attempts_remaining', 4);

    $authorization = $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$challengeId}/verify", [
        'code' => 'before-schema-pin',
    ])->assertOk()
        ->assertJsonMissingPath('data.code')
        ->assertJsonMissingPath('data.schema');

    $accessToken = (string) $authorization->json('data.access_token');
    expect($accessToken)->not->toBe('before-schema-pin');
    expect($authorization->getContent())->not->toContain('before-schema-pin')->not->toContain((string) $definitionHash);

    $this->getJson("/api/formforge/v1/forms/{$key}", ['X-FormForge-Access-Token' => $accessToken])
        ->assertOk()
        ->assertJsonPath('data.fields.0.name', 'name')
        ->assertJsonMissingPath('data.has_access_code')
        ->assertDontSee((string) $definitionHash);

    $this->getJson("/api/formforge/v1/forms/{$key}/versions", ['X-FormForge-Access-Token' => $accessToken])->assertOk();
    $this->postJson("/api/formforge/v1/forms/{$key}/resolve", [], ['X-FormForge-Access-Token' => $accessToken])->assertOk();
    $this->postJson("/api/formforge/v1/forms/{$key}/validate-field", [
        'field' => 'name',
        'value' => 'Allowed',
    ], ['X-FormForge-Access-Token' => $accessToken])->assertOk();
    $this->post("/api/formforge/v1/forms/{$key}/uploads/stage", [
        'field' => 'attachment',
        'file' => UploadedFile::fake()->create('attachment.pdf', 64, 'application/pdf'),
    ], ['X-FormForge-Access-Token' => $accessToken])->assertCreated();
    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Allowed',
    ], ['X-FormForge-Access-Token' => $accessToken])->assertCreated();

    $this->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Draft'],
    ], ['X-FormForge-Access-Token' => $accessToken])->assertUnauthorized();

    $this->patchJson("/api/formforge/v1/forms/{$key}", [
        'title' => 'Cannot manage with access token',
    ], ['X-FormForge-Access-Token' => $accessToken])->assertUnauthorized();

    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$challengeId}/verify", [
        'code' => 'before-schema-pin',
    ])->assertStatus(410)
        ->assertJsonPath('code', 'challenge_expired');
});

it('expires access challenges and invalidates them after the configured failed attempt limit', function (): void {
    config()->set('formforge.access_challenge.challenge_ttl_seconds', 2);
    config()->set('formforge.access_challenge.authorization_ttl_seconds', 2);
    config()->set('formforge.access_challenge.max_attempts', 2);

    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Short challenge',
        'access_code' => 'short-pin',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertCreated();
    $key = (string) $create->json('data.key');

    $limitedChallenge = $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")->assertCreated();
    $limitedId = (string) $limitedChallenge->json('data.challenge_id');

    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$limitedId}/verify", ['code' => 'wrong'])
        ->assertStatus(422)
        ->assertJsonPath('attempts_remaining', 1);
    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$limitedId}/verify", ['code' => 'wrong'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'attempts_exceeded');

    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$limitedId}/verify", ['code' => 'short-pin'])
        ->assertStatus(410)
        ->assertJsonPath('code', 'challenge_expired');

    $expiringChallenge = $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")->assertCreated();
    $expiringId = (string) $expiringChallenge->json('data.challenge_id');
    Carbon::setTestNow(Carbon::now()->addSeconds(3));

    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$expiringId}/verify", ['code' => 'short-pin'])
        ->assertStatus(410)
        ->assertJsonPath('code', 'challenge_expired');

    $authorizationChallenge = $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")->assertCreated();
    $authorizationId = (string) $authorizationChallenge->json('data.challenge_id');
    $authorization = $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges/{$authorizationId}/verify", ['code' => 'short-pin'])->assertOk();
    $accessToken = (string) $authorization->json('data.access_token');
    Carbon::setTestNow(Carbon::now()->addSeconds(3));

    $this->getJson("/api/formforge/v1/forms/{$key}", ['X-FormForge-Access-Token' => $accessToken])
        ->assertForbidden()
        ->assertJsonPath('code', 'access_invalid')
        ->assertJsonMissingPath('data.fields');

    Carbon::setTestNow();
});

it('rate limits access challenge requests over HTTP', function (): void {
    config()->set('formforge.http.access.middleware', ['throttle:2,1']);
    config()->set('formforge.http.management.middleware', []);

    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Rate limited access challenge',
        'access_code' => 'rate-limit-pin',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertCreated();
    $key = (string) $create->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")->assertCreated();
    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")->assertCreated();
    $this->postJson("/api/formforge/v1/forms/{$key}/access-challenges")
        ->assertStatus(429);
});

it('binds access challenges and authorizations to their form and scoped route', function (): void {
    $first = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'First protected form',
        'access_code' => 'shared-pin',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertCreated();
    $second = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Second protected form',
        'access_code' => 'shared-pin',
        'fields' => [['type' => 'text', 'name' => 'email']],
    ])->assertCreated();
    $firstKey = (string) $first->json('data.key');
    $secondKey = (string) $second->json('data.key');

    $challenge = $this->postJson("/api/formforge/v1/forms/{$firstKey}/access-challenges")->assertCreated();
    $challengeId = (string) $challenge->json('data.challenge_id');
    $this->postJson("/api/formforge/v1/forms/{$secondKey}/access-challenges/{$challengeId}/verify", ['code' => 'shared-pin'])
        ->assertNotFound();

    $authorization = $this->postJson("/api/formforge/v1/forms/{$firstKey}/access-challenges/{$challengeId}/verify", ['code' => 'shared-pin'])->assertOk();
    $accessToken = (string) $authorization->json('data.access_token');
    $this->getJson("/api/formforge/v1/forms/{$secondKey}", ['X-FormForge-Access-Token' => $accessToken])
        ->assertForbidden()
        ->assertJsonPath('code', 'access_invalid');

    config()->set('formforge.http.scoped_routes', [
        [
            'name' => 'users',
            'prefix' => 'users/{user}',
            'owner' => ['route_param' => 'user', 'model' => User::class],
            'endpoints' => ['management' => true, 'access' => true, 'schema' => true],
        ],
        [
            'name' => 'members',
            'prefix' => 'members/{user}',
            'owner' => ['route_param' => 'user', 'model' => User::class],
            'endpoints' => ['management' => true, 'access' => true, 'schema' => true],
        ],
    ]);
    $this->app['router']->setRoutes(new RouteCollection());
    require dirname(__DIR__, 2) . '/routes/formforge.php';

    $owner = User::query()->create(['name' => 'Owner']);
    $otherOwner = User::query()->create(['name' => 'Other owner']);
    $scoped = $this->postJson("/api/formforge/v1/users/{$owner->getKey()}/forms", [
        'auto_publish' => true,
        'title' => 'Scoped access form',
        'access_code' => 'scoped-pin',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertCreated();
    $scopedKey = (string) $scoped->json('data.key');

    $scopedChallenge = $this->postJson("/api/formforge/v1/users/{$owner->getKey()}/forms/{$scopedKey}/access-challenges")->assertCreated();
    $scopedChallengeId = (string) $scopedChallenge->json('data.challenge_id');
    $this->postJson("/api/formforge/v1/members/{$owner->getKey()}/forms/{$scopedKey}/access-challenges/{$scopedChallengeId}/verify", ['code' => 'scoped-pin'])
        ->assertNotFound();

    $scopedAuthorization = $this->postJson("/api/formforge/v1/users/{$owner->getKey()}/forms/{$scopedKey}/access-challenges/{$scopedChallengeId}/verify", ['code' => 'scoped-pin'])->assertOk();
    $this->getJson("/api/formforge/v1/users/{$otherOwner->getKey()}/forms/{$scopedKey}")
        ->assertNotFound()
        ->assertJsonMissingPath('data.fields');
    $this->getJson("/api/formforge/v1/users/{$otherOwner->getKey()}/forms/{$scopedKey}", [
        'X-FormForge-Access-Token' => (string) $scopedAuthorization->json('data.access_token'),
    ])->assertNotFound();
    $this->getJson("/api/formforge/v1/members/{$owner->getKey()}/forms/{$scopedKey}", [
        'X-FormForge-Access-Token' => (string) $scopedAuthorization->json('data.access_token'),
    ])->assertForbidden();
});

it('supports staged upload then JSON submit with upload_token', function (): void {
    Storage::fake('local');

    config()->set('formforge.uploads.mode', 'staged');
    config()->set('formforge.uploads.disk', 'local');
    config()->set('formforge.uploads.temporary_disk', 'local');
    config()->set('formforge.http.upload.auth', 'public');

    $key = 'staged_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required()
        ->file('resume')
            ->required()
            ->accept(['.pdf'])
            ->storageDisk('local')
            ->storageDirectory('formforge-tests');

    $stageResponse = $this->post("/api/formforge/v1/forms/{$key}/uploads/stage", [
        'field' => 'resume',
        'file' => UploadedFile::fake()->create('resume.pdf', 64, 'application/pdf'),
    ]);

    $stageResponse->assertCreated();

    $token = (string) $stageResponse->json('data.staged.upload_token');

    $submitResponse = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'payload' => [
            'name' => 'Evan',
            'resume' => [
                'upload_token' => $token,
            ],
        ],
    ]);

    $submitResponse
        ->assertCreated()
        ->assertJsonPath('data.payload.name', 'Evan');

    $path = (string) $submitResponse->json('data.payload.resume.path');
    Storage::disk('local')->assertExists($path);
});

it('allows submitting staged forms when optional file fields are omitted', function (): void {
    config()->set('formforge.uploads.mode', 'staged');

    $key = 'staged_optional_files_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('short_text')->required()
        ->file('first_optional_file')
        ->file('second_optional_file');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'payload' => [
            'short_text' => 'serg',
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.payload.short_text', 'serg');
});

it('creates a form revision through management endpoint', function (): void {
    $category = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Contact',
    ])->assertCreated();

    $categorySlug = (string) $category->json('data.slug');

    $response = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Contact Form',
        'fields' => [
            [
                'type' => 'text',
                'name' => 'name',
                'required' => true,
            ],
        ],
        'category' => $categorySlug,
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.title', 'Contact Form')
        ->assertJsonPath('data.version_number', 1)
        ->assertJsonPath('data.is_published', false);

    $key = (string) $response->json('data.key');

    expect($key)->not->toBe('');

    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertNotFound();
});

it('locks lifecycle settings when the form api declares settings locked', function (): void {
    $response = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'System Form',
        'publish_at' => '2026-01-01T08:00:00Z',
        'pause_at' => '2026-01-31T18:00:00Z',
        'response_limit' => 25,
        'submission_code_required' => true,
        'submission_code' => '1234',
        'api' => [
            'formforge' => [
                'settings_locked' => true,
            ],
        ],
        'fields' => [
            [
                'type' => 'text',
                'name' => 'name',
            ],
        ],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.schema.publish_at', null)
        ->assertJsonPath('data.schema.pause_at', null)
        ->assertJsonPath('data.schema.response_limit', null)
        ->assertJsonPath('data.schema.submission_code_required', false)
        ->assertJsonPath('data.schema.api.formforge.settings_locked', true);

    $key = (string) $response->json('data.key');

    $this->editing($key)->postJson("/api/formforge/v1/forms/{$key}/publish")->assertOk();
    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertOk()
        ->assertJsonMissingPath('data.api.formforge.settings_locked');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'api' => [
            'submission' => ['auth' => 'required'],
        ],
    ])->assertOk()
        ->assertJsonPath('data.schema.api.formforge.settings_locked', true)
        ->assertJsonPath('data.schema.publish_at', null);
});

it('lists forms through paginated management endpoint', function (): void {
    $surveyCategory = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Survey',
    ])->assertCreated();

    $contactCategory = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Contact',
    ])->assertCreated();

    $surveyCategoryKey = (string) $surveyCategory->json('data.key');
    $contactCategoryKey = (string) $contactCategory->json('data.key');

    $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Form A',
        'fields' => [['type' => 'text', 'name' => 'name']],
        'category' => $surveyCategoryKey,
    ])->assertCreated();

    $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Form B',
        'fields' => [['type' => 'text', 'name' => 'email']],
        'category' => $contactCategoryKey,
    ])->assertCreated();

    $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Form C',
        'fields' => [['type' => 'text', 'name' => 'message']],
        'category' => $surveyCategoryKey,
    ])->assertCreated();

    $this->getJson('/api/formforge/v1/forms?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data.data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonStructure([
            'data' => [
                'data' => [
                    [
                        'key',
                        'title',
                        'category',
                        'version_number',
                        'schema',
                    ],
                ],
            ],
            'meta' => [
                'current_page',
                'from',
                'last_page',
                'path',
                'per_page',
                'to',
                'total',
            ],
            'links' => [
                'first',
                'last',
                'prev',
                'next',
            ],
        ]);
});

it('filters forms by category slug on management endpoint', function (): void {
    $surveyCategory = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Survey',
    ])->assertCreated();

    $contactCategory = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Contact',
    ])->assertCreated();

    $surveyCategoryKey = (string) $surveyCategory->json('data.key');
    $surveyCategorySlug = (string) $surveyCategory->json('data.slug');
    $contactCategoryKey = (string) $contactCategory->json('data.key');

    $surveyCreate = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Survey Form',
        'fields' => [['type' => 'text', 'name' => 'name']],
        'category' => $surveyCategoryKey,
    ])->assertCreated();

    $contactCreate = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Contact Form',
        'fields' => [['type' => 'text', 'name' => 'email']],
        'category' => $contactCategoryKey,
    ])->assertCreated();

    $surveyFormKey = (string) $surveyCreate->json('data.key');
    $contactFormKey = (string) $contactCreate->json('data.key');

    $this->getJson('/api/formforge/v1/forms?category=' . urlencode($surveyCategorySlug))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.data.0.key', $surveyFormKey);

    $this->getJson('/api/formforge/v1/forms?category=' . urlencode($contactCategoryKey))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.data.0.key', $contactFormKey);
});

it('filters management forms by key or form uuid', function (): void {
    $created = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'PIN protected form',
        'submission_code' => '4826',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertCreated();

    $formKey = (string) $created->json('data.key');
    $formUuid = (string) $created->json('data.form_uuid');

    $this->getJson('/api/formforge/v1/forms?key=' . urlencode($formKey))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.data.0.key', $formKey)
        ->assertJsonPath('data.data.0.has_submission_code', true);

    $this->getJson('/api/formforge/v1/forms?key=' . urlencode($formUuid))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.data.0.form_uuid', $formUuid);
});

it('manages form categories through HTTP endpoints', function (): void {
    $create = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Customer Survey',
        'description' => 'Survey-oriented forms',
    ]);

    $create
        ->assertCreated()
        ->assertJsonPath('data.name', 'Customer Survey')
        ->assertJsonPath('data.slug', 'customer-survey')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.is_system', false);

    $categoryKey = (string) $create->json('data.key');

    expect(Str::isUuid($categoryKey))->toBeTrue();

    $this->getJson('/api/formforge/v1/categories')
        ->assertOk()
        ->assertJsonFragment(['key' => $categoryKey]);

    $this->getJson("/api/formforge/v1/categories/{$categoryKey}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Customer Survey');

    $this->patchJson("/api/formforge/v1/categories/{$categoryKey}", [
        'description' => 'Updated description',
        'is_active' => false,
        'slug' => 'customer-survey-updated',
    ])
        ->assertOk()
        ->assertJsonPath('data.description', 'Updated description')
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.slug', 'customer-survey-updated');

    $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Survey Form',
        'category' => $categoryKey,
        'fields' => [
            ['type' => 'text', 'name' => 'name'],
        ],
    ])->assertCreated();

    $this->deleteJson("/api/formforge/v1/categories/{$categoryKey}")
        ->assertStatus(409);

    $temporary = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Temporary Category',
    ])->assertCreated();

    $temporaryKey = (string) $temporary->json('data.key');

    expect(Str::isUuid($temporaryKey))->toBeTrue();

    $this->deleteJson("/api/formforge/v1/categories/{$temporaryKey}")
        ->assertOk()
        ->assertJsonPath('data.key', $temporaryKey)
        ->assertJsonPath('data.deleted', true);
});

it('prevents deleting system categories', function (): void {
    $create = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Core',
        'is_system' => true,
    ]);

    $create
        ->assertCreated()
        ->assertJsonPath('data.is_system', true);

    $categoryKey = (string) $create->json('data.key');

    $this->deleteJson("/api/formforge/v1/categories/{$categoryKey}")
        ->assertStatus(409);
});

it('blocks forbidden category names from configuration', function (): void {
    config()->set('formforge.categories.forbidden_names', ['Internal', 'System']);

    $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Internal',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('category');

    $category = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Allowed',
    ])->assertCreated();

    $categoryKey = (string) $category->json('data.key');

    $this->patchJson("/api/formforge/v1/categories/{$categoryKey}", [
        'name' => 'system',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('category');
});

it('scopes management forms and categories by ownership context', function (): void {
    config()->set('formforge.ownership.enabled', true);
    config()->set('formforge.ownership.required', true);
    config()->set('formforge.ownership.endpoints', ['management']);
    config()->set('formforge.ownership.resolver', FormForgeOwnershipResolver::class);

    $ownerAHeaders = [
        'X-FormForge-Owner-Type' => 'user',
        'X-FormForge-Owner-Id' => '1',
    ];

    $ownerBHeaders = [
        'X-FormForge-Owner-Type' => 'user',
        'X-FormForge-Owner-Id' => '2',
    ];

    $this->postJson('/api/formforge/v1/categories', [
        'name' => 'No Owner',
    ])->assertForbidden();

    $categoryA = $this->withHeaders($ownerAHeaders)->postJson('/api/formforge/v1/categories', [
        'name' => 'Owner A Category',
    ])->assertCreated();

    $categoryAKey = (string) $categoryA->json('data.key');

    $createA = $this->withHeaders($ownerAHeaders)->postJson('/api/formforge/v1/forms', [
        'title' => 'Owner A Form',
        'category' => $categoryAKey,
        'fields' => [
            ['type' => 'text', 'name' => 'name'],
        ],
    ])->assertCreated();

    $formAKey = (string) $createA->json('data.key');

    $this->withHeaders($ownerAHeaders)->getJson('/api/formforge/v1/forms')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.data.0.owner_type', 'user')
        ->assertJsonPath('data.data.0.owner_id', '1');

    $this->withHeaders($ownerBHeaders)->getJson('/api/formforge/v1/forms')
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    $this->withHeaders($ownerBHeaders)->patchJson("/api/formforge/v1/forms/{$formAKey}", [
        'title' => 'Blocked',
    ])->assertNotFound();

    $this->withHeaders($ownerBHeaders)->postJson('/api/formforge/v1/forms', [
        'title' => 'Owner B Form',
        'category' => $categoryAKey,
        'fields' => [
            ['type' => 'text', 'name' => 'name'],
        ],
    ])->assertStatus(422);
});

it('includes global system categories in scoped category listing', function (): void {
    config()->set('formforge.ownership.enabled', true);
    config()->set('formforge.ownership.required', true);
    config()->set('formforge.ownership.endpoints', ['management']);
    config()->set('formforge.ownership.resolver', FormForgeOwnershipResolver::class);

    $systemCategory = FormCategory::query()->create([
        'key' => (string) Str::uuid(),
        'name' => 'System Core',
        'description' => null,
        'meta' => [],
        'is_active' => true,
        'is_system' => true,
        'owner_type' => null,
        'owner_id' => null,
    ]);

    $ownerHeaders = [
        'X-FormForge-Owner-Type' => 'user',
        'X-FormForge-Owner-Id' => '1',
    ];

    $this->withHeaders($ownerHeaders)->getJson('/api/formforge/v1/categories')
        ->assertOk()
        ->assertJsonFragment([
            'key' => (string) $systemCategory->key,
            'is_system' => true,
            'owner_type' => null,
            'owner_id' => null,
        ]);
});

it('lists form responses through paginated management endpoint', function (): void {
    $key = 'responses_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required()
        ->text('email')->required()->rules('email');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'A',
        'email' => 'a@example.com',
    ])->assertCreated();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'B',
        'email' => 'b@example.com',
    ])->assertCreated();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'C',
        'email' => 'c@example.com',
    ])->assertCreated();

    $this->getJson("/api/formforge/v1/forms/{$key}/responses?per_page=2")
        ->assertOk()
        ->assertJsonCount(2, 'data.data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonStructure([
            'data' => [
                'data' => [
                    [
                        'id',
                        'form_key',
                        'form_version',
                        'payload',
                        'files',
                    ],
                ],
            ],
            'meta' => [
                'current_page',
                'from',
                'last_page',
                'path',
                'per_page',
                'to',
                'total',
            ],
            'links' => [
                'first',
                'last',
                'prev',
                'next',
            ],
        ]);
});

it('returns one form response through management endpoint', function (): void {
    $key = 'response_show_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $submit = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'One',
    ])->assertCreated();

    $submissionUuid = (string) $submit->json('data.id');

    $this->getJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}")
        ->assertOk()
        ->assertJsonPath('data.id', $submissionUuid)
        ->assertJsonPath('data.form_key', $key)
        ->assertJsonPath('data.payload.name', 'One');
});

it('deletes one form response through management endpoint', function (): void {
    $key = 'response_delete_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $submit = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'To Delete',
    ])->assertCreated();

    $submissionUuid = (string) $submit->json('data.id');

    $this->deleteJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}")
        ->assertOk()
        ->assertJsonPath('data.form_key', $key)
        ->assertJsonPath('data.submission_uuid', $submissionUuid)
        ->assertJsonPath('data.deleted', true);

    $this->assertDatabaseMissing('formforge_submissions', [
        'uuid' => $submissionUuid,
        'form_key' => $key,
    ]);
});

it('exports form responses through management endpoint as csv with filters', function (): void {
    $key = 'responses_export_csv_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Live Row',
    ])->assertCreated();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Test Row',
        '_formforge_test' => true,
    ])->assertCreated();

    $response = $this->get("/api/formforge/v1/forms/{$key}/responses/export?format=csv&is_test=0");

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $content = $response->streamedContent();
    $lines = array_values(array_filter(array_map(static fn (string $line): string => trim($line), explode("\n", $content)), static fn (string $line): bool => $line !== ''));

    expect($lines)->toHaveCount(2);
    expect($lines[0])->toContain('id,form_key,form_version');
    expect($lines[1])->toContain($key);
    expect($lines[1])->toContain('"Live Row"');
});

it('exports form responses through management endpoint as jsonl', function (): void {
    $key = 'responses_export_jsonl_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Alpha',
    ])->assertCreated();

    $response = $this->get("/api/formforge/v1/forms/{$key}/responses/export?format=jsonl");

    $response->assertOk();
    $response->assertHeader('content-type', 'application/x-ndjson');

    $content = trim($response->streamedContent());
    $decoded = json_decode($content, true);

    expect($decoded)->toBeArray();
    expect($decoded['form_key'] ?? null)->toBe($key);
    expect($decoded['payload']['name'] ?? null)->toBe('Alpha');
});

it('configures form GDPR policy and runs GDPR engine through management endpoints', function (): void {
    $key = 'gdpr_http_policy_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required()
        ->text('email')->required()->rules('email');

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Policy User',
        'email' => 'policy@example.com',
    ])->assertCreated();

    $this->putJson("/api/formforge/v1/forms/{$key}/gdpr-policy", [
        'action' => 'anonymize',
        'after_days' => 0,
        'anonymize_fields' => ['name'],
        'enabled' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.action', 'anonymize')
        ->assertJsonPath('data.form_key', $key);

    $this->postJson('/api/formforge/v1/gdpr/run', [
        'dry_run' => false,
        'chunk' => 100,
    ])
        ->assertOk()
        ->assertJsonPath('data.eligible', 1)
        ->assertJsonPath('data.anonymized', 1);

    $row = \EvanSchleret\FormForge\Models\FormSubmission::query()
        ->where('form_key', $key)
        ->first();

    expect($row)->toBeInstanceOf(\EvanSchleret\FormForge\Models\FormSubmission::class);
    expect($row?->payload['name'] ?? null)->toBe('[redacted]');
    expect($row?->payload['email'] ?? null)->toBe('policy@example.com');
});

it('anonymizes one response through management endpoint', function (): void {
    $key = 'gdpr_http_response_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required()
        ->text('email')->required()->rules('email');

    $submit = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Target User',
        'email' => 'target@example.com',
    ])->assertCreated();

    $submissionUuid = (string) $submit->json('data.id');

    $this->postJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}/gdpr/anonymize", [
        'fields' => ['email'],
        'now' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.executed', true)
        ->assertJsonPath('data.anonymized', true);

    $this->getJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}")
        ->assertOk()
        ->assertJsonPath('data.payload.name', 'Target User')
        ->assertJsonPath('data.payload.email', '[redacted]');
});

it('creates a seeded draft form with default page and short_text field when empty', function (): void {
    $response = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Empty Draft',
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.title', 'Empty Draft')
        ->assertJsonPath('data.version_number', 1)
        ->assertJsonPath('data.is_published', false)
        ->assertJsonCount(1, 'data.schema.fields')
        ->assertJsonCount(1, 'data.schema.pages')
        ->assertJsonPath('data.schema.fields.0.type', 'text')
        ->assertJsonPath('data.schema.fields.0.name', 'short_text')
        ->assertJsonPath('data.schema.pages.0.fields.0.name', 'short_text');
});

it('exposes a generated public url on management responses', function (): void {
    config()->set('formforge.http.public_link.base_url', 'https://forms.example.test');

    $response = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Public Link Survey',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.public_url', 'https://forms.example.test/api/formforge/v1/forms/' . $response->json('data.key'));
});

it('patches a form and creates a new draft revision', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Survey V1',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $patch = $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'title' => 'Survey V2',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
            ['type' => 'text', 'name' => 'email', 'required' => true],
        ],
    ]);

    $patch
        ->assertOk()
        ->assertJsonPath('data.version_number', 2)
        ->assertJsonPath('data.title', 'Survey V2')
        ->assertJsonPath('data.is_published', false);

    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertNotFound();
});

it('patches form settings together while preserving omitted schema fields and open api and draft options', function (): void {
    $initialCategory = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Settings Events ' . Str::lower(Str::random(6)),
    ])->assertCreated();
    $updatedCategory = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Settings Surveys ' . Str::lower(Str::random(6)),
    ])->assertCreated();

    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Settings V1',
        'publish_at' => '2026-10-26T08:00:00Z',
        'pause_at' => '2026-11-01T18:00:00Z',
        'response_limit' => 25,
        'submission_code' => 'keep-this-code',
        'access_code_required' => true,
        'access_code' => 'keep-this-access-code',
        'category' => $initialCategory->json('data.slug'),
        'drafts' => [
            'enabled' => true,
            'retention_days' => 7,
        ],
        'api' => [
            'submission' => [
                'auth' => 'optional',
                'public' => true,
                'custom' => ['provider' => 'initial'],
            ],
            'integration' => ['name' => 'custom-client'],
        ],
        'pages' => [[
            'page_key' => 'settings-main',
            'title' => 'Settings',
            'fields' => [
                [
                    'field_key' => 'show-more-field',
                    'type' => 'text',
                    'name' => 'show_more',
                    'required' => false,
                ],
                [
                    'field_key' => 'details-field',
                    'type' => 'text',
                    'name' => 'details',
                    'required' => false,
                ],
            ],
        ]],
        'conditions' => [[
            'condition_key' => 'show-details-condition',
            'target_type' => 'field',
            'target_key' => 'details-field',
            'action' => 'show',
            'match' => 'all',
            'when' => [[
                'field_key' => 'show-more-field',
                'operator' => 'eq',
                'value' => 'yes',
            ]],
        ]],
    ])->assertCreated();

    $key = (string) $create->json('data.key');
    $initialFieldCount = count($create->json('data.schema.fields'));
    $initialPageCount = count($create->json('data.schema.pages'));

    $patch = $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'title' => 'Settings V2',
        'publish_at' => null,
        'pause_at' => '2026-11-15T09:30:00Z',
        'response_limit' => null,
        'category' => $updatedCategory->json('data.slug'),
        'drafts' => [
            'enabled' => false,
            'retention_days' => 14,
        ],
        'api' => [
            'submission' => [
                'auth' => 'required',
                'public' => false,
                'custom' => ['provider' => 'updated'],
            ],
            'integration' => ['name' => 'custom-client', 'mode' => 'extended'],
        ],
    ]);

    $patch
        ->assertOk()
        ->assertJsonPath('data.version_number', 2)
        ->assertJsonPath('data.title', 'Settings V2')
        ->assertJsonPath('data.category', $updatedCategory->json('data.key'))
        ->assertJsonPath('data.schema.publish_at', null)
        ->assertJsonPath('data.schema.pause_at', '2026-11-15T09:30:00+00:00')
        ->assertJsonPath('data.schema.response_limit', null)
        ->assertJsonPath('data.schema.submission_code_required', true)
        ->assertJsonPath('data.has_submission_code', true)
        ->assertJsonPath('data.has_access_code', true)
        ->assertJsonPath('data.schema.drafts.enabled', false)
        ->assertJsonPath('data.schema.drafts.retention_days', 14)
        ->assertJsonPath('data.schema.api.submission.auth', 'required')
        ->assertJsonPath('data.schema.api.submission.custom.provider', 'updated')
        ->assertJsonPath('data.schema.api.integration.mode', 'extended')
        ->assertJsonCount($initialFieldCount, 'data.schema.fields')
        ->assertJsonCount($initialPageCount, 'data.schema.pages')
        ->assertJsonPath('data.schema.conditions.0.target_key', 'details-field')
        ->assertJsonMissingPath('data.meta.submission_code_hash')
        ->assertJsonMissingPath('data.meta.access_code_hash');

    expect($patch->getContent())->not->toContain('keep-this-code')->not->toContain('keep-this-access-code');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'title' => 'Settings V3',
    ])->assertOk()
        ->assertJsonPath('data.has_access_code', true)
        ->assertJsonMissingPath('data.meta.access_code_hash');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'access_code_required' => false,
    ])->assertOk()
        ->assertJsonPath('data.has_access_code', false)
        ->assertJsonMissingPath('data.meta.access_code_hash');
});

it('reports submission code presence without exposing the code or hash', function (): void {
    $response = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Protected form',
        'submission_code' => 'private-pin-value',
        'meta' => ['integration' => 'billing'],
        'auto_publish' => true,
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.has_submission_code', true)
        ->assertJsonPath('data.meta.integration', 'billing')
        ->assertJsonMissingPath('data.meta.submission_code_hash');

    expect($response->getContent())->not->toContain('private-pin-value');

    $key = (string) $response->json('data.key');
    $publicSchema = $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertOk()
        ->assertJsonPath('data.submission_code_required', true)
        ->assertJsonMissingPath('data.has_submission_code')
        ->assertJsonMissingPath('data.submission_code_hash');

    expect($publicSchema->getContent())->not->toContain('private-pin-value');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'meta' => ['integration' => 'updated'],
    ])->assertOk()
        ->assertJsonPath('data.has_submission_code', true)
        ->assertJsonPath('data.meta.integration', 'updated')
        ->assertJsonMissingPath('data.meta.submission_code_hash');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'submission_code_required' => false,
        'submission_code' => 'must-not-remain-enabled',
    ])->assertOk()
        ->assertJsonPath('data.has_submission_code', false)
        ->assertJsonPath('data.schema.submission_code_required', false)
        ->assertJsonMissingPath('data.meta.submission_code_hash');
});

it('validates management settings and rejects enabling code protection without a code', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Settings validation',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'response_limit' => 0,
        'api' => [
            'submission' => [
                'auth' => 'unsupported',
                'middleware' => ['auth', 42],
            ],
        ],
        'drafts' => ['enabled' => 'not-a-boolean'],
        'meta' => ['submission_code_hash' => 'forged-hash'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors([
            'response_limit',
            'api.submission.auth',
            'api.submission.middleware',
            'drafts.enabled',
            'meta.submission_code_hash',
        ]);

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'access_code_required' => true,
    ])->assertUnprocessable();

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'meta' => ['access_code_hash' => 'forged-hash'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('meta.access_code_hash');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'access_code' => str_repeat('x', 256),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('access_code');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'submission_code_required' => true,
    ])->assertUnprocessable();
});

it('creates and auto publishes a form when requested', function (): void {
    $response = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Auto Published Create',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
        'auto_publish' => true,
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.is_published', true)
        ->assertJsonPath('data.version_number', 2);
});

it('patches and auto publishes a form when requested', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Auto Published Patch V1',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $patch = $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'title' => 'Auto Published Patch V2',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
            ['type' => 'text', 'name' => 'email', 'required' => true],
        ],
        'auto_publish' => true,
    ]);

    $patch
        ->assertOk()
        ->assertJsonPath('data.version_number', 3)
        ->assertJsonPath('data.title', 'Auto Published Patch V2')
        ->assertJsonPath('data.is_published', true);
});

it('clears form category when patched with explicit null', function (): void {
    $category = $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Survey',
    ])->assertCreated();

    $categoryKey = (string) $category->json('data.key');

    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Survey V1',
        'category' => $categoryKey,
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'category' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.category', null)
        ->assertJsonPath('data.category_item', null);
});

it('publishes and unpublishes through revisioned endpoints', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Feedback',
        'fields' => [
            ['type' => 'text', 'name' => 'message', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $publish = $this->editing($key)->postJson("/api/formforge/v1/forms/{$key}/publish");

    $publish
        ->assertOk()
        ->assertJsonPath('data.is_published', true)
        ->assertJsonPath('data.version_number', 2);

    $unpublish = $this->editing($key)->postJson("/api/formforge/v1/forms/{$key}/unpublish");

    $unpublish
        ->assertOk()
        ->assertJsonPath('data.is_published', false)
        ->assertJsonPath('data.version_number', 3);
});

it('replays idempotent create requests', function (): void {
    $payload = [
        'title' => 'Idempotent Form',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ];

    $first = $this
        ->withHeaders(['Idempotency-Key' => 'idem-create-1'])
        ->postJson('/api/formforge/v1/forms', $payload);

    $first
        ->assertCreated()
        ->assertJsonPath('meta.replayed', false);

    $second = $this
        ->withHeaders(['Idempotency-Key' => 'idem-create-1'])
        ->postJson('/api/formforge/v1/forms', $payload);

    $second
        ->assertCreated()
        ->assertJsonPath('meta.replayed', true)
        ->assertJsonPath('data.revision_id', $first->json('data.revision_id'));
});

it('supports management ability authorization', function (): void {
    config()->set('formforge.http.management.auth', 'required');
    config()->set('formforge.http.management.abilities.create', 'formforge.create');

    Gate::define('formforge.create', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Forbidden',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->postJson('/api/formforge/v1/forms', [
        'title' => 'Forbidden',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $this->actingAs($allowed)->postJson('/api/formforge/v1/forms', [
        'title' => 'Allowed',
        'fields' => [['type' => 'text', 'name' => 'name']],
    ])->assertCreated();
});

it('requires authentication and the management ability by default', function (): void {
    $defaults = require dirname(__DIR__, 2) . '/config/formforge.php';

    expect($defaults['http']['management']['auth'])->toBe('required')
        ->and($defaults['http']['management']['ability'])->toBe('formforge.manage');

    config()->set('formforge.http.management.auth', $defaults['http']['management']['auth']);
    config()->set('formforge.http.management.ability', $defaults['http']['management']['ability']);

    $this->getJson('/api/formforge/v1/forms')->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);
    $this->actingAs($denied)->getJson('/api/formforge/v1/forms')->assertForbidden();

    Gate::define('formforge.manage', static fn (?User $user): bool => $user?->name === 'allowed');

    $allowed = User::query()->create(['name' => 'allowed']);
    $this->actingAs($allowed)->getJson('/api/formforge/v1/forms')->assertOk();
});

it('supports management category ability authorization', function (): void {
    config()->set('formforge.http.management.auth', 'required');
    config()->set('formforge.http.management.abilities.category_create', 'formforge.category-create');

    Gate::define('formforge.category-create', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $this->postJson('/api/formforge/v1/categories', [
        'name' => 'Blocked',
    ])->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->postJson('/api/formforge/v1/categories', [
        'name' => 'Blocked',
    ])->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $allowedResponse = $this->actingAs($allowed)->postJson('/api/formforge/v1/categories', [
        'name' => 'Allowed',
    ]);

    $allowedResponse
        ->assertCreated()
        ->assertJsonPath('data.name', 'Allowed');

    expect(Str::isUuid((string) $allowedResponse->json('data.key')))->toBeTrue();
});

it('supports management responses ability authorization', function (): void {
    config()->set('formforge.http.management.auth', 'required');
    config()->set('formforge.http.management.abilities.responses', 'formforge.responses');

    Gate::define('formforge.responses', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $key = 'responses_ability_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Alpha',
    ])->assertCreated();

    $this->getJson("/api/formforge/v1/forms/{$key}/responses")
        ->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->getJson("/api/formforge/v1/forms/{$key}/responses")
        ->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $this->actingAs($allowed)->getJson("/api/formforge/v1/forms/{$key}/responses")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

it('supports management response delete ability authorization', function (): void {
    config()->set('formforge.http.management.auth', 'required');
    config()->set('formforge.http.management.abilities.response_delete', 'formforge.response-delete');

    Gate::define('formforge.response-delete', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $key = 'responses_delete_ability_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $submit = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Alpha',
    ])->assertCreated();

    $submissionUuid = (string) $submit->json('data.id');

    $this->deleteJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}")
        ->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->deleteJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}")
        ->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $this->actingAs($allowed)->deleteJson("/api/formforge/v1/forms/{$key}/responses/{$submissionUuid}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);
});

it('supports management responses export ability authorization', function (): void {
    config()->set('formforge.http.management.auth', 'required');
    config()->set('formforge.http.management.abilities.responses_export', 'formforge.responses-export');

    Gate::define('formforge.responses-export', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $key = 'responses_export_ability_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Alpha',
    ])->assertCreated();

    $this->getJson("/api/formforge/v1/forms/{$key}/responses/export?format=csv")
        ->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->getJson("/api/formforge/v1/forms/{$key}/responses/export?format=csv")
        ->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $this->actingAs($allowed)->getJson("/api/formforge/v1/forms/{$key}/responses/export?format=csv")
        ->assertOk();
});

it('supports management GDPR run ability authorization', function (): void {
    config()->set('formforge.http.management.auth', 'required');
    config()->set('formforge.http.management.abilities.gdpr_run', 'formforge.gdpr-run');

    Gate::define('formforge.gdpr-run', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $this->postJson('/api/formforge/v1/gdpr/run', [
        'dry_run' => true,
    ])->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->postJson('/api/formforge/v1/gdpr/run', [
        'dry_run' => true,
    ])->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $this->actingAs($allowed)->postJson('/api/formforge/v1/gdpr/run', [
        'dry_run' => true,
    ])->assertOk();
});

it('keeps deleted forms readable through revisions endpoint for admin flows', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Delete Flow',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->editing($key)->postJson("/api/formforge/v1/forms/{$key}/publish")
        ->assertOk();

    $this->editing($key)->deleteJson("/api/formforge/v1/forms/{$key}")
        ->assertOk()
        ->assertJsonPath('data.key', $key);

    $this->getJson("/api/formforge/v1/forms/{$key}")
        ->assertNotFound();

    $this->getJson("/api/formforge/v1/forms/{$key}/revisions?include_deleted=1")
        ->assertOk()
        ->assertJsonPath('data.key', $key);
});

it('deletes form responses when the form is deleted by default', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Delete Responses',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');
    $this->editing($key)->postJson("/api/formforge/v1/forms/{$key}/publish")->assertOk();

    $submit = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'To delete with the form',
    ])->assertCreated();
    $submissionUuid = (string) $submit->json('data.id');

    $this->editing($key)->deleteJson("/api/formforge/v1/forms/{$key}")
        ->assertOk()
        ->assertJsonPath('data.deleted_responses', 1);

    $this->assertDatabaseMissing('formforge_submissions', [
        'uuid' => $submissionUuid,
        'form_key' => $key,
    ]);
});

it('can preserve form responses when deleting a form', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Preserve Responses',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');
    $this->editing($key)->postJson("/api/formforge/v1/forms/{$key}/publish")->assertOk();

    $submit = $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'name' => 'Keep this response',
    ])->assertCreated();
    $submissionUuid = (string) $submit->json('data.id');

    $this->editing($key)->deleteJson("/api/formforge/v1/forms/{$key}?delete_responses=false")
        ->assertOk()
        ->assertJsonPath('data.deleted_responses', 0);

    $this->assertDatabaseHas('formforge_submissions', [
        'uuid' => $submissionUuid,
        'form_key' => $key,
    ]);
});

it('returns a diff between two form versions', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Diff Form',
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->editing($key)->patchJson("/api/formforge/v1/forms/{$key}", [
        'fields' => [
            ['type' => 'text', 'name' => 'name', 'required' => true],
            ['type' => 'text', 'name' => 'email', 'required' => true],
        ],
    ])->assertOk();

    $this->getJson("/api/formforge/v1/forms/{$key}/diff/1/2")
        ->assertOk()
        ->assertJsonPath('data.from_version', 1)
        ->assertJsonPath('data.to_version', 2);
});

it('resolves effective schema over HTTP with conditional visibility', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Resolve Conditions',
        'pages' => [
            [
                'page_key' => 'pg_main',
                'title' => 'Main',
                'fields' => [
                    [
                        'field_key' => 'fk_has_company',
                        'type' => 'consent',
                        'name' => 'has_company',
                    ],
                    [
                        'field_key' => 'fk_company_name',
                        'type' => 'text',
                        'name' => 'company_name',
                    ],
                ],
            ],
        ],
        'conditions' => [
            [
                'condition_key' => 'cd_hide_company',
                'target_type' => 'field',
                'target_key' => 'fk_company_name',
                'action' => 'hide',
                'match' => 'all',
                'when' => [
                    [
                        'field_key' => 'fk_has_company',
                        'operator' => 'eq',
                        'value' => false,
                    ],
                ],
            ],
        ],
        'drafts' => [
            'enabled' => true,
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$key}/resolve", [
        'payload' => [
            'has_company' => false,
        ],
        'debug' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.schema.fields.0.name', 'has_company')
        ->assertJsonCount(1, 'data.schema.fields')
        ->assertJsonMissingPath('data.schema.pages.0.sections')
        ->assertJsonPath('data.schema.debug.conditions.0.matched', true);
});

it('resolves and enforces block logic require actions over HTTP', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Resolve Block Logic',
        'pages' => [
            [
                'page_key' => 'pg_intro',
                'title' => 'Intro',
                'meta' => [
                    'logic' => [
                        'version' => 1,
                        'rules' => [
                            [
                                'rule_key' => 'lr_require_company',
                                'match' => 'all',
                                'when' => [
                                    [
                                        'field_key' => 'fk_has_company',
                                        'operator' => 'accepted',
                                        'value' => null,
                                    ],
                                ],
                                'then' => [
                                    [
                                        'action' => 'require',
                                        'field_key' => 'fk_company_name',
                                        'block_index' => 2,
                                    ],
                                ],
                                'fallback' => [
                                    'action' => 'next',
                                    'block_index' => null,
                                ],
                            ],
                        ],
                    ],
                ],
                'fields' => [
                    [
                        'field_key' => 'fk_has_company',
                        'type' => 'consent',
                        'name' => 'has_company',
                    ],
                ],
            ],
            [
                'page_key' => 'pg_company',
                'title' => 'Company',
                'fields' => [
                    [
                        'field_key' => 'fk_company_name',
                        'type' => 'text',
                        'name' => 'company_name',
                    ],
                ],
            ],
        ],
        'drafts' => [
            'enabled' => true,
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$key}/resolve", [
        'payload' => [
            'has_company' => true,
        ],
        'debug' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.schema.pages.1.fields.0.required', true)
        ->assertJsonPath('data.schema.debug.page_logic.0.matched', true);

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        'has_company' => true,
    ])->assertStatus(422);
});

it('supports address submission checks in block logic over HTTP', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'auto_publish' => true,
        'title' => 'Resolve Address Block Logic',
        'pages' => [
            [
                'page_key' => 'pg_intro',
                'title' => 'Intro',
                'meta' => [
                    'logic' => [
                        'version' => 1,
                        'rules' => [
                            [
                                'rule_key' => 'lr_require_company',
                                'match' => 'all',
                                'when' => [
                                    [
                                        'field_key' => 'fk_address',
                                        'operator' => 'is_not_submitted',
                                        'value' => null,
                                    ],
                                ],
                                'then' => [
                                    [
                                        'action' => 'require',
                                        'field_key' => 'fk_company_name',
                                        'block_index' => 2,
                                    ],
                                ],
                                'fallback' => [
                                    'action' => 'next',
                                    'block_index' => null,
                                ],
                            ],
                        ],
                    ],
                ],
                'fields' => [
                    [
                        'field_key' => 'fk_address',
                        'type' => 'address',
                        'name' => 'address',
                    ],
                ],
            ],
            [
                'page_key' => 'pg_company',
                'title' => 'Company',
                'fields' => [
                    [
                        'field_key' => 'fk_company_name',
                        'type' => 'text',
                        'name' => 'company_name',
                    ],
                ],
            ],
        ],
        'drafts' => [
            'enabled' => true,
        ],
    ])->assertCreated();

    $key = (string) $create->json('data.key');

    $this->postJson("/api/formforge/v1/forms/{$key}/resolve", [
        'payload' => [],
        'debug' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.schema.pages.1.fields.0.required', true)
        ->assertJsonPath('data.schema.debug.page_logic.0.matched', true);

    $this->postJson("/api/formforge/v1/forms/{$key}/resolve", [
        'payload' => [
            'address' => [
                'line1' => '1 Route des Acacias',
            ],
        ],
        'debug' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.schema.pages.1.fields.0.required', false)
        ->assertJsonPath('data.schema.debug.page_logic.0.matched', false);
});

it('returns not found on resolve endpoint when environment is not allowed', function (): void {
    config()->set('formforge.http.resolve.enabled_environments', ['local']);

    $key = 'resolve_env_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/resolve", [
        'payload' => ['name' => 'Evan'],
    ])->assertNotFound();
});

it('validates a single field over HTTP for latest and specific version', function (): void {
    $key = 'validate_field_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('email')->required()->rules('email');

    Form::define($key)
        ->version('2')
        ->text('email')->required()->rules('email');

    $this->postJson("/api/formforge/v1/forms/{$key}/validate-field", [
        'field' => 'email',
        'value' => 'valid@example.com',
    ])
        ->assertOk()
        ->assertJsonPath('data.valid', true)
        ->assertJsonPath('data.errors', []);

    $this->postJson("/api/formforge/v1/forms/{$key}/versions/2/validate-field", [
        'field' => 'email',
        'value' => 'invalid',
    ])
        ->assertOk()
        ->assertJsonPath('data.valid', false)
        ->assertJsonPath('data.errors.email.0', 'The email field must be a valid email address.');
});

it('stores, reads and deletes authenticated draft states', function (): void {
    config()->set('formforge.drafts.default_enabled', true);

    $key = 'draft_http_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name')
        ->text('email')->rules('email');

    $user = User::query()->create([
        'name' => 'Draft User',
    ]);

    $this->actingAs($user)->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => [
            'name' => 'Alice',
            'email' => 'alice@example.com',
        ],
        'meta' => [
            'step' => 'main',
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.form_key', $key)
        ->assertJsonPath('data.payload.name', 'Alice')
        ->assertJsonPath('data.meta.step', 'main');

    $this->actingAs($user)->getJson("/api/formforge/v1/forms/{$key}/drafts/current")
        ->assertOk()
        ->assertJsonPath('data.form_key', $key)
        ->assertJsonPath('data.payload.email', 'alice@example.com');

    $this->actingAs($user)->deleteJson("/api/formforge/v1/forms/{$key}/drafts/current")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    $this->actingAs($user)->getJson("/api/formforge/v1/forms/{$key}/drafts/current")
        ->assertOk()
        ->assertJsonPath('data', null);
});

it('isolates draft states per authenticated user', function (): void {
    config()->set('formforge.drafts.default_enabled', true);

    $key = 'draft_isolation_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name');

    $first = User::query()->create(['name' => 'First']);
    $second = User::query()->create(['name' => 'Second']);

    $this->actingAs($first)->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Alice'],
    ])->assertOk();

    $this->actingAs($second)->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Bob'],
    ])->assertOk();

    $this->actingAs($first)->getJson("/api/formforge/v1/forms/{$key}/drafts/current")
        ->assertOk()
        ->assertJsonPath('data.payload.name', 'Alice');

    $this->actingAs($second)->getJson("/api/formforge/v1/forms/{$key}/drafts/current")
        ->assertOk()
        ->assertJsonPath('data.payload.name', 'Bob');
});

it('rejects draft endpoints when drafts are disabled for form', function (): void {
    config()->set('formforge.drafts.default_enabled', false);

    $key = 'draft_disabled_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name');

    $user = User::query()->create(['name' => 'Draft Disabled']);

    $this->actingAs($user)->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Alice'],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('draft');
});

it('rejects draft endpoint requests without an authenticated owner', function (): void {
    config()->set('formforge.http.draft.auth', 'public');
    config()->set('formforge.drafts.default_enabled', true);

    $key = 'draft_guest_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name');

    $this->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Guest'],
    ])->assertUnauthorized();
});

it('supports draft endpoint ability authorization', function (): void {
    config()->set('formforge.http.draft.auth', 'required');
    config()->set('formforge.http.draft.ability', 'formforge.draft');
    config()->set('formforge.drafts.default_enabled', true);

    Gate::define('formforge.draft', static fn (?User $user): bool => $user !== null && $user->name === 'allowed');

    $key = 'draft_ability_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->text('name');

    $this->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Guest'],
    ])->assertUnauthorized();

    $denied = User::query()->create(['name' => 'denied']);

    $this->actingAs($denied)->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Denied'],
    ])->assertForbidden();

    $allowed = User::query()->create(['name' => 'allowed']);

    $this->actingAs($allowed)->postJson("/api/formforge/v1/forms/{$key}/drafts", [
        'payload' => ['name' => 'Allowed'],
    ])
        ->assertOk()
        ->assertJsonPath('data.payload.name', 'Allowed');
});

it('rejects test submissions outside configured environments', function (): void {
    config()->set('formforge.submissions.testing.enabled_environments', ['local']);

    $key = 'test_env_' . Str::lower(Str::random(8));

    Form::define($key)
        ->version('1')
        ->unpublished()
        ->text('name')->required();

    $this->postJson("/api/formforge/v1/forms/{$key}/submit", [
        '_formforge_test' => true,
        'name' => 'Debug',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('test');
});

it('resolves configured form route excluding categories', function (): void {
    config()->set('formforge.http.query_routes.forms', [
        'no_x' => [
            'where' => [
                'all' => [
                    ['field' => 'category', 'op' => 'not_in', 'value' => ['x']],
                ],
            ],
        ],
    ]);

    FormCategory::query()->create([
        'key' => 'x',
        'slug' => 'x',
        'name' => 'X',
        'is_active' => true,
        'is_system' => false,
    ]);
    FormCategory::query()->create([
        'key' => 'y',
        'slug' => 'y',
        'name' => 'Y',
        'is_active' => true,
        'is_system' => false,
    ]);

    app(FormMutationService::class)->create([
        'key' => 'form_keep_' . Str::lower(Str::random(6)),
        'title' => 'Keep',
        'fields' => [['type' => 'text', 'name' => 'name', 'required' => true]],
        'pages' => [],
        'conditions' => [],
        'category' => 'y',
    ]);

    $response = $this->getJson('/api/formforge/v1/form-routes/no_x')
        ->assertOk();

    $response->assertJsonPath('meta.route_key', 'no_x');
});

it('resolves configured form route with created_before or min responses', function (): void {
    config()->set('formforge.http.query_routes.forms', [
        'legacy_or_busy' => [
            'where' => [
                'any' => [
                    ['field' => 'created_at', 'op' => 'lt', 'value' => '2100-01-01T00:00:00Z'],
                    ['field' => 'responses_count', 'op' => 'gt', 'value' => 0],
                ],
            ],
        ],
    ]);

    app(FormMutationService::class)->create([
        'key' => 'form_or_' . Str::lower(Str::random(6)),
        'title' => 'Or',
        'fields' => [['type' => 'text', 'name' => 'name', 'required' => true]],
        'pages' => [],
        'conditions' => [],
    ]);

    $this->getJson('/api/formforge/v1/form-routes/legacy_or_busy')
        ->assertOk()
        ->assertJsonPath('meta.route_key', 'legacy_or_busy')
        ->assertJsonFragment(['title' => 'Or']);
});

it('resolves configured category route', function (): void {
    config()->set('formforge.http.query_routes.categories', [
        'active_non_system' => [
            'where' => [
                'all' => [
                    ['field' => 'is_active', 'op' => 'eq', 'value' => true],
                    ['field' => 'is_system', 'op' => 'eq', 'value' => false],
                ],
            ],
        ],
    ]);

    FormCategory::query()->create([
        'key' => 'cat_a',
        'slug' => 'cat-a',
        'name' => 'Cat A',
        'is_active' => true,
        'is_system' => false,
    ]);

    $this->getJson('/api/formforge/v1/category-routes/active_non_system')
        ->assertOk()
        ->assertJsonPath('meta.route_key', 'active_non_system')
        ->assertJsonFragment(['key' => 'cat_a']);
});

it('filters form route by category slug', function (): void {
    config()->set('formforge.http.query_routes.forms', [
        'without_membership_slug' => [
            'where' => [
                'all' => [
                    ['field' => 'category_slug', 'op' => 'neq', 'value' => 'membership'],
                ],
            ],
        ],
    ]);

    FormCategory::query()->create([
        'key' => 'cat_membership',
        'slug' => 'membership',
        'name' => 'Membership',
        'is_active' => true,
        'is_system' => false,
    ]);
    FormCategory::query()->create([
        'key' => 'cat_general',
        'slug' => 'general',
        'name' => 'General',
        'is_active' => true,
        'is_system' => false,
    ]);

    app(FormMutationService::class)->create([
        'key' => 'form_membership_' . Str::lower(Str::random(6)),
        'title' => 'Membership Form',
        'fields' => [['type' => 'text', 'name' => 'name', 'required' => true]],
        'pages' => [],
        'conditions' => [],
        'category' => 'cat_membership',
    ]);

    app(FormMutationService::class)->create([
        'key' => 'form_general_' . Str::lower(Str::random(6)),
        'title' => 'General Form',
        'fields' => [['type' => 'text', 'name' => 'name', 'required' => true]],
        'pages' => [],
        'conditions' => [],
        'category' => 'cat_general',
    ]);

    $this->getJson('/api/formforge/v1/form-routes/without_membership_slug')
        ->assertOk()
        ->assertJsonPath('meta.route_key', 'without_membership_slug')
        ->assertJsonMissing(['title' => 'Membership Form'])
        ->assertJsonFragment(['title' => 'General Form']);
});

it('keeps the public snapshot and submissions isolated during conditional draft writes', function (): void {
    $base = '/api/formforge/v1/forms';
    $draft = $this->postJson($base, ['title' => 'First', 'pages' => []])->assertCreated()->json('data');
    $url = $base . '/' . $draft['key'];
    $this->editing($draft['key'])->postJson("$url/publish")->assertUnprocessable();
    $this->editing($draft['key'])->patchJson($url, ['fields' => [['name' => 'name', 'type' => 'text']]])->assertOk();
    $live = $this->editing($draft['key'])->postJson("$url/publish")->assertOk()->json('data');
    $headers = ['If-Match' => $live['revision_id'], 'Idempotency-Key' => 'workspace-test'];
    $edit = $this->patchJson($url, ['title' => 'Second'], $headers)->assertOk()
        ->assertJsonPath('data.is_published', true)->assertJsonPath('data.has_unpublished_changes', true)->json('data');
    $this->patchJson($url, ['title' => 'Second'], $headers)->assertOk()->assertJsonPath('meta.replayed', true);
    $this->patchJson($url, ['title' => 'Stale'], ['If-Match' => $live['revision_id']])->assertConflict();
    $this->postJson("$url/publish", [], ['If-Match' => $live['revision_id']])->assertConflict();
    $this->editing($draft['key'])->patchJson($url, ['title' => 'Second'])->assertOk()->assertJsonPath('data.revision_id', $edit['revision_id']);
    $this->editing($draft['key'])->patchJson($url, ['title' => 'Third', 'category' => null])->assertOk()->assertJsonPath('data.version', $edit['version']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.title', 'First');
    $this->getJson("$url/published")->assertOk()->assertJsonPath('data.version', $live['version']);
    $this->getJson("$url/versions/".$edit['version'])->assertNotFound();
    $this->postJson("$url/submit", ['payload' => ['name' => 'Eve']])->assertCreated();
    $this->editing($draft['key'])->postJson("$url/publish")->assertOk()->assertJsonPath('data.title', 'Third');
    $this->assertDatabaseHas('formforge_submissions', ['form_key' => $draft['key'], 'form_version' => $live['version']]);
    $this->editing($draft['key'])->patchJson($url, ['restore_version' => $live['version']])->assertOk()->assertJsonPath('data.title', 'First');
    $this->getJson($url)->assertOk()->assertJsonPath('data.title', 'Third');
    $this->editing($draft['key'])->patchJson($url, ['discard_changes' => true])->assertOk()->assertJsonPath('data.has_unpublished_changes', false);
    $this->editing($draft['key'])->patchJson($url, ['pages' => []])->assertOk()->assertJsonCount(0, 'data.schema.fields');
    $this->editing($draft['key'])->postJson("$url/unpublish")->assertOk()->assertJsonPath('data.is_published', false);
    $this->getJson($url)->assertNotFound();
    $this->getJson("$url/versions/".$live['version'])->assertNotFound();
});

it('migrates immutable legacy rows without inferring publication from history', function (): void {
    $service = app(FormMutationService::class);
    $first = $service->create(['title' => 'Original']);
    $public = $service->publish($first->key);
    $private = $service->unpublish($first->key);
    $migration = require __DIR__ . '/../../database/migrations/2026_12_17_000019_add_workspace_to_formforge_forms.php';
    $migration->down();
    $migration->up();
    $url = '/api/formforge/v1/forms/' . $first->key;
    $this->getJson($url)->assertNotFound();
    $this->patchJson($url, ['title' => 'Unsafe'])->assertStatus(428);
    $this->patchJson($url, ['title' => 'New'], ['If-Match' => $private->revision_id])
        ->assertOk()->assertJsonPath('data.is_published', false)->assertJsonPath('data.form_uuid', $first->form_uuid);
    expect($private->fresh()->schema)->toBe($private->schema)
        ->and($public->fresh()->schema_hash)->toBe($public->schema_hash)
        ->and($first->fresh()->revision_id)->toBe($first->revision_id);
});

it('keeps public security and availability settings pinned to the live revision', function (): void {
    $create = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Published', 'auto_publish' => true,
        'fields' => [['name' => 'answer', 'type' => 'text']],
    ])->assertCreated()->json('data');
    $key = $create['key'];
    $url = "/api/formforge/v1/forms/$key";
    $this->editing($key)->patchJson($url, [
        'access_code' => 'draft-secret',
        'publish_at' => now()->addWeek()->toIso8601String(),
    ])->assertOk()->assertJsonPath('data.has_access_code', true);
    $this->getJson('/api/formforge/v1/forms?is_published=1')->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson("$url/versions")->assertOk()->assertJsonPath('data.versions', [$create['version']]);
    $this->getJson("$url/access")->assertOk()->assertJsonPath('data.required', false);
    $this->postJson("$url/submit", ['answer' => 'public'])->assertCreated();
    $this->editing($key)->postJson("$url/publish")->assertOk();
    $this->getJson("$url/access")->assertOk()->assertJsonPath('data.required', true);
    $this->getJson($url)->assertUnauthorized();
});

it('rejects a stale PHP submission and freezes the workspace after a confirmed response', function (): void {
    $service = app(FormMutationService::class);
    $key = $service->create(['title' => 'Original'])->key;
    $draft = $service->patch($key, ['title' => 'Before']);
    $stale = Form::get($key);
    $service->patch($key, ['title' => 'After']);
    expect(fn () => $stale->submit(['short_text' => 'old']))
        ->toThrow(\EvanSchleret\FormForge\Exceptions\FormConflictException::class);
    $this->assertDatabaseMissing('formforge_submissions', ['form_key' => $key]);
    $response = Form::get($key)->submit(['short_text' => 'current']);
    expect($draft->fresh()->is_workspace)->toBeFalse();
    $next = $service->patch($key, ['title' => 'Further edits']);
    expect($response->form_version)->toBe($draft->version)
        ->and($next->version)->not->toBe($draft->version)
        ->and($draft->fresh()->title)->toBe('After');
});

it('refuses stale conditional deletion before deleting the responses', function (): void {
    $form = $this->postJson('/api/formforge/v1/forms', ['title' => 'Public', 'auto_publish' => true])->assertCreated()->json('data');
    $url = '/api/formforge/v1/forms/' . $form['key'];
    $this->postJson("$url/submit", ['short_text' => 'keep'])->assertCreated();
    $headers = ['If-Match' => $form['revision_id']];
    $this->patchJson($url, ['title' => 'Draft'], $headers)->assertOk();
    $this->deleteJson($url, [], $headers)->assertConflict();
    $this->assertDatabaseHas('formforge_submissions', ['form_key' => $form['key']]);
    $this->getJson($url)->assertOk();
});

it('rejects malformed collections without clearing a working definition', function (): void {
    $form = $this->postJson('/api/formforge/v1/forms', ['title' => 'Original'])->assertCreated()->json('data');
    $key = $form['key'];
    foreach ([['pages' => [null]], ['pages' => [['fields' => 'invalid']]], ['fields' => ['name' => []]]] as $patch) {
        $this->editing($key)->patchJson("/api/formforge/v1/forms/$key", $patch)->assertUnprocessable();
    }
    $this->getJson("/api/formforge/v1/forms?key=$key")->assertJsonPath('data.data.0.revision_id', $form['revision_id']);
});

it('rechecks the public limit inside the submission transaction after an earlier availability check', function (): void {
    $definition = app(FormMutationService::class)->create(['title' => 'One seat', 'response_limit' => 1]);
    app(FormMutationService::class)->publish($definition->key);
    $form = Form::get($definition->key);
    request()->attributes->set('formforge.form', $form);
    $form->submit(['short_text' => 'first']);
    expect(fn () => $form->submit(['short_text' => 'second']))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    $this->assertDatabaseCount('formforge_submissions', 1);
});

it('keeps unconditional deletion available for legacy clients', function (): void {
    $definition = app(FormMutationService::class)->create(['title' => 'Legacy']);
    $this->deleteJson("/api/formforge/v1/forms/$definition->key")->assertSuccessful();
    expect($definition->fresh()->trashed())->toBeTrue();
});

it('preserves page identity on flat edits and rejects ambiguous layout replacement', function (): void {
    $form = $this->postJson('/api/formforge/v1/forms', [
        'title' => 'Layout',
        'pages' => [['page_key' => 'contact', 'title' => 'Contact', 'fields' => [['name' => 'answer', 'type' => 'text']]]],
    ])->assertCreated()->json('data');
    $key = $form['key'];
    $url = "/api/formforge/v1/forms/$key";
    $patch = ['fields' => [['name' => 'email', 'type' => 'text']]];
    $changed = $this->editing($key)->patchJson($url, $patch)->assertOk()
        ->assertJsonPath('data.schema.pages.0.page_key', 'contact')
        ->assertJsonPath('data.schema.pages.0.title', 'Contact')->json('data');
    $this->editing($key)->patchJson($url, $patch)->assertOk()->assertJsonPath('data.revision_id', $changed['revision_id']);
    $pages = $changed['schema']['pages'];
    $pages[] = ['page_key' => 'more', 'fields' => [['name' => 'extra', 'type' => 'text']]];
    $this->editing($key)->patchJson($url, ['pages' => $pages])->assertOk();
    $this->editing($key)->patchJson($url, $patch)->assertUnprocessable();
    $this->getJson("/api/formforge/v1/forms?key=$key")->assertJsonCount(2, 'data.data.0.schema.pages');
});

it('keeps attachments through rollback and removes them only after commit', function (): void {
    Storage::fake('local');
    $key = app(FormMutationService::class)->create(['title' => 'Files'])->key;
    $submission = Form::get($key)->submit(['short_text' => 'keep']);
    Storage::disk('local')->put('proof.txt', 'original');
    $submission->files()->create([
        'field_key' => 'proof', 'disk' => 'local', 'path' => 'proof.txt',
        'original_name' => 'proof.txt', 'stored_name' => 'proof.txt', 'mime_type' => 'text/plain',
    ]);
    $privacy = app(\EvanSchleret\FormForge\Submissions\SubmissionPrivacyService::class);
    \Illuminate\Support\Facades\DB::beginTransaction();
    try {
        expect($privacy->deleteResponsesForForm($key))->toBe(1);
        Storage::disk('local')->assertExists('proof.txt');
    } finally {
        \Illuminate\Support\Facades\DB::rollBack();
    }
    expect($submission->fresh()->files)->toHaveCount(1);
    Storage::disk('local')->assertExists('proof.txt');
    $this->deleteJson("/api/formforge/v1/forms/$key")->assertSuccessful();
    Storage::disk('local')->assertMissing('proof.txt');
});
