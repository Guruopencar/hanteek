<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('contract_time_logs', function (Blueprint $table) {
            $table->enum('status', ['pending_approval', 'approved', 'rejected'])
                ->default('pending_approval')
                ->after('description');
            $table->foreignId('approved_by')->nullable()->after('status')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->string('rejection_reason', 500)->nullable()->after('approved_at');

            $table->index(['contract_id', 'status']);
        });

        // Old rows were auto-billed before this change → mark them approved
        // so they don't suddenly appear as pending in recruiter inboxes.
        \DB::table('contract_time_logs')
            ->update(['status' => 'approved', 'approved_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('contract_time_logs', function (Blueprint $table) {
            $table->dropIndex(['contract_id', 'status']);
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['status', 'approved_at', 'rejection_reason']);
        });
    }
};
