<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every /api request is answered in JSON, whatever the client sent in Accept:
 * guests get 401 JSON instead of a redirect to a login route that does not exist (500),
 * and a body that claims to be JSON but cannot be parsed is rejected with 400.
 */
class EnsureJsonApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        if ($request->headers->has('Accept-Language')) {
            $locale = $request->getPreferredLanguage(['en', 'ar']);
            if ($locale) {
                app()->setLocale($locale);
            }
        }

        if ($request->isJson() && trim((string) $request->getContent()) !== '') {
            json_decode((string) $request->getContent());
            if (json_last_error() !== JSON_ERROR_NONE) {
                return response()->json([
                    'message' => 'Malformed JSON: the request body could not be parsed.',
                ], 400);
            }
        }

        return $next($request);
    }
}
