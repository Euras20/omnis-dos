<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_user', function (Blueprint $table) {
            $table->string('password')->nullable()->after('email');
            $table->timestamp('email_verified_at')->nullable()->after('password');
            $table->timestamp('password_set_at')->nullable()->after('email_verified_at');
        });

        Schema::create('auth_token', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('type'); // set_password, reset_password, otp
            $table->string('token_hash');
            $table->string('otp_code')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->integer('attempts')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'type']);
            $table->index('token_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_token');
        Schema::table('app_user', function (Blueprint $table) {
            $table->dropColumn(['password', 'email_verified_at', 'password_set_at']);
        });
    }
};
