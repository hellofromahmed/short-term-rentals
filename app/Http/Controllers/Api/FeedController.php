<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\FeedLinkRequest;
use App\Http\Requests\ListRequest;
use App\Http\Resources\FeedResource;
use App\Http\Resources\ListCollection;
use App\Ical\FeedLinkReplacer;
use App\Models\Feed;
use App\Models\Property;
use App\Rules\FeedLinkRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeedController extends Controller
{
    public function index(ListRequest $request, Property $property): ListCollection
    {
        // The link is not needed, so it is not loaded.
        return FeedResource::collection($property->feeds()->orderBy('feeds.id')->simplePaginate(
            50,
            ['id', 'property_id', 'last_synced_at', 'last_error', 'created_at', 'updated_at'],
        ));
    }

    public function store(FeedLinkRequest $request, Property $property): FeedResource
    {
        try {
            // Through the model, so the link is encrypted.
            $feed = $property->feeds()->create(['url' => $request->validated('url')]);
        } catch (UniqueConstraintViolationException) {
            // Another request added it after the check.
            throw $this->duplicate();
        }

        return new FeedResource($feed);
    }

    public function show(Feed $feed): FeedResource
    {
        return new FeedResource($feed);
    }

    public function update(FeedLinkRequest $request, Feed $feed, FeedLinkReplacer $replacer): FeedResource
    {
        try {
            abort_unless($replacer->replace($feed->id, $request->validated('url')), 404);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate();
        }

        return new FeedResource($feed->refresh());
    }

    /**
     * The database deletes the bookings and their conflicts with the feed.
     */
    public function destroy(Feed $feed): Response
    {
        // One delete is atomic already. The transaction is there to retry it after a deadlock.
        DB::transaction(fn () => $feed->delete(), attempts: 3);

        return response()->noContent();
    }

    private function duplicate(): ValidationException
    {
        return ValidationException::withMessages(['url' => FeedLinkRules::DUPLICATE]);
    }
}
