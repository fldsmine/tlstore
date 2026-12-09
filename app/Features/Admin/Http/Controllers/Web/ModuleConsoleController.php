<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Support\Uploads;
use App\Features\Admin\Support\AdminAuditLogger;
use App\Features\Admin\Support\ModuleConsoles;
use App\Features\Admin\Support\ProofPreview;
use App\Models\SponsoredTaskSubmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    /** Files written by this request, deleted again if the save fails. */
    private array $newUploads = [];

    /** Files replaced or removed by this request, deleted once the row saves. */
    private array $staleUploads = [];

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
            $model = DB::transaction(function () use ($definition, $data): Model {
                /** @var Model $created */
                $created = $definition['model']::query()->create($data);
                if (isset($definition['after_save'])) {
                    ($definition['after_save'])($created, $data);
                }

                return $created;
            });
        } catch (QueryException) {
            $this->discardUploads();

            return $this->duplicateResponse();
        }

        $this->commitUploads();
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
        abort_unless((bool) ($definition['editable'] ?? true), 403, 'This console is read-only.');

        $model = $this->find($definition, $record);

        $blocker = isset($definition['update_blocker']) ? ($definition['update_blocker'])($model) : null;
        if (is_string($blocker) && $blocker !== '') {
            return response()->json(['message' => $blocker], 409);
        }

        $data = $this->validated($request, $definition, (int) $model->getKey(), $model);
        $before = $model->only(array_keys($data));

        try {
            DB::transaction(function () use ($model, $data, $definition): void {
                $model->fill($data)->save();
                if (isset($definition['after_save'])) {
                    ($definition['after_save'])($model, $data);
                }
            });
        } catch (QueryException) {
            $this->discardUploads();

            return $this->duplicateResponse();
        }

        $this->commitUploads();
        $this->audit->log('console.'.$resource.'.updated', $model, $before, $model->only(array_keys($data)));

        return response()->json([
            'message' => 'Changes saved.',
            'row' => $this->row($definition, $model->refresh()),
        ]);
    }

    /**
     * Stream a sponsored task proof to the console.
     *
     * A member's proof is uploaded to the private disk
     * (`storage/app/private/sponsored-task-proofs/...`), which the web server
     * does not expose: `/storage/...` is only the *public* disk. Building the
     * preview URL with `Media::url()` therefore produced a 404 and the console
     * showed a broken image. Here the file is found on whichever upload disk
     * holds it and streamed back inline — `?download=1` saves it instead.
     */
    public function sponsoredProof(Request $request, int $submission): StreamedResponse
    {
        $this->authorizeAccess();

        $path = SponsoredTaskSubmission::query()->findOrFail($submission)->proof_path;
        $disk = ProofPreview::disk($path);
        $path = ProofPreview::path($path);

        abort_if($disk === null || $path === '', 404);

        $storage = Storage::disk($disk);
        $headers = ['Cache-Control' => 'private, max-age=60'];

        return $request->boolean('download')
            ? $storage->download($path, null, $headers)
            : $storage->response($path, null, $headers);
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

        // Switches whose state is worth spelling out get their own sentence;
        // the rest fall back to a plain on/off toast.
        $on = (bool) $model->getAttribute($attribute);
        $message = match ($attribute) {
            'featured' => $on ? 'Now featured.' : 'Removed from featured.',
            default => $on ? 'Switched on.' : 'Switched off.',
        };

        return response()->json([
            'message' => $message,
            'row' => $this->row($definition, $model->refresh()),
            'stats' => ($definition['stats'])(),
        ]);
    }

    /**
     * Listing-page actions that set one of several values — a package's
     * availability, for instance. The definition names the column, the allowed
     * values and the toast each value deserves; consoles.js renders the control
     * from the card and posts here.
     */
    public function action(Request $request, string $resource, int $record): JsonResponse
    {
        $definition = $this->definition($resource);
        $this->authorizeAccess($definition);

        $actions = (array) ($definition['actions'] ?? []);
        abort_if($actions === [], 403, 'This console has no quick actions.');

        $payload = $request->validate([
            'action' => ['required', 'string', 'in:'.implode(',', array_keys($actions))],
            'value' => ['required', 'string'],
            // Only the rich dialog sends a note; a plain choice does not.
            'reason' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);

        /** @var array<string, mixed> $action */
        $action = (array) $actions[$payload['action']];
        $options = array_map(static fn ($value): string => (string) $value, (array) ($action['options'] ?? []));

        if (! in_array($payload['value'], $options, true)) {
            throw ValidationException::withMessages([
                'value' => 'That is not one of the options this action offers.',
            ]);
        }

        $model = $this->find($definition, $record);

        $blocker = isset($definition['update_blocker']) ? ($definition['update_blocker'])($model) : null;
        if (is_string($blocker) && $blocker !== '') {
            return response()->json(['message' => $blocker], 409);
        }

        // Some actions are more than a column write. When a definition brings
        // its own handler — a sponsored-task verdict has to pay a wallet,
        // notify the member and audit itself — the handler runs instead, and
        // the card is re-read from the database afterwards.
        if (isset($action['handler'])) {
            $reason = isset($payload['reason']) && $payload['reason'] !== null
                ? (string) $payload['reason']
                : null;

            $message = (string) ($action['handler'])(
                $model,
                (string) $payload['value'],
                $reason,
                Auth::guard('admin')->user(),
            );

            // Re-read through the definition's own query so the card is built
            // with exactly the relations and counts the listing uses.
            $fresh = ($definition['query']())->whereKey($model->getKey())->first() ?? $model->refresh();

            return response()->json([
                'message' => $message,
                'row' => $this->row($definition, $fresh),
                'stats' => ($definition['stats'])(),
            ]);
        }

        $column = (string) $action['column'];
        $before = $model->only([$column]);
        $model->setAttribute($column, $payload['value'])->save();
        $this->audit->log('console.'.$resource.'.'.$payload['action'], $model, $before, $model->only([$column]));

        return response()->json([
            'message' => (string) (($action['messages'] ?? [])[$payload['value']] ?? 'Updated.'),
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
            // A model may veto its own deletion (`deleting` listener); the
            // console must say so instead of claiming the record is gone.
            if ($model->delete() === false) {
                return response()->json([
                    'message' => 'This record keeps data that is still in use, so it cannot be deleted.',
                ], 409);
            }
        } catch (QueryException) {
            return response()->json([
                'message' => 'This record is referenced by other data, so it cannot be deleted. Disable it instead.',
            ], 409);
        }

        // A deleted release takes its uploaded build with it (the admin API
        // does the same), so no orphaned APKs stay on the public disk.
        foreach (ModuleConsoles::fileFieldsFor((array) $definition['fields']) as $field) {
            $path = $model->getAttribute((string) ($field['column'] ?? $field['name']));
            if (is_string($path) && trim($path) !== '') {
                $this->staleUploads[] = [(string) ($field['disk'] ?? 'public'), $path];
            }
        }
        $this->commitUploads();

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
            if (isset($definition['search_scope'])) {
                // A member's name is not a column on the submissions table,
                // so some consoles bring their own clause instead of a list
                // of column names.
                ($definition['search_scope'])($query, $filters['q']);
            } else {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filters['q']).'%';
                $columns = (array) $definition['search'];

                $query->where(function (Builder $nested) use ($columns, $term): void {
                    foreach ($columns as $column) {
                        $nested->orWhere($column, 'like', $term);
                    }
                });
            }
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
    private function validated(Request $request, array $definition, ?int $ignoreId = null, ?Model $existing = null): array
    {
        // Fields flagged create-only (an immutable key, for instance) are not
        // part of an edit payload: they are neither required nor accepted.
        $fields = array_values(array_filter(
            (array) $definition['fields'],
            static fn (array $field): bool => $ignoreId === null || empty($field['createOnly']),
        ));
        $input = ModuleConsoles::normaliseInput($request->all(), $fields);
        $uploads = ModuleConsoles::fileFieldsFor($fields);

        // File fields carry the upload plus a "remove the attached file" flag.
        // `normaliseInput()` keeps declared column names only, so both are added
        // back here before validation sees them.
        foreach ($uploads as $name => $field) {
            $flag = ModuleConsoles::removalFlagFor($field);
            $input[$flag] = $request->boolean($flag);

            if ($request->hasFile($name)) {
                $input[$name] = $request->file($name);
            }
        }

        // Unique rules carry a {ignore} placeholder so an edit ignores itself.
        $rules = array_map(static fn (array $set): array => array_map(
            static fn (string $rule): string => str_replace('{ignore}', $ignoreId === null ? 'NULL' : (string) $ignoreId, $rule),
            $set,
        ), ModuleConsoles::rulesFor($fields));

        foreach ($uploads as $name => $field) {
            $rules[$name] ??= ['nullable', 'file', 'max:204800'];
            $rules[ModuleConsoles::removalFlagFor($field)] = ['sometimes', 'boolean'];
        }

        $validator = Validator::make($input, $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $data = ModuleConsoles::castValidated($validator->validated(), $fields);

        // Definitions may post-process their values (typed answer payloads, a
        // derived settings column) and raise 422s of their own. The record being
        // edited is passed along so untouched columns can be preserved.
        if (isset($definition['prepare'])) {
            $data = ($definition['prepare'])($data, $existing);
        }

        return $this->applyUploads($request, $uploads, $data, $existing);
    }

    /**
     * Move the posted files onto their disk and point the owning column at them.
     *
     * The upload itself is never a column: a `file` field writes into its
     * `column` (`apk` -> `direct_download_path`). A replacement remembers the
     * previous path, and so does the removal flag, but neither is deleted until
     * the row has actually saved — a failed write must not leave the database
     * pointing at a file that is already gone.
     *
     * @param  array<string, array<string, mixed>>  $uploads
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyUploads(Request $request, array $uploads, array $data, ?Model $existing): array
    {
        foreach ($uploads as $name => $field) {
            $column = (string) ($field['column'] ?? $name);
            $disk = (string) ($field['disk'] ?? 'public');
            $flag = ModuleConsoles::removalFlagFor($field);
            $previous = $existing?->getAttribute($column);

            unset($data[$name], $data[$flag]);

            if ($request->hasFile($name)) {
                $directory = trim((string) ($field['directory'] ?? 'uploads'), '/');
                // A field that declares an `extension` (the APK) is stored under
                // that name: `store()` would name the file after the sniffed MIME
                // type, and an APK that sniffs as a ZIP would land as `*.zip`.
                $extension = is_string($field['extension'] ?? null) ? trim($field['extension']) : '';

                try {
                    $path = $extension !== ''
                        ? Uploads::storeWithExtension($request->file($name), $extension, $directory, $disk)
                        : $request->file($name)->store($directory, $disk);
                } catch (\Throwable) {
                    $path = null;
                }

                if (! is_string($path) || $path === '') {
                    throw ValidationException::withMessages([$name => 'That file could not be stored. Try again.']);
                }

                $data[$column] = $path;
                $this->newUploads[] = [$disk, $path];

                if (is_string($previous) && $previous !== '' && $previous !== $path) {
                    $this->staleUploads[] = [$disk, $previous];
                }

                continue;
            }

            if ($request->boolean($flag)) {
                $data[$column] = null;

                if (is_string($previous) && $previous !== '') {
                    $this->staleUploads[] = [$disk, $previous];
                }
            }
        }

        return $data;
    }

    /** Delete the files this request made obsolete now that the row has saved. */
    private function commitUploads(): void
    {
        foreach ($this->staleUploads as $upload) {
            $this->deleteFile($upload[0], $upload[1]);
        }

        $this->staleUploads = [];
        $this->newUploads = [];
    }

    /** The save failed: drop the files just written and keep the old ones. */
    private function discardUploads(): void
    {
        foreach ($this->newUploads as $upload) {
            $this->deleteFile($upload[0], $upload[1]);
        }

        $this->newUploads = [];
        $this->staleUploads = [];
    }

    private function deleteFile(string $disk, string $path): void
    {
        try {
            Storage::disk($disk)->delete($path);
        } catch (\Throwable) {
            // Already gone, or the disk is read-only: the row no longer points
            // at the file either way, so this is not worth failing a save for.
        }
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
