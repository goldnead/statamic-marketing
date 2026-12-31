<?php

use Goldnead\Marketing\Data\MailingList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lists kept for somebody else, see {@see MailingList}. False for every list
 * and every subscription that exists: the update changes nothing about any of
 * them.
 *
 * The subscription carries the mark as well. Whose people they are has to be
 * known after the list is gone, and in a query that knows no lists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('marketing_lists', 'separate')) {
            Schema::table('marketing_lists', function (Blueprint $table) {
                $table->boolean('separate')->default(false);
                $table->string('from_name')->nullable();
            });
        }

        if (! Schema::hasColumn('marketing_subscriptions', 'separate')) {
            Schema::table('marketing_subscriptions', function (Blueprint $table) {
                $table->boolean('separate')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('marketing_lists', 'separate')) {
            Schema::table('marketing_lists', function (Blueprint $table) {
                $table->dropColumn(['separate', 'from_name']);
            });
        }

        if (Schema::hasColumn('marketing_subscriptions', 'separate')) {
            Schema::table('marketing_subscriptions', function (Blueprint $table) {
                $table->dropColumn('separate');
            });
        }
    }
};
