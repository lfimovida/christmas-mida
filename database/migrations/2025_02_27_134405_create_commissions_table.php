<?php

use App\Models\CommissionStatus;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        if (! Schema::hasTable('commissions')) {
            Schema::create('commissions', function (Blueprint $table) {
                $table->id();
                $table->integer('month');
                $table->integer('year');
                $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(CommissionStatus::class)->constrained()->onDelete('cascade');
                $table->decimal('total_api', 10, 4)->default(0.0);
                $table->decimal('gross_commission', 10, 4)->default(0.0);
                $table->decimal('retention_fund', 10, 4)->default(0.0);
                $table->decimal('net_amount', 10, 4)->default(0.0);
                $table->decimal('commission_refund_total', 10, 4)->default(0.0);
                $table->decimal('total_charged', 10, 4)->default(0.0);
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('comissions');
    }
};
