<?php

namespace App\Helpers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class ResponseHelper
{
    public const GENERIC_SERVER_ERROR = 'Something went wrong. Please try again later.';

    public static function generateErrorRef(): string
    {
        return 'ERR-'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }

    public static function jsonResponse($success, $message, $data, $statusCode): JsonResponse
    {
        if ($statusCode >= 500 && $statusCode !== 503) {
            $errorRef = self::generateErrorRef();

            Log::error((string) $message, [
                'error_ref' => $errorRef,
                'user_id' => auth()->id(),
                'method' => request()?->method(),
                'endpoint' => request()?->fullUrl(),
                'status_code' => $statusCode,
            ]);

            return response()->json([
                'success' => false,
                'message' => self::GENERIC_SERVER_ERROR,
                'error_ref' => $errorRef,
                'data' => null,
            ], $statusCode);
        }

        return response()->json([
            'success' => $success,
            'message' => $message,
            'data' => $data,
        ], $statusCode);
    }

    public static function serverError(Throwable $e, string $debugPrefix = ''): JsonResponse
    {
        $errorRef = self::generateErrorRef();

        Log::error($e->getMessage(), [
            'error_ref' => $errorRef,
            'exception' => get_class($e),
            'user_id' => auth()->id(),
            'method' => request()?->method(),
            'endpoint' => request()?->fullUrl(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'message' => self::GENERIC_SERVER_ERROR,
            'error_ref' => $errorRef,
            'data' => null,
        ], 500);
    }

    /**
     * Allow explicit domain exceptions (plain Exception, InvalidArgumentException, DomainException)
     * to return a 4xx business message, while routing any unexpected/internal exception to serverError().
     */
    public static function handleException(Throwable $e, int $clientStatus = 400): JsonResponse
    {
        if (
            get_class($e) === \Exception::class ||
            $e instanceof \InvalidArgumentException ||
            $e instanceof \DomainException
        ) {
            return self::jsonResponse(false, $e->getMessage(), null, $clientStatus);
        }

        return self::serverError($e);
    }
}
