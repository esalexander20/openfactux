<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;

/**
 * CRUD for a model owned by the user's company: index (with ?q= search), store, update, soft delete.
 * Controllers declare MODEL, SEARCH (fields) and rules().
 */
trait CompanyScopedResource
{
    abstract protected function rules(Request $request): array;

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        return (static::MODEL)::where('company_id', $request->user()->company_id)
            ->where('activo', '!=', false)
            ->when($q !== '', function ($query) use ($q) {
                $re = '/'.preg_quote(mb_substr($q, 0, 50), '/').'/i'; // user text is escaped, never a raw regex
                $query->where(function ($w) use ($re) {
                    foreach (static::SEARCH as $field) {
                        $w->orWhere($field, 'regexp', $re);
                    }
                });
            })
            ->orderBy(static::ORDER, 'desc')
            ->limit(50)
            ->get();
    }

    public function show(Request $request, string $id)
    {
        return $this->find($request, $id);
    }

    public function store(Request $request)
    {
        $model = new (static::MODEL)($request->validate($this->rules($request)) + ['activo' => true]);
        $model->company_id = $request->user()->company_id;
        $model->save();

        return response()->json($model, 201);
    }

    public function update(Request $request, string $id)
    {
        $model = $this->find($request, $id);
        $model->update($request->validate($this->rules($request)));

        return $model;
    }

    public function destroy(Request $request, string $id)
    {
        $this->find($request, $id)->update(['activo' => false]);

        return response()->noContent();
    }

    private function find(Request $request, string $id)
    {
        return (static::MODEL)::where('_id', $id)->where('company_id', $request->user()->company_id)->firstOrFail();
    }
}
