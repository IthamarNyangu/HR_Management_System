<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_inboxes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();

        DB::table('recruitment_inboxes')->insert([
            [
                'name' => 'Vacancy 24',
                'email' => 'Vacancy24@righttocare.org',
                'description' => 'Mixed IT, Strategic Information, HR and support vacancies.',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Vacancy 25',
                'email' => 'Vacancy25@righttocare.org',
                'description' => 'Provincial supply chain and logistics vacancies.',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Vacancy 26',
                'email' => 'Vacancy26@righttocare.org',
                'description' => 'Clinical and technical health vacancies.',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::table('job_openings', function (Blueprint $table) {
            $table->foreignId('assigned_hr_user_id')->nullable()->after('application_instructions')->constrained('users')->nullOnDelete();
            $table->foreignId('recruitment_inbox_id')->nullable()->after('assigned_hr_user_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('job_openings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recruitment_inbox_id');
            $table->dropConstrainedForeignId('assigned_hr_user_id');
        });

        Schema::dropIfExists('recruitment_inboxes');
    }
};
