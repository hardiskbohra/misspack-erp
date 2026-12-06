<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packaging_list_edit_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packaging_list_id')->nullable()->constrained('packaging_lists')->nullOnDelete();
            $table->string('packing_number');
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->text('change_reason')->nullable();
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->json('downstream_evidence')->nullable();
            $table->char('content_hash', 64);
            $table->timestamps();
            $table->index(['packaging_list_id', 'created_at'], 'pl_edit_history_list_date_idx');
            $table->index(['packing_number', 'created_at'], 'pl_edit_history_number_date_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('packaging_list_edit_histories')
            && DB::table('packaging_list_edit_histories')->exists()) {
            throw new RuntimeException('Packaging-list edit history exists. Preserve it before rolling back this migration.');
        }

        Schema::dropIfExists('packaging_list_edit_histories');
    }
};
