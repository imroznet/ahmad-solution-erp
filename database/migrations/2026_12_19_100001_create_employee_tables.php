<?php

use App\Employees\EmployeeModuleInstaller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $table): void {
                $table->id();
                $table->string('employee_code', 20);
                $table->string('full_name', 120);
                $table->string('designation', 120);
                $table->string('department', 120)->nullable();
                $table->string('photo_path')->nullable();
                $table->string('blood_group', 10)->nullable();
                $table->string('phone', 30)->nullable();
                $table->string('email', 120)->nullable();
                $table->date('joining_date')->nullable();
                $table->date('id_valid_until')->nullable();
                $table->string('emergency_contact_name', 120)->nullable();
                $table->string('emergency_contact_phone', 30)->nullable();
                $table->string('status', 20)->default('active');
                $table->char('verification_code', 32);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
                $table->unique('employee_code');
                $table->unique('verification_code');
                $table->index('status');
            });
        }

        if (! Schema::hasTable('employee_verification_controls')) {
            Schema::create('employee_verification_controls', function (Blueprint $table): void {
                $table->id();
                $table->boolean('show_photo')->default(true);
                $table->boolean('show_designation')->default(true);
                $table->boolean('show_department')->default(true);
                $table->boolean('show_employee_code')->default(true);
                $table->boolean('show_blood_group')->default(true);
                $table->boolean('show_phone')->default(false);
                $table->boolean('show_email')->default(false);
                $table->boolean('show_joining_date')->default(false);
                $table->boolean('show_id_valid_until')->default(true);
                $table->boolean('show_emergency_contact')->default(false);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (DB::table('employee_verification_controls')->where('id', 1)->doesntExist()) {
            DB::table('employee_verification_controls')->insert([
                'id' => 1,
                'show_photo' => true,
                'show_designation' => true,
                'show_department' => true,
                'show_employee_code' => true,
                'show_blood_group' => true,
                'show_phone' => false,
                'show_email' => false,
                'show_joining_date' => false,
                'show_id_valid_until' => true,
                'show_emergency_contact' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        app(EmployeeModuleInstaller::class)->install();
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_verification_controls');
        Schema::dropIfExists('employees');
    }
};
