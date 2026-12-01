<?php

declare(strict_types=1);

namespace App\Modules\Decks\Http;

use App\Modules\Decks\Index\StandardIndex;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Serves the one Standard index file the browser and the server both read.
 * The hash is the ETag, so a rebuilt index is picked up on the next
 * revalidation and an unchanged one costs a 304.
 */
final class StandardIndexController
{
    private const MAX_AGE = 86400;

    public function __invoke(Request $request, StandardIndex $index): Response
    {
        abort_unless($index->exists(), 404);

        $response = new Response($index->json(), 200, ['Content-Type' => 'application/json']);
        $response->setEtag($index->meta()['hash']);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        $response->isNotModified($request);

        return $response;
    }
}
