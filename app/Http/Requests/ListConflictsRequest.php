<?php

namespace App\Http\Requests;

class ListConflictsRequest extends ListRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'status' => ['sometimes', 'required', 'string', 'in:open,resolved,all']];
    }
}
