<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commission_settings')) {
            Schema::create('commission_settings', function (Blueprint $table) {
                $table->id();
                $table->string('category', 50);
                $table->string('role', 50)->nullable();
                $table->string('insurance_type_slug', 50)->nullable();
                $table->string('setting_key', 50);
                $table->text('setting_value');
                $table->string('value_type', 20)->default('decimal');
                $table->foreignId('updated_by')->nullable()->constrained('users')->onDelete('set null');
                $table->timestamps();

                $table->index(['category', 'role', 'insurance_type_slug', 'setting_key'], 'idx_commission_settings_lookup');
            });
        }

        if (! Schema::hasTable('commission_setting_audits')) {
            Schema::create('commission_setting_audits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('commission_setting_id')->constrained('commission_settings')->onDelete('cascade');
                $table->text('old_value')->nullable();
                $table->text('new_value');
                $table->foreignId('changed_by')->constrained('users')->onDelete('cascade');
                $table->text('change_reason')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_setting_audits');
        Schema::dropIfExists('commission_settings');
    }
};
