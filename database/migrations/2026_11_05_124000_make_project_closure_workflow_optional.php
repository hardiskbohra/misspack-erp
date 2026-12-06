<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_financial_closures', function (Blueprint $table) {
            $table->dropForeign('project_financial_closures_project_workflow_id_foreign');
        });
        Schema::table('project_financial_closures', function (Blueprint $table) {
            $table->unsignedBigInteger('project_workflow_id')->nullable()->change();
        });
        Schema::table('project_financial_closures', function (Blueprint $table) {
            $table->foreign('project_workflow_id')
                ->references('id')->on('project_workflows')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('project_financial_closures')->whereNull('project_workflow_id')->exists()) {
            throw new RuntimeException('Workflow-independent closure records exist. Preserve them or reconcile before restoring the workflow requirement.');
        }
        Schema::table('project_financial_closures', function (Blueprint $table) {
            $table->dropForeign('project_financial_closures_project_workflow_id_foreign');
        });
        Schema::table('project_financial_closures', function (Blueprint $table) {
            $table->unsignedBigInteger('project_workflow_id')->nullable(false)->change();
        });
        Schema::table('project_financial_closures', function (Blueprint $table) {
            $table->foreign('project_workflow_id')
                ->references('id')->on('project_workflows')->restrictOnDelete();
        });
    }
};
