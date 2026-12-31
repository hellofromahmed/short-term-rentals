<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates what was sent in the body. A query string ends up in access logs, so it is not read.
 *
 * @mixin FormRequest
 */
trait ReadsBodyOnly
{
    /**
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }
}
