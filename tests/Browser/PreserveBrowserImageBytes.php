<?php

namespace Tests\Browser;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PreserveBrowserImageBytes
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof StreamedResponse) {
            return $response;
        }

        // The Pest server trims streamed response bodies, which can corrupt WebP bytes.
        ob_start();
        try {
            $response->sendContent();
            $content = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return new Response($content, $response->getStatusCode(), $response->headers->all());
    }
}
