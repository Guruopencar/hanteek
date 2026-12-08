<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('contract_tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('timer_seconds')->default(0);
            $table->timestamp('timer_started_at')->nullable();
            $table->foreignId('timer_project_id')->nullable()->constrained('projects')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contract_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('timer_project_id');
            $table->dropColumn(['timer_seconds', 'timer_started_at']);
        });
    }
};
