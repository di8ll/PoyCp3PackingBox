<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SwaggerBasicAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $username = (string) config('swagger_auth.username');
        $password = (string) config('swagger_auth.password');

        $valid = $username !== ''
            && $password !== ''
            && hash_equals($username, (string) $request->getUser())
            && hash_equals($password, (string) $request->getPassword());

        if (!$valid) {
            return response('Unauthorized', 401, [
                'WWW-Authenticate' => 'Basic realm="Packing API Documentation"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return $next($request);
    }
}