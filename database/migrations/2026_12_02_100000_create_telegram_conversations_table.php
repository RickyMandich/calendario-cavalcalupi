<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stato dei flussi a passi del bot (es. /nuova: gruppo → giorno → orario → titolo → conferma).
        // Una sola conversazione per utente Telegram: iniziarne una nuova sostituisce la precedente.
        Schema::create('telegram_conversations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('telegram_user_id')->unique();
            $table->string('flow', 8);
            $table->string('step', 24);
            $table->json('data')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_conversations');
    }
};
