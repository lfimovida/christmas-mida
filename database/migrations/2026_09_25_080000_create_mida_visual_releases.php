<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mida_visual_releases', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->text('note');
            $table->json('bust');
            $table->json('full');
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('mida_visual_active', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('release_id')->nullable()->index();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('mida_visual_activation_events', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('from_release_id')->nullable()->index();
            $table->unsignedBigInteger('to_release_id')->index();
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        DB::table('mida_visual_active')->insert(['id' => 1, 'revision' => 0]);
        Permission::findOrCreate('manage mida visual assets', 'web');
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_visual_activation_events');
        Schema::dropIfExists('mida_visual_active');
        Schema::dropIfExists('mida_visual_releases');
        Permission::where('name', 'manage mida visual assets')->where('guard_name', 'web')->delete();
    }
};
