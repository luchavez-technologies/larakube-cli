<?php

use Illuminate\Support\Str;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Path-pattern-keyed OpenBao fake. openBaoApi() sends every endpoint through
 * the package's two raw request classes, so the request class alone can't say
 * which path is hit: this matches the URL's path and query instead, e.g.
 * '*\/v1\/sys\/init' or '*\/database\/static-roles?list=true'.
 *
 * Give it to both RawRequest::class (no body) and RawBodyRequest::class (a
 * body) in Saloon::fake([...]) when a test's calls could be either shape.
 *
 * @param  array<string, MockResponse|array>  $patternResponses  fnmatch-style path pattern (e.g. '*\/v1\/sys\/init') => response
 * @param  MockResponse|array|null  $default  returned when no pattern matches — mirrors Http::fake()'s own empty-200 behavior for an unmatched request
 */
function openBaoFake(array $patternResponses, MockResponse|array|null $default = null): Closure
{
    return function (PendingRequest $pendingRequest) use ($patternResponses, $default) {
        $path = (string) preg_replace('#^[a-z]+://[^/]+#i', '', $pendingRequest->getUrl());

        foreach ($patternResponses as $pattern => $response) {
            if (Str::is($pattern, $path)) {
                return $response instanceof MockResponse ? $response : MockResponse::make($response);
            }
        }

        return $default instanceof MockResponse ? $default : MockResponse::make($default ?? []);
    };
}
