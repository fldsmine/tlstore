<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Features\Admin\Support\AdminAuditLogger;
use App\Features\Admin\Support\ModuleConsoles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Dedicated consoles for the four catalog modules that the generic module CRUD
 * could not express: apps, ads, subscription plans and package add-ons.
 *
 * The index renders a single shell; every table interaction (search, filters,
 * sorting, pagination, inline toggles, create, edit and delete) goes through
 * the JSON endpoints below and is applied by public/js/admin/consoles.js.
 */
final class ModuleConsoleController
{
    private const PER_PAGE = [12, 24, 48];

    public function __construct(private readonly AdminAuditLogger $audit) {}

    public function index(Request $request, string $resource): View
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);

        return view('admin.consoles.index', [
            'resource' => $resource,
            'definition' => ModuleConsoles::publicPayload($resource, $definition),
            'title' => $definition['label'],
            'admin' => Auth::guard('admin')->user(),
            'focus' => max(0, (int) $request->query('focus', 0)),
        ]);
    }

    public function data(Request $request, string $resource): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);

        $filters = $this->filters($request, $definition);
        $perPage = (int) $request->query('per_page', self::PER_PAGE[0]);
        $perPage = in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0];
        $page = max(1, (int) $request->query('page', 1));

        $paginator = $this->query($definition, $filters)
            ->paginate($perPage, ['*'], 'page', $page)
            ->withQueryString();

        $items = [];
        foreach ($paginator->items() as $model) {
            $items[] = $this->row($definition, $model);
        }

        $focus = null;
        $focusId = (int) $request->query('focus', 0);
        if ($focusId > 0) {
            /** @var Model|null $focusModel */
            $focusModel = ($definition['query'])()->whereKey($focusId)->first();
            if ($focusModel instanceof Model) {
                $focus = $this->row($definition, $focusModel);
            }
        }

        return response()->json([
            'resource' => $resource,
            'items' => $items,
            'focus' => $focus,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'stats' => ($definition['stats'])(),
            'filters' => $filters,
        ]);
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);
        abort_unless((bool) $definition['creatable'], 403, 'This console is read-only.');

        $data = $this->validated($request, $definition);

        try {
            /** @var Model $model */
            $model = $definition['model']::query()->create($data);
        } catch (QueryException) {
            return $this->duplicateResponse();
        }

        $this->audit->log('console.'.$resource.'.created', $model, null, $model->only(array_keys($data)));

        return response()->json([
            'message' => $definition['label'].' record created.',
            'row' => $this->row($definition, $model->refresh()),
        ], 201);
    }

    public function update(Request $request, string $resource, int $record): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);

        $model = $this->find($definition, $record);

        $blocker = isset($definition['update_blocker']) ? ($definition['update_blocker'])($model) : null;
        if (is_string($blocker) && $blocker !== '') {
            return response()->json(['message' => $blocker], 409);
        }

        $data = $this->validated($request, $definition, (int) $model->getKey());
        $before = $model->only(array_keys($data));

        try {
            $model->fill($data)->save();
        } catch (QueryException) {
            return $this->duplicateResponse();
        }

        $this->audit->log('console.'.$resource.'.updated', $model, $before, $model->only(array_keys($data)));

        return response()->json([
            'message' => 'Changes saved.',
            'row' => $this->row($definition, $model->refresh()),
        ]);
    }

    public function toggle(Request $request, string $resource, int $record): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);

        $allowed = ModuleConsoles::togglesFor($definition['fields']);
        abort_if($allowed === [], 403, 'This console has no quick switches.');

        $payload = $request->validate([
            'attribute' => ['required', 'string', 'in:'.implode(',', $allowed)],
            'value' => ['required', 'boolean'],
        ]);

        $model = $this->find($definition, $record);

        $blocker = isset($definition['update_blocker']) ? ($definition['update_blocker'])($model) : null;
        if (is_string($blocker) && $blocker !== '') {
            return response()->json(['message' => $blocker], 409);
        }

        $attribute = (string) $payload['attribute'];
        $before = $model->only([$attribute]);

        $model->setAttribute($attribute, (bool) $payload['value'])->save();
        $this->audit->log('console.'.$resource.'.toggled', $model, $before, $model->only([$attribute]));

        return response()->json([
            'message' => $attribute === 'featured'
                ? ($model->getAttribute($attribute) ? 'Now featured.' : 'Removed from featured.')
                : ($model->getAttribute($attribute) ? 'Switched on.' : 'Switched off.'),
            'row' => $this->row($definition, $model->refresh()),
            'stats' => ($definition['stats'])(),
        ]);
    }

    public function destroy(string $resource, int $record): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);
        abort_unless((bool) $definition['deletable'], 403, 'This console does not allow deletion.');

        $model = $this->find($definition, $record);

        $blocker = isset($definition['delete_blocker']) ? ($definition['delete_blocker'])($model) : null;
        if (is_string($blocker) && $blocker !== '') {
            return response()->json(['message' => $blocker], 409);
        }

        $before = $model->getAttributes();

        try {
            $model->delete();
        } catch (QueryException) {
            return response()->json([
                'message' => 'This record is referenced by other data, so it cannot be deleted. Disable it instead.',
            ], 409);
        }

        $this->audit->log('console.'.$resource.'.deleted', $model, $before, null);

        return response()->json([
            'message' => 'Record deleted.',
            'stats' => ($definition['stats'])(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function definition(string $resource): array
    {
        abort_unless(ModuleConsoles::has($resource), 404);

        return ModuleConsoles::get($resource);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, string>
     */
    private function filters(Request $request, array $definition): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'sort' => (string) $request->query('sort', $definition['default_sort']),
        ];

        if (! array_key_exists($filters['sort'], $definition['sorts'])) {
            $filters['sort'] = $definition['default_sort'];
        }

        foreach ($definition['filters'] as $filter) {
            $value = (string) $request->query((string) $filter['key'], '');
            $filters[(string) $filter['key']] = isset($filter['options'][$value]) ? $value : '';
        }

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, string>  $filters
     */
    private function query(array $definition, array $filters): Builder
    {
        /** @var Builder $query */
        $query = ($definition['query'])();
        ($definition['apply'])($query, $filters);

        if ($filters['q'] !== '') {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filters['q']).'%';
            $columns = (array) $definition['search'];

            $query->where(function (Builder $nested) use ($columns, $term): void {
                foreach ($columns as $column) {
                    $nested->orWhere($column, 'like', $term);
                }
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function row(array $definition, Model $model): array
    {
        $card = ($definition['card'])($model);

        return array_merge($card, [
            'id' => (int) $model->getKey(),
            'values' => ModuleConsoles::valuesFor($model, $definition['fields']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $definition, ?int $ignoreId = null): array
    {
        $fields = (array) $definition['fields'];
        $input = ModuleConsoles::normaliseInput($request->all(), $fields);

        // Unique rules carry a {ignore} placeholder so an edit ignores itself.
        $rules = array_map(static fn (array $set): array => array_map(
            static fn (string $rule): string => str_replace('{ignore}', $ignoreId === null ? 'NULL' : (string) $ignoreId, $rule),
            $set,
        ), ModuleConsoles::rulesFor($fields));

        $validator = Validator::make($input, $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return ModuleConsoles::castValidated($validator->validated(), $fields);
    }

    private function duplicateResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'That key, level or build number is already in use. Pick a different value.',
        ], 422);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function find(array $definition, int $id): Model
    {
        /** @var Model|null $model */
        $model = $definition['model']::query()->find($id);
        abort_unless($model instanceof Model, 404);

        return $model;
    }

    /**
     * @param  array<string, mixed>|null  $definition
     */
    private function authorizeAccess(?array $definition = null): void
    {
        $role = Auth::guard('admin')->user()?->role;
        $area = is_array($definition) && isset($definition['area']) ? (string) $definition['area'] : 'content';

        abort_unless(AdminPermissions::allows($role, $area), 403);
    }
}
