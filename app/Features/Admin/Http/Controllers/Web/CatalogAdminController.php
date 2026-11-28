<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Features\Admin\Support\AdminAuditLogger;
use App\Features\Admin\Support\CatalogModules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
 * the JSON endpoints below and is applied by public/js/admin/catalog.js.
 */
final class CatalogAdminController
{
    private const PER_PAGE = [12, 24, 48];

    public function __construct(private readonly AdminAuditLogger $audit) {}

    public function index(Request $request, string $resource): View
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess();

        return view('admin.catalog.index', [
            'resource' => $resource,
            'definition' => CatalogModules::publicPayload($resource, $definition),
            'title' => $definition['label'],
            'admin' => Auth::guard('admin')->user(),
            'focus' => max(0, (int) $request->query('focus', 0)),
        ]);
    }

    public function data(Request $request, string $resource): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess();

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
        $this->authorizeAccess();
        abort_unless((bool) $definition['creatable'], 403, 'This catalog is read-only.');

        $data = $this->validated($request, $definition);

        /** @var Model $model */
        $model = $definition['model']::query()->create($data);
        $this->audit->log('catalog.'.$resource.'.created', $model, null, $model->only(array_keys($data)));

        return response()->json([
            'message' => $definition['label'].' record created.',
            'row' => $this->row($definition, $model->refresh()),
        ], 201);
    }

    public function update(Request $request, string $resource, int $record): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess();

        $model = $this->find($definition, $record);
        $data = $this->validated($request, $definition);
        $before = $model->only(array_keys($data));

        $model->fill($data)->save();
        $this->audit->log('catalog.'.$resource.'.updated', $model, $before, $model->only(array_keys($data)));

        return response()->json([
            'message' => 'Changes saved.',
            'row' => $this->row($definition, $model->refresh()),
        ]);
    }

    public function toggle(Request $request, string $resource, int $record): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess();

        $allowed = CatalogModules::togglesFor($definition['fields']);
        abort_if($allowed === [], 403, 'This catalog has no quick switches.');

        $payload = $request->validate([
            'attribute' => ['required', 'string', 'in:'.implode(',', $allowed)],
            'value' => ['required', 'boolean'],
        ]);

        $model = $this->find($definition, $record);
        $attribute = (string) $payload['attribute'];
        $before = $model->only([$attribute]);

        $model->setAttribute($attribute, (bool) $payload['value'])->save();
        $this->audit->log('catalog.'.$resource.'.toggled', $model, $before, $model->only([$attribute]));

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
        $this->authorizeAccess();
        abort_unless((bool) $definition['deletable'], 403, 'This catalog does not allow deletion.');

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

        $this->audit->log('catalog.'.$resource.'.deleted', $model, $before, null);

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
        abort_unless(CatalogModules::has($resource), 404);

        return CatalogModules::get($resource);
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
            'values' => CatalogModules::valuesFor($model, $definition['fields']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $definition): array
    {
        $fields = (array) $definition['fields'];
        $input = CatalogModules::normaliseInput($request->all(), $fields);

        $validator = Validator::make($input, CatalogModules::rulesFor($fields));

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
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

    private function authorizeAccess(): void
    {
        $role = (string) (Auth::guard('admin')->user()?->role ?? '');
        abort_unless(in_array($role, CatalogModules::ROLES, true), 403);
    }
}
