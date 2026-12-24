<?php

namespace App\Http\Middleware;

use Closure;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;
use Illuminate\Support\Facades\Log;
use App\Models\User;

class VerifyUserToken
{
    public function handle($request, Closure $next)
    {
        $token = $request->bearerToken();
        if (!$token) {
            return response()->json(['error' => 'Token not provided'], 401);
        }

        try {
            // parse & authenticate token
            $payloadUser = JWTAuth::setToken($token)->authenticate();
            if (!$payloadUser) {
                return response()->json(['error' => 'Token invalid or user not found'], 401);
            }

            // Optional: compare token dengan DB (single active token)
            $user = User::find($payloadUser->id);
            if (!$user) {
                return response()->json(['error' => 'User not found'], 401);
            }

            // if you store token in DB and want to enforce it:
            if ($user->jwt_token && $user->jwt_token !== $token) {
                return response()->json(['error' => 'Token invalid or expired. Please re-login.'], 401);
            }

            // share authenticated user
            auth()->setUser($user);

        } catch (JWTException $e) {
            Log::warning('JWT error: '.$e->getMessage());
            return response()->json(['error' => 'Token invalid or expired. Please re-login.'], 401);
        } catch (\Throwable $e) {
            Log::error('Auth failure: '.$e->getMessage());
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
