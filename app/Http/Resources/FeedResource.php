<?php

namespace App\Http\Resources;

use App\Models\Feed;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Neither the link nor its hash. `last_error` holds messages defined by the app only.
 *
 * @mixin Feed
 */
class FeedResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'property_id' => $this->property_id,
            'last_synced_at' => $this->last_synced_at,
            'last_error' => $this->last_error,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    protected static function newCollection($resource): ListCollection
    {
        return new ListCollection($resource, static::class);
    }
}
