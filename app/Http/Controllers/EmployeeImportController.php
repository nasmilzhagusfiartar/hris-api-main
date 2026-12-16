<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Services\EmployeeImportService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;

class EmployeeImportController extends Controller implements HasMiddleware
{
    public function __construct(
        private EmployeeImportService $importService
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(PermissionMiddleware::using(['employee-create'])),
        ];
    }

    public function downloadTemplate()
    {
        try {
            $binary = $this->importService->generateTemplateBinary();

            return response($binary, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="template-import-karyawan.xlsx"',
            ]);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function preview(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:2048'],
        ], [
            'file.required' => 'Please upload an Excel (.xlsx) or CSV (.csv) file.',
            'file.mimes' => 'File must be an Excel (.xlsx) or CSV (.csv) file.',
            'file.max' => 'Import file must not exceed 2 MB.',
        ]);

        try {
            $result = $this->importService->preview($request->file('file'), $request->user());

            return ResponseHelper::jsonResponse(true, 'Import file validated successfully.', $result, 200);
        } catch (\InvalidArgumentException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function validateRows(Request $request)
    {
        $validated = $request->validate([
            'import_token' => ['nullable', 'string', 'uuid'],
            'rows' => ['required', 'array', 'min:1', 'max:'.EmployeeImportService::MAX_ROWS],
        ]);

        try {
            $result = $this->importService->validateRows(
                $validated['rows'],
                $request->user(),
                $validated['import_token'] ?? null
            );

            return ResponseHelper::jsonResponse(true, 'Rows re-validated successfully.', $result, 200);
        } catch (\InvalidArgumentException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function commit(Request $request)
    {
        $validated = $request->validate([
            'import_token' => ['required', 'string', 'uuid'],
        ]);

        try {
            $result = $this->importService->commit($validated['import_token'], $request->user(), $request);

            return ResponseHelper::jsonResponse(true, 'Employees imported successfully.', $result, 200);
        } catch (\InvalidArgumentException $e) {
            return ResponseHelper::jsonResponse(false, $e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function downloadCredentials(Request $request, string $token)
    {
        $csv = $this->importService->pullCredentialsCsv($token, $request->user());
        if ($csv === null) {
            return ResponseHelper::jsonResponse(
                false,
                'Temporary passwords file has already been downloaded or expired.',
                null,
                404
            );
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="employee-temporary-passwords.csv"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function downloadErrors(Request $request, string $token)
    {
        $format = strtolower((string) $request->query('format', 'xlsx'));
        if ($format === 'csv') {
            $csv = $this->importService->getErrorsCsv($token, $request->user());
            if ($csv === null) {
                return ResponseHelper::jsonResponse(false, 'Error report not found or expired.', null, 404);
            }

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="laporan-error-import-karyawan.csv"',
            ]);
        }

        $xlsx = $this->importService->getErrorsXlsx($token, $request->user());
        if ($xlsx === null) {
            return ResponseHelper::jsonResponse(false, 'Error report not found or expired.', null, 404);
        }

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="laporan-error-import-karyawan.xlsx"',
        ]);
    }
}
