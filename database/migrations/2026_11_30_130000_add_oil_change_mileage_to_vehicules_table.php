<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicules', function (Blueprint $table) {
            $table->unsignedInteger('kilometrage_derniere_vidange')->nullable();
            $table->unsignedInteger('kilometrage_prochaine_vidange')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vehicules', function (Blueprint $table) {
            $table->dropColumn(['kilometrage_derniere_vidange', 'kilometrage_prochaine_vidange']);
        });
    }
};
