<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Si gestiscono i mazzi di chiavi della sede (tutti uguali), non le chiavi singole: stessa struttura, nomi nuovi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('association_keys', 'key_bunches');
        Schema::rename('association_key_logs', 'key_bunch_logs');
        Schema::table('key_bunch_logs', fn ($table) => $table->renameColumn('association_key_id', 'key_bunch_id'));
    }

    public function down(): void
    {
        Schema::table('key_bunch_logs', fn ($table) => $table->renameColumn('key_bunch_id', 'association_key_id'));
        Schema::rename('key_bunch_logs', 'association_key_logs');
        Schema::rename('key_bunches', 'association_keys');
    }
};
