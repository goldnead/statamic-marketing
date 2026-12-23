<?php

use Goldnead\Marketing\Data\MailingList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lists kept for somebody else, see {@see MailingList}. False for every list
 * that exists: the update changes nothing about any of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('marketing_lists', 'separate')) {
            return;
        }

        Schema::table('marketing_lists', function (Blueprint $table) {
            $table->boolean('separate')->default(false);
            $table->string('from_name')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('marketing_lists', 'separate')) {
            return;
        }

        Schema::table('marketing_lists', function (Blueprint $table) {
            $table->dropColumn(['separate', 'from_name']);
        });
    }
};
