<?php

declare(strict_types=1);

namespace EvanSchleret\FormForge\Http\Controllers;

use EvanSchleret\FormForge\FormInstance;
use EvanSchleret\FormForge\FormManager;
use EvanSchleret\FormForge\Support\FormSchemaLayout;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FormResolveController
{
    public function resolveLatest(Request $request, FormManager $forms): JsonResponse
    {
        $key = $this->routeRequired($request, 'key');
        $version = $request->input('version');

        if (! is_string($version) || trim($version) === '') {
            $version = null;
        }

        return $this->resolve($request, $forms, $key, $version);
    }

    public function resolveVersion(Request $request, FormManager $forms): JsonResponse
    {
        $key = $this->routeRequired($request, 'key');
        $version = $this->routeRequired($request, 'version');

        return $this->resolve($request, $forms, $key, $version);
    }

    public function validateFieldLatest(Request $request, FormManager $forms): JsonResponse
    {
        $key = $this->routeRequired($request, 'key');
        $version = $request->input('version');

        if (! is_string($version) || trim($version) === '') {
            $version = null;
        }

        return $this->validateField($request, $forms, $key, $version);
    }

    public function validateFieldVersion(Request $request, FormManager $forms): JsonResponse
    {
        $key = $this->routeRequired($request, 'key');
        $version = $this->routeRequired($request, 'version');

        return $this->validateField($request, $forms, $key, $version);
    }

    private function resolve(Request $request, FormManager $forms, string $key, ?string $version): JsonResponse
    {
        if (! $this->isResolveEnabled()) {
            throw new NotFoundHttpException(trans('formforge::messages.resolve_form_schema_not_found'));
        }

        $form = $request->attributes->get('formforge.form');

        if (! $form instanceof FormInstance || $form->key() !== $key || ($version !== null && $form->version() !== $version)) {
            $form = $forms->get($key, $version);
        }

        $payload = $request->input('payload');

        if (! is_array($payload)) {
            $payload = [];
        }

        $debug = $request->boolean('debug');
        $resolved = FormSchemaLayout::resolve($form->toArray(), $payload, $debug);

        return response()->json([
            'data' => [
                'schema' => $resolved,
            ],
        ]);
    }

    private function validateField(Request $request, FormManager $forms, string $key, ?string $version): JsonResponse
    {
        $field = trim((string) $request->input('field', ''));
        $value = $request->input('value');

        if ($field === '') {
            throw ValidationException::withMessages([
                'field' => [trans('formforge::messages.field_required')],
            ]);
        }

        $form = $request->attributes->get('formforge.form');
        $result = $form instanceof FormInstance
            ? $form->validateField($field, $value)
            : $forms->validateField($key, $field, $value, $version);

        return response()->json([
            'data' => [
                'field' => $field,
                'valid' => (bool) ($result['valid'] ?? false),
                'errors' => $result['errors'] ?? [],
                'validated' => $result['validated'] ?? [],
            ],
        ]);
    }

    private function isResolveEnabled(): bool
    {
        $environments = config('formforge.http.resolve.enabled_environments', ['local', 'testing']);

        if (! is_array($environments) || $environments === []) {
            return false;
        }

        $environments = array_values(array_filter(array_map(static fn (mixed $value): string => trim((string) $value), $environments), static fn (string $value): bool => $value !== ''));

        if ($environments === []) {
            return false;
        }

        return app()->environment($environments);
    }

    private function routeRequired(Request $request, string $name): string
    {
        $attribute = $request->attributes->get('formforge.route.' . $name);

        if (is_scalar($attribute)) {
            $resolved = trim((string) $attribute);

            if ($resolved !== '') {
                return $resolved;
            }
        }

        $value = $request->route($name);

        if (! is_scalar($value)) {
            throw new NotFoundHttpException(trans('formforge::messages.route_param_required', ['name' => $name]));
        }

        $resolved = trim((string) $value);

        if ($resolved === '') {
            throw new NotFoundHttpException(trans('formforge::messages.route_param_required', ['name' => $name]));
        }

        return $resolved;
    }
}
