<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Online gifts start as "pending" until the payment processor confirms them.
     * Every gift recorded before this (all entered by staff) is already completed.
     */
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->string('status', 20)->default('succeeded')->after('external_reference');
            $table->timestamp('paid_at')->nullable()->after('status');

            $table->index('status');
            $table->index('external_reference');
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['external_reference']);
            $table->dropColumn(['status', 'paid_at']);
        });
    }
};
