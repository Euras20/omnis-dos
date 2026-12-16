<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotation', function (Blueprint $table) {
            $table->timestamp('last_reminder_at')->nullable()->after('valid_until');
        });

        Schema::table('invoice', function (Blueprint $table) {
            $table->timestamp('last_payment_reminder_at')->nullable()->after('due_date');
        });
    }

    public function down(): void
    {
        Schema::table('quotation', function (Blueprint $table) {
            $table->dropColumn('last_reminder_at');
        });

        Schema::table('invoice', function (Blueprint $table) {
            $table->dropColumn('last_payment_reminder_at');
        });
    }
};
