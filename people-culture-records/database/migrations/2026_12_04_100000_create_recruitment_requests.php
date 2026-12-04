<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference_no');
            $table->string('title');
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('province_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('job_title_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staff_establishment_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('job_opening_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('assigned_hr_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('legacy_hr_name')->nullable();
            $table->string('line_manager')->nullable();
            $table->string('occupational_category')->nullable();
            $table->string('contract_type')->nullable();
            $table->unsignedInteger('positions_requested');
            $table->string('status')->index();
            $table->string('stage')->nullable();
            $table->date('approved_documents_received_on')->nullable()->index();
            $table->date('advertised_on')->nullable();
            $table->date('completed_on')->nullable();
            $table->json('milestones')->nullable();
            $table->text('notes')->nullable();
            $table->string('source_grant')->nullable();
            $table->string('source_file')->nullable();
            $table->unsignedInteger('source_row')->nullable();
            $table->string('source_key', 64)->nullable()->unique();
            $table->string('source_stage')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('recruitment_request_starts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recruitment_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('started_on');
            $table->timestamps();
            $table->unique(['recruitment_request_id', 'employee_id'], 'recruitment_request_employee_unique');
            $table->unique(['employee_id', 'started_on'], 'recruitment_employee_start_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_request_starts');
        Schema::dropIfExists('recruitment_requests');
    }
};
