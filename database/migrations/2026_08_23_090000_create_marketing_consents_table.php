<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The canonical register of marketing opt-ins given on the public forms.
 *
 * GUARDED ON PURPOSE. PR #209 (claude/pkg-ff-site-consent) adds double opt-in
 * and withdrawal on top of this table and, so that it stands up on plain main,
 * its own migration creates the table when it is absent. The two PRs are
 * independently mergeable, so the order is not ours to choose:
 *
 *   #195 -> #209     #209 only adds its own columns.
 *   both together    this migration runs first (earlier timestamp).
 *   #209 -> #195     an unguarded CREATE TABLE dies here with
 *                    "Table 'marketing_consents' already exists".
 *
 * That third order is the dangerous one: L&F apply migrations by hand in
 * production, so #209 landing and being migrated on its own would leave every
 * later `php artisan migrate` failing on a live database. Hence hasTable — plus
 * a per-column reconcile, so the guard cannot skip in silence over a table
 * whose shape does not match what this package writes to.
 */
return new class extends Migration
{
    /**
     * The columns this migration owns. Kept in step with up() by hand; down()
     * uses it to tell "the table as I created it" from "a table another
     * migration has since extended".
     */
    private const OWN_COLUMNS = [
        'id',
        'email',
        'name',
        'source',
        'consented',
        'consented_at',
        'consent_text',
        'ip_address',
        'user_agent',
        'consentable_type',
        'consentable_id',
        'created_at',
        'updated_at',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('marketing_consents')) {
            Schema::create('marketing_consents', function (Blueprint $table) {
                $table->id();

                // Who. The email is the identifier the consent is about — it is the
                // channel the consent covers ("através do email fornecido").
                $table->string('email')->index();
                $table->string('name')->nullable();

                // Which public form the answer came from.
                $table->string('source', 50)->index();

                // The answer itself. Declines are kept on purpose: they double as a
                // suppression list, so a later form submission cannot be read as an
                // opt-in that was never given.
                $table->boolean('consented')->default(false);
                $table->timestamp('consented_at')->nullable();

                // Evidence of what the person was actually shown, so a consent can
                // still be justified after the wording changes.
                $table->text('consent_text');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();

                // Optional link back to the submission this answer travelled with
                // (AcademyCandidate, Proposal, Simulation...). Null for the contact
                // form, which is email-only and persists nothing.
                $table->nullableMorphs('consentable');

                $table->timestamps();
            });

            return;
        }

        // The table is already there. Today that only happens when #209 created
        // it, and its standalone path reproduces this shape verbatim, so there
        // is nothing left to add. Reconcile column by column regardless: a bare
        // hasTable guard would skip silently if that shape ever drifted, and
        // MarketingConsent would then be writing to a table missing a column it
        // fills.
        Schema::table('marketing_consents', function (Blueprint $table) {
            if (! Schema::hasColumn('marketing_consents', 'email')) {
                $table->string('email')->index();
            }
            if (! Schema::hasColumn('marketing_consents', 'name')) {
                $table->string('name')->nullable();
            }
            if (! Schema::hasColumn('marketing_consents', 'source')) {
                $table->string('source', 50)->index();
            }
            if (! Schema::hasColumn('marketing_consents', 'consented')) {
                $table->boolean('consented')->default(false);
            }
            if (! Schema::hasColumn('marketing_consents', 'consented_at')) {
                $table->timestamp('consented_at')->nullable();
            }
            if (! Schema::hasColumn('marketing_consents', 'consent_text')) {
                // Nullable on this path only. The table may already hold rows,
                // and TEXT cannot carry a default in MySQL, so adding it NOT
                // NULL would fail outright on a non-empty table.
                $table->text('consent_text')->nullable();
            }
            if (! Schema::hasColumn('marketing_consents', 'ip_address')) {
                $table->string('ip_address', 45)->nullable();
            }
            if (! Schema::hasColumn('marketing_consents', 'user_agent')) {
                $table->string('user_agent', 512)->nullable();
            }
            // nullableMorphs() and timestamps() each create TWO columns, so
            // guarding on one of the pair would either die on "Duplicate column"
            // or leave the other missing — and a missing updated_at only shows
            // up as a swallowed error inside MarketingConsent::record().
            $missingMorphType = ! Schema::hasColumn('marketing_consents', 'consentable_type');
            $missingMorphId = ! Schema::hasColumn('marketing_consents', 'consentable_id');

            if ($missingMorphType) {
                $table->string('consentable_type')->nullable();
            }
            if ($missingMorphId) {
                $table->unsignedBigInteger('consentable_id')->nullable();
            }
            // Only when the whole pair was absent: adding the index over a
            // column that was already there risks colliding with one the other
            // migration created.
            if ($missingMorphType && $missingMorphId) {
                $table->index(['consentable_type', 'consentable_id']);
            }
            if (! Schema::hasColumn('marketing_consents', 'created_at')) {
                $table->timestamp('created_at')->nullable();
            }
            if (! Schema::hasColumn('marketing_consents', 'updated_at')) {
                $table->timestamp('updated_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketing_consents')) {
            return;
        }

        // The mirror of the guard above. If another migration has extended this
        // table — #209's double opt-in columns — rolling this one back must not
        // drop it: #209's migration row would stay recorded, so a later
        // `migrate` would never put the table back and its data would be gone
        // for good. Leave it for a deliberate manual drop instead.
        $foreignColumns = array_diff(
            Schema::getColumnListing('marketing_consents'),
            self::OWN_COLUMNS
        );

        if ($foreignColumns !== []) {
            return;
        }

        Schema::dropIfExists('marketing_consents');
    }
};
