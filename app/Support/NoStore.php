<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100891 — an export (PII or financial) is never kept by the browser or a
 * proxy cache. Set AFTER the response is built: Laravel's download() makes a
 * BinaryFileResponse that marks itself `public`, which a header passed to
 * the constructor does not undo.
 */
final class NoStore
{
    /**
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public static function apply(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
