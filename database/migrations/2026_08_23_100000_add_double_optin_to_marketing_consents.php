<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double opt-in + withdrawal support for marketing_consents.
 *
 * DEPENDS ON PR #195 (branch claude/pkg-k-consent), which introduces the
 * marketing_consents table. #195 is NOT on main yet, so this migration is
 * written to compose either way:
 *
 *  - If the table does not exist (running against a plain main), it creates the
 *    full #195 shape PLUS the columns this package adds — so the feature and its
 *    tests stand up on their own.
 *  - If the table already exists (running after #195 has landed), it only adds
 *    the new columns, each guarded with hasColumn so a re-run is safe.
 *
 * The new columns turn a recorded consent into something that can be confirmed
 * (double opt-in) and withdrawn (unsubscribe):
 *   - token                confirm-only secret, sent in the confirmation mail.
 *   - unsubscribe_token     unsubscribe-only secret, rides in marketing sends.
 *                           SEPARATE from token so a scanner following the confirm
 *                           link can never also spend an unsubscribe, and vice
 *                           versa (single-purpose tokens).
 *   - confirmed_at          when the address itself confirmed. A consent only
 *                           counts as active once this is set.
 *   - confirmed_ip / _ua    captured AT CONFIRM time — the row's ip_address/
 *                           user_agent belong to the submitter, who on a
 *                           third-party subscription is the attacker, not the
 *                           person who actually confirmed.
 *   - confirmation_sent_at  when the confirmation mail was last sent, so repeated
 *                           submissions for one address don't re-blast it.
 *   - withdrawn_at          when the person unsubscribed. Suppresses later sends.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('marketing_consents')) {
            // Standalone path: reproduce the #195 shape verbatim, then the new
            // columns, so the package is self-contained on top of plain main.
            Schema::create('marketing_consents', function (Blueprint $table) {
                $table->id();

                $table->string('email')->index();
                $table->string('name')->nullable();
                $table->string('source', 50)->index();
                $table->boolean('consented')->default(false);
                $table->timestamp('consented_at')->nullable();
                $table->text('consent_text');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->nullableMorphs('consentable');

                // Double opt-in + withdrawal (see class docblock).
                $table->string('token', 64)->nullable()->unique();
                $table->string('unsubscribe_token', 64)->nullable()->unique();
                $table->timestamp('confirmed_at')->nullable();
                $table->string('confirmed_ip', 45)->nullable();
                $table->string('confirmed_user_agent', 512)->nullable();
                $table->timestamp('confirmation_sent_at')->nullable();
                $table->timestamp('withdrawn_at')->nullable();

                $table->timestamps();
            });

            return;
        }

        // Compose-with-#195 path: only add what is missing.
        Schema::table('marketing_consents', function (Blueprint $table) {
            if (!Schema::hasColumn('marketing_consents', 'token')) {
                $table->string('token', 64)->nullable()->unique()->after('user_agent');
            }
            if (!Schema::hasColumn('marketing_consents', 'unsubscribe_token')) {
                $table->string('unsubscribe_token', 64)->nullable()->unique()->after('token');
            }
            if (!Schema::hasColumn('marketing_consents', 'confirmed_at')) {
                $table->timestamp('confirmed_at')->nullable()->after('consented_at');
            }
            if (!Schema::hasColumn('marketing_consents', 'confirmed_ip')) {
                $table->string('confirmed_ip', 45)->nullable()->after('confirmed_at');
            }
            if (!Schema::hasColumn('marketing_consents', 'confirmed_user_agent')) {
                $table->string('confirmed_user_agent', 512)->nullable()->after('confirmed_ip');
            }
            if (!Schema::hasColumn('marketing_consents', 'confirmation_sent_at')) {
                $table->timestamp('confirmation_sent_at')->nullable()->after('confirmed_user_agent');
            }
            if (!Schema::hasColumn('marketing_consents', 'withdrawn_at')) {
                $table->timestamp('withdrawn_at')->nullable()->after('confirmation_sent_at');
            }
        });
    }

    public function down(): void
    {
        // Only ever drop the columns this migration is responsible for. If this
        // migration created the whole table (standalone path), #195's own down()
        // is absent, so leave the table for a manual drop rather than guessing.
        if (!Schema::hasTable('marketing_consents')) {
            return;
        }

        // Drop the unique indexes first, and only the ones actually present. A
        // try/catch around $table->dropUnique() would catch nothing: dropUnique
        // only QUEUES a command on the Blueprint, and the SQL runs when
        // Schema::table() executes the closure's result — outside the try. On
        // the partial state that guard was written for (column there, index
        // not) the rollback would still die. So check the index up front.
        $existingIndexes = collect(Schema::getIndexes('marketing_consents'))
            ->pluck('name')
            ->all();

        $uniqueIndexes = [
            'token' => 'marketing_consents_token_unique',
            'unsubscribe_token' => 'marketing_consents_unsubscribe_token_unique',
        ];

        foreach ($uniqueIndexes as $column => $index) {
            if (Schema::hasColumn('marketing_consents', $column) && in_array($index, $existingIndexes, true)) {
                Schema::table('marketing_consents', function (Blueprint $table) use ($index) {
                    $table->dropUnique($index);
                });
            }
        }

        Schema::table('marketing_consents', function (Blueprint $table) {
            foreach (['token', 'unsubscribe_token', 'confirmed_at', 'confirmed_ip', 'confirmed_user_agent', 'confirmation_sent_at', 'withdrawn_at'] as $column) {
                if (Schema::hasColumn('marketing_consents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
