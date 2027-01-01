<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validates what was sent in the body. A query string ends up in access logs, so it is not read.
 * A multipart body is refused: PHP applies a cut-off one as if it were complete.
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

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $error = $this->bodyError();

                if ($error !== null) {
                    $validator->errors()->add('body', $error);
                }
            },
        ];
    }

    /**
     * Why the body as a whole is refused, or null. Not private, so that a request can replace it.
     */
    protected function bodyError(): ?string
    {
        return $this->isMultipart() ? 'Send a JSON or urlencoded body, not multipart.' : null;
    }

    protected function isMultipart(): bool
    {
        return str_starts_with(strtolower((string) $this->header('Content-Type')), 'multipart/');
    }
}
