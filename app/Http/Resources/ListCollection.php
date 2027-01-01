<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A page of resources.
 */
class ListCollection extends AnonymousResourceCollection
{
    /**
     * Leaves out `current_page_url`, which `simplePaginate()` adds to what `links` already says.
     *
     * @param  array<string, mixed>  $paginated
     * @param  array{links: array<string, mixed>, meta: array<string, mixed>}  $default
     * @return array{links: array<string, mixed>, meta: array<string, mixed>}
     */
    public function paginationInformation(Request $request, array $paginated, array $default): array
    {
        unset($default['meta']['current_page_url']);

        return $default;
    }
}
