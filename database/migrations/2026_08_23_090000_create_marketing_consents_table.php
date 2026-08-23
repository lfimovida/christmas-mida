<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_consents');
    }
};
