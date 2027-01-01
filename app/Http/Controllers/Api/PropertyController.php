<?php

namespace App\Http\Controllers\Api;

use App\Conflicts\PropertyUpdater;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListRequest;
use App\Http\Requests\StorePropertyRequest;
use App\Http\Requests\UpdatePropertyRequest;
use App\Http\Resources\ListCollection;
use App\Http\Resources\PropertyResource;
use App\Models\Property;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PropertyController extends Controller
{
    public function index(ListRequest $request): ListCollection
    {
        return PropertyResource::collection(
            Property::query()->withCount('feeds')->orderBy('properties.id')->simplePaginate(50),
        );
    }

    public function store(StorePropertyRequest $request): PropertyResource
    {
        $property = Property::create($request->validated());

        return new PropertyResource($property->loadCount('feeds'));
    }

    public function show(Property $property): PropertyResource
    {
        return new PropertyResource($property->loadCount('feeds'));
    }

    public function update(
        UpdatePropertyRequest $request,
        Property $property,
        PropertyUpdater $updater,
    ): PropertyResource {
        abort_unless($updater->update($property->id, $request->validated()), 404);

        return new PropertyResource($property->refresh()->loadCount('feeds'));
    }

    /**
     * The database deletes the feeds, their bookings and the conflicts with the property.
     */
    public function destroy(Property $property): Response
    {
        // One delete is atomic already. The transaction is there to retry it after a deadlock.
        DB::transaction(fn () => $property->delete(), attempts: 3);

        return response()->noContent();
    }
}
