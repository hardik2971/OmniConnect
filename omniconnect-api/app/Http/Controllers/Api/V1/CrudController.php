<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generic tenant-scoped CRUD. A resource controller sets $model and the rule methods;
 * override query()/beforeSave()/afterSave()/transform() for feature logic.
 *
 * index: ?page&per_page&search&sort&order + any key in $filterable as an exact filter.
 */
abstract class CrudController extends Controller
{
    /** @var class-string<Model> */
    protected string $model;

    /** Columns matched by ?search= (LIKE). */
    protected array $searchable = ['name'];

    /** Query params applied as exact where filters. */
    protected array $filterable = [];

    /** Columns allowed in ?sort=. */
    protected array $sortable = ['created_at', 'updated_at', 'name'];

    protected string $defaultSort = 'created_at';

    protected array $with = [];

    /** Columns returned by GET /names (id + label pickers). */
    protected string $nameColumn = 'name';

    abstract protected function storeRules(Request $request): array;

    protected function updateRules(Request $request, Model $record): array
    {
        return collect($this->storeRules($request))
            ->map(fn ($rule) => is_array($rule)
                ? array_values(array_filter($rule, fn ($r) => $r !== 'required'))
                : str_replace('required|', '', $rule))
            ->map(fn ($rule) => is_array($rule) ? array_merge(['sometimes'], $rule) : 'sometimes|'.$rule)
            ->all();
    }

    protected function query(Request $request): Builder
    {
        return $this->model::query()->with($this->with);
    }

    protected function transform(Model $record): mixed
    {
        return $record;
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        return $data;
    }

    protected function afterSave(Request $request, Model $record, bool $created): void
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->query($request);

        if (($search = trim((string) $request->query('search', ''))) !== '') {
            $query->where(function (Builder $q) use ($search) {
                foreach ($this->searchable as $column) {
                    $q->orWhere($column, 'like', "%{$search}%");
                }
            });
        }

        foreach ($this->filterable as $column) {
            if ($request->filled($column)) {
                $value = $request->query($column);
                is_array($value) ? $query->whereIn($column, $value) : $query->where($column, $value);
            }
        }

        $sort = in_array($request->query('sort'), $this->sortable, true) ? $request->query('sort') : $this->defaultSort;
        $order = strtolower((string) $request->query('order')) === 'asc' ? 'asc' : 'desc';
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        return ApiResponse::paginated(
            $query->orderBy($sort, $order)->paginate($perPage),
            'OK',
            fn ($r) => $this->transform($r)
        );
    }

    public function names(Request $request): JsonResponse
    {
        $rows = $this->model::query()
            ->select(['id', $this->nameColumn])
            ->orderBy($this->nameColumn)
            ->limit(1000)
            ->get();

        return ApiResponse::success($rows);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->transform($this->query($request)->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $record = new $this->model;
        $data = $this->beforeSave($request, $record, $request->validate($this->storeRules($request)));
        $record->fill($data)->save();
        $this->afterSave($request, $record, true);

        return ApiResponse::created($this->transform($record->fresh($this->with)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $record = $this->model::query()->findOrFail($id);
        $data = $this->beforeSave($request, $record, $request->validate($this->updateRules($request, $record)));
        $record->fill($data)->save();
        $this->afterSave($request, $record, false);

        return ApiResponse::success($this->transform($record->fresh($this->with)), 'Updated');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->model::query()->findOrFail($id)->delete();

        return ApiResponse::success(null, 'Deleted');
    }
}
