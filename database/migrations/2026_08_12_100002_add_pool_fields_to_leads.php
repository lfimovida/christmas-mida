<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centro de Leads da L&F pool mechanics + XD card fields.
 *
 * pool_state drives the central-pool lifecycle (pool → distributed → resgatada);
 * priority_flag + rating back the red flag and star rating on the lead card;
 * attempt_count / first_attempt_at / contact_outcome model the "1ª tentativa" /
 * "não atendeu" flow; distributed_at / resgatada_at timestamp the transitions.
 * All columns are nullable / defaulted so existing rows and flows are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->enum('pool_state', ['none', 'pool', 'distributed', 'resgatada'])
                ->default('none')
                ->after('status');
            $table->boolean('priority_flag')->default(false)->after('pool_state');
            $table->unsignedTinyInteger('rating')->default(0)->after('priority_flag');
            $table->unsignedSmallInteger('attempt_count')->default(0)->after('rating');
            $table->string('contact_outcome', 32)->nullable()->after('attempt_count');
            $table->timestamp('first_attempt_at')->nullable()->after('contact_outcome');
            $table->timestamp('distributed_at')->nullable()->after('first_attempt_at');
            $table->timestamp('resgatada_at')->nullable()->after('distributed_at');

            $table->index('pool_state');
            $table->index('resgatada_at');
            $table->index('priority_flag');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['pool_state']);
            $table->dropIndex(['resgatada_at']);
            $table->dropIndex(['priority_flag']);
            $table->dropColumn([
                'pool_state',
                'priority_flag',
                'rating',
                'attempt_count',
                'contact_outcome',
                'first_attempt_at',
                'distributed_at',
                'resgatada_at',
            ]);
        });
    }
};
