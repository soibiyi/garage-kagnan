<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interventions', function (Blueprint $table) {
            $table->text('ressenti_client')->nullable()->after('remarques_eventuelles');
            $table->boolean('validation_client')->default(false)->after('ressenti_client');
            $table->timestamp('date_validation_client')->nullable()->after('validation_client');
        });
    }

    public function down(): void
    {
        Schema::table('interventions', function (Blueprint $table) {
            $table->dropColumn(['ressenti_client', 'validation_client', 'date_validation_client']);
        });
    }
};
