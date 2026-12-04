<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Token monouso a scadenza breve per collegare un account Telegram a un account del sito.
        // Si salva solo l'hash (sha256): il valore in chiaro esiste solo nel link inviato all'utente.
        //  - nato dal bot:  telegram_user_id valorizzato, user_id NULL (lo completa l'utente dal browser)
        //  - nato dal sito: user_id valorizzato, telegram_user_id NULL (lo completa il bot con /start)
        Schema::create('telegram_link_tokens', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_user_id')->nullable();
            $table->string('telegram_username')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_link_tokens');
    }
};
