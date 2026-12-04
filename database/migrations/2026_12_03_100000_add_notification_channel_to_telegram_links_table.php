<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dove ricevere le notifiche personali (cambio giorno eseguito, scambio confermato):
        // mail, telegram oppure both. Chi collega Telegram le riceve su entrambi i canali.
        Schema::table('telegram_links', function (Blueprint $table) {
            $table->string('notification_channel', 8)->default('both')->after('telegram_username');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_links', function (Blueprint $table) {
            $table->dropColumn('notification_channel');
        });
    }
};
