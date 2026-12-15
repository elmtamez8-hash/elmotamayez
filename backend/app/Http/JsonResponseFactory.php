<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\ResponseFactory;

/**
 * `response()->json()` that writes Arabic as UTF-8 text.
 *
 * Laravel's default is no encoding flags, so every Arabic letter went out as a
 * six-byte `\u06XX` escape instead of its two UTF-8 bytes — on every title,
 * name, label and error message of an Arabic-only product. Every API Resource
 * (`ResourceResponse::toResponse()`), every controller and the 422 handler end
 * in this method, so one override covers them all without re-encoding a body.
 *
 * Only `JSON_UNESCAPED_UNICODE` is added: slashes stay escaped, and U+2028 /
 * U+2029 stay escaped too (that needs `JSON_UNESCAPED_LINE_TERMINATORS`, which
 * is deliberately absent). Bound in `AppServiceProvider::register()`.
 */
class JsonResponseFactory extends ResponseFactory
{
    /**
     * @param  mixed  $data
     * @param  int  $status
     * @param  array<string, mixed>  $headers
     * @param  int  $options
     */
    public function json($data = [], $status = 200, array $headers = [], $options = 0): JsonResponse
    {
        return parent::json($data, $status, $headers, $options | JSON_UNESCAPED_UNICODE);
    }
}
