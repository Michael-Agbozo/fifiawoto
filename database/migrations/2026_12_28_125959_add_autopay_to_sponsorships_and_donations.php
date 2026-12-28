<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sponsorships', function (Blueprint $table) {
            // Encrypted Paystack authorization code. Null means automatic payments are off.
            $table->text('autopay_authorization')->nullable();
            $table->string('autopay_email')->nullable();
            $table->string('autopay_card', 60)->nullable();
            $table->string('autopay_reference')->nullable();
            $table->unsignedTinyInteger('autopay_attempts')->default(0);
            $table->date('autopay_next_attempt_on')->nullable();
            $table->date('autopay_last_charged_on')->nullable();
        });

        Schema::table('donations', function (Blueprint $table) {
            $table->boolean('autopay_consent')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropColumn('autopay_consent');
        });

        Schema::table('sponsorships', function (Blueprint $table) {
            $table->dropColumn([
                'autopay_authorization', 'autopay_email', 'autopay_card', 'autopay_reference',
                'autopay_attempts', 'autopay_next_attempt_on', 'autopay_last_charged_on',
            ]);
        });
    }
};
