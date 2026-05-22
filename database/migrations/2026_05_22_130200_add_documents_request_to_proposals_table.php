<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            // Token used by the client to access the public docs upload page.
            $table->string('docs_request_token', 64)->nullable()->unique()->after('updated_at');
            // When the request email was last dispatched.
            $table->timestamp('docs_request_sent_at')->nullable()->after('docs_request_token');
            // True when the most recent dispatch attempt failed (SMTP, type disabled, etc.).
            // Surfaces a warning in the detail UI + enables a manual resend button.
            $table->boolean('docs_request_send_failed')->default(false)->after('docs_request_sent_at');
            // When the client completed all required uploads. Locks the public page.
            $table->timestamp('docs_submitted_at')->nullable()->after('docs_request_send_failed');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn([
                'docs_request_token',
                'docs_request_sent_at',
                'docs_request_send_failed',
                'docs_submitted_at',
            ]);
        });
    }
};
