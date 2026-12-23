<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devis', function (Blueprint $table) {
            $table->boolean('facturation_independante')->default(false);
        });

        Schema::table('factures', function (Blueprint $table) {
            $table->boolean('historique_commun')->default(false);
        });

        DB::table('factures')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('devis as complements')
                    ->whereColumn('complements.intervention_id', 'factures.intervention_id')
                    ->where('complements.is_complementaire', true);
            })
            ->update(['historique_commun' => true]);
    }

    public function down(): void
    {
        Schema::table('factures', function (Blueprint $table) {
            $table->dropColumn('historique_commun');
        });

        Schema::table('devis', function (Blueprint $table) {
            $table->dropColumn('facturation_independante');
        });
    }
};
