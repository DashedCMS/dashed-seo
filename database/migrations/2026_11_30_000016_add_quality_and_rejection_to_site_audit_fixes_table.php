<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Alleen nieuwe, lege kolommen: bestaande voorstellen blijven zoals ze zijn.
 * quality_notes zijn de meldingen van SeoTextQuality, de rejected_*-kolommen
 * leggen vast wie wanneer en waarom afwees, naast applied_by en reverted_by
 * die er al waren. Zo is er later van te leren welke voorstellen niet werken.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('dashed__site_audit_fixes', function (Blueprint $table) {
            if (! Schema::hasColumn('dashed__site_audit_fixes', 'quality_notes')) {
                $table->json('quality_notes')->nullable()->after('after');
            }

            if (! Schema::hasColumn('dashed__site_audit_fixes', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable()->after('reverted_by');
                $table->unsignedBigInteger('rejected_by')->nullable()->after('rejected_at');
                $table->text('rejection_reason')->nullable()->after('rejected_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('dashed__site_audit_fixes', function (Blueprint $table) {
            $table->dropColumn(['quality_notes', 'rejected_at', 'rejected_by', 'rejection_reason']);
        });
    }
};
