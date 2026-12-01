<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employee_profiles')->cascadeOnDelete();
            $table->string('role', 50)->nullable()->default('member');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'employee_id']);
            $table->index(['employee_id', 'left_at']);
        });

        // Migrate existing project leaders as PIC and legacy project_teams members into project_members
        $now = now();
        $projects = DB::table('projects')->select('id', 'project_leader_id', 'created_at')->get();

        foreach ($projects as $project) {
            if ($project->project_leader_id) {
                DB::table('project_members')->insertOrIgnore([
                    'project_id' => $project->id,
                    'employee_id' => $project->project_leader_id,
                    'role' => 'PIC',
                    'joined_at' => $project->created_at ?? $now,
                    'left_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if (Schema::hasTable('project_teams') && Schema::hasTable('team_members')) {
                $teamIds = DB::table('project_teams')
                    ->where('project_id', $project->id)
                    ->whereNull('deleted_at')
                    ->pluck('team_id')
                    ->all();

                if (! empty($teamIds)) {
                    $memberEmpIds = DB::table('team_members')
                        ->whereIn('team_id', $teamIds)
                        ->whereNull('left_at')
                        ->pluck('employee_id')
                        ->unique()
                        ->all();

                    foreach ($memberEmpIds as $empId) {
                        DB::table('project_members')->insertOrIgnore([
                            'project_id' => $project->id,
                            'employee_id' => $empId,
                            'role' => (int) $empId === (int) $project->project_leader_id ? 'PIC' : 'member',
                            'joined_at' => $project->created_at ?? $now,
                            'left_at' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_members');
    }
};
