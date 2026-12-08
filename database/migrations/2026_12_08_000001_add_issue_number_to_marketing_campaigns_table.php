<?php

use Goldnead\Marketing\Services\PublicIssues;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The issue number: what tells a weekly issue from every other mail.
 *
 * A list carries more than the weekly newsletter: announcements, follow-ups to
 * people who did not open, a mail to a segment. Nothing on the campaign says
 * which is which, and guessing it from a segment or a length would one day
 * publish an announcement. A number does not guess: an editor (or the script
 * that creates the campaign) gives a weekly issue its "Ausgabe #N", and that
 * is the only thing {@see PublicIssues} will ever
 * put on the open web.
 *
 * NULL is the default and the whole safety property. Every campaign that
 * exists keeps it, so applying this migration publishes nothing, and neither
 * does the feature itself until a site sets `marketing.issues.public_after_days`.
 *
 * Not unique: two brands number their own issues, and a correction mail may
 * reuse a number. The public side sorts by send date, not by this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('marketing_campaigns', 'issue_number')) {
            return;
        }

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->unsignedSmallInteger('issue_number')->nullable()->after('in_archive');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('marketing_campaigns', 'issue_number')) {
            return;
        }

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropColumn('issue_number');
        });
    }
};
