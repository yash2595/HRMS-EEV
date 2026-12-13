<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_action_plans')) {
            Schema::table('employee_action_plans', function (Blueprint $table): void {
                if (! Schema::hasColumn('employee_action_plans', 'released_to_employee')) {
                    $table->boolean('released_to_employee')->default(true);
                }
            });
        }

        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table): void {
                if (! Schema::hasColumn('employees', 'probation_ends_on')) {
                    $table->date('probation_ends_on')->nullable();
                }
                if (! Schema::hasColumn('employees', 'probation_extended_to')) {
                    $table->date('probation_extended_to')->nullable();
                }
            });
        }

        if (! Schema::hasTable('employee_dashboard_preferences')) {
            Schema::create('employee_dashboard_preferences', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->text('widget_order_json')->nullable();
                $table->text('collapsed_widgets_json')->nullable();
                $table->string('language', 8)->default('en');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('notice_acknowledgements')) {
            Schema::create('notice_acknowledgements', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('notice_id');
                $table->unsignedBigInteger('employee_id');
                $table->timestamp('acknowledged_at_utc');
                $table->timestamps();
                $table->unique(['notice_id', 'employee_id'], 'notice_ack_notice_emp_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_acknowledgements');
        Schema::dropIfExists('employee_dashboard_preferences');
        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table): void {
                if (Schema::hasColumn('employees', 'probation_extended_to')) {
                    $table->dropColumn('probation_extended_to');
                }
                if (Schema::hasColumn('employees', 'probation_ends_on')) {
                    $table->dropColumn('probation_ends_on');
                }
            });
        }
        if (Schema::hasTable('employee_action_plans')) {
            Schema::table('employee_action_plans', function (Blueprint $table): void {
                if (Schema::hasColumn('employee_action_plans', 'released_to_employee')) {
                    $table->dropColumn('released_to_employee');
                }
            });
        }
    }
};
