<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Authorization\Permissions;
use App\Flow\CatalogAreas;
use App\Http\Controllers\Api\V1\ApiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CatalogAreaController extends ApiController
{
    public function index(CatalogAreas $areas)
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json($areas->summary());
    }

    public function flows(string $area, CatalogAreas $areas)
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json($areas->inspect($area));
    }

    public function destroy(Request $request, string $area, CatalogAreas $areas)
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $input = $request->validate(['snapshot' => ['required', 'string', 'size:64'], 'destination' => ['present', 'nullable', 'string', 'max:40']]);

        return response()->json($areas->change($area, $input, $this->user(), true));
    }

    public function update(Request $request, string $area, CatalogAreas $areas)
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $input = $request->validate(['snapshot' => ['required', 'string', 'size:64'], 'name' => ['required', 'string', 'max:40']]);

        return response()->json($areas->change($area, $input, $this->user(), false));
    }
}
