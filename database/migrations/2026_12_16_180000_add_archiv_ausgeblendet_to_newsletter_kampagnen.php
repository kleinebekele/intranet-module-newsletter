<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ausgaben an die Eltern stehen von selbst im öffentlichen Archiv. Diese Spalte
 * merkt sich, dass jemand eine Ausgabe ausdrücklich herausgenommen hat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletter_kampagnen', function (Blueprint $table) {
            if (! Schema::hasColumn('newsletter_kampagnen', 'archiv_ausgeblendet')) {
                $table->boolean('archiv_ausgeblendet')->default(false)->after('oeffentlich_seit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('newsletter_kampagnen', function (Blueprint $table) {
            $table->dropColumn('archiv_ausgeblendet');
        });
    }
};
