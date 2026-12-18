<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('association_keys', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('notes', 500)->nullable();
            // Proprietario: membro del CD. Non si può eliminare un utente che possiede chiavi.
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            // Possessore: nessuno dei due campi = la chiave l'ha il proprietario.
            $table->foreignId('holder_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('holder_name', 100)->nullable();
            $table->string('delegation_reason', 255)->nullable();
            $table->timestamp('delegated_at')->nullable();
            $table->date('expected_return_on')->nullable();
            $table->timestamps();
        });

        Schema::create('association_key_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('association_key_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            // Nomi copiati come testo: lo storico resta leggibile anche se un utente viene eliminato.
            $table->string('from_label', 100)->nullable();
            $table->string('to_label', 100)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('association_key_logs');
        Schema::dropIfExists('association_keys');
    }
};
