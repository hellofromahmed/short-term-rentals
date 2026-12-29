<?php

namespace App\Http\Resources;

use App\Models\Property;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The host's address is never sent back, only whether there is one.
 *
 * @mixin Property
 */
class PropertyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'has_email' => $this->email !== null,
            'feeds_count' => $this->whenCounted('feeds'),
            'checks_paused_at' => $this->checks_paused_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    protected static function newCollection($resource): ListCollection
    {
        return new ListCollection($resource, static::class);
    }
}
