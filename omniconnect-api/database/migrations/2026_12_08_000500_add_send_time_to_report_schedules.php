<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled reports get a configurable send time ("HH:MM", default 09:00 — the previous fixed
 * hour, so existing schedules keep firing exactly as before). Account reports also get their own
 * timezone (null = the business timezone, as before). Additive and nullable/defaulted only.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['inbox_report_schedules', 'call_report_schedules', 'account_report_schedules'] as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'send_time')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('send_time', 5)->default('09:00');
                });
            }
        }

        if (Schema::hasTable('account_report_schedules') && ! Schema::hasColumn('account_report_schedules', 'timezone')) {
            Schema::table('account_report_schedules', function (Blueprint $table) {
                $table->string('timezone', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('account_report_schedules', 'timezone')) {
            Schema::table('account_report_schedules', fn (Blueprint $t) => $t->dropColumn('timezone'));
        }
        foreach (['inbox_report_schedules', 'call_report_schedules', 'account_report_schedules'] as $name) {
            if (Schema::hasColumn($name, 'send_time')) {
                Schema::table($name, fn (Blueprint $t) => $t->dropColumn('send_time'));
            }
        }
    }
};
