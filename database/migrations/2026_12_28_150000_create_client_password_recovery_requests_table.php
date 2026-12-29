<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_password_recovery_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('prenom');
            $table->string('nom');
            $table->string('telephone');
            $table->string('email')->nullable();
            $table->string('siege', 30);
            $table->string('identifiant_client')->nullable();
            $table->string('marque');
            $table->string('modele');
            $table->string('immatriculation');
            $table->string('status', 20)->default('en_attente');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('immatriculation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_password_recovery_requests');
    }
};
