<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ausgabe öffentlich zeigen (Archiv auf der Homepage). NULL = nicht öffentlich –
 * das gilt auch für alle bisherigen Ausgaben, bis jemand sie freischaltet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletter_kampagnen', function (Blueprint $table) {
            if (! Schema::hasColumn('newsletter_kampagnen', 'oeffentlich_seit')) {
                $table->dateTime('oeffentlich_seit')->nullable()->after('versand_ab');
            }
        });
    }

    public function down(): void
    {
        Schema::table('newsletter_kampagnen', function (Blueprint $table) {
            $table->dropColumn('oeffentlich_seit');
        });
    }
};
