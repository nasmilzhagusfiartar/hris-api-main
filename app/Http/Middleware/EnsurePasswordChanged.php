<?php

namespace App\Http\Middleware;

use App\Helpers\ResponseHelper;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public const MESSAGE = 'You must change your password before accessing other resources.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if ($user->must_change_password) {
            return ResponseHelper::jsonResponse(
                false,
                self::MESSAGE,
                ['must_change_password' => true],
                403
            );
        }

        return $next($request);
    }
}
