<?php

namespace App\Http\Middleware;

use App\Helpers\ResponseHelper;
use App\Models\Project;
use App\Services\ProjectAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureProjectMembership
{
    public function __construct(private ProjectAccessService $accessService) {}

    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();

        if (! $user) {
            return ResponseHelper::jsonResponse(false, 'Unauthorized', null, 401);
        }

        $projectId = $request->route('project') ?? $request->route('id');
        if (! $projectId) {
            return ResponseHelper::jsonResponse(false, 'Project ID Missing', null, 400);
        }

        $project = Project::find($projectId);
        if (! $project) {
            return ResponseHelper::jsonResponse(false, 'Project Not Found', null, 404);
        }

        if (! $this->accessService->canViewProject($user, $project)) {
            return ResponseHelper::jsonResponse(false, 'Forbidden', null, 403);
        }

        return $next($request);
    }
}
