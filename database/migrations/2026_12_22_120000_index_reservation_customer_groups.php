<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $concat = fn (array $parts): string => $sqlite
            ? '('.implode(' || ', $parts).')'
            : 'CONCAT('.implode(', ', $parts).')';
        $name = "LOWER(TRIM(COALESCE(guest_name, '')))";
        $phone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(guest_phone, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
        $user = $concat(["'user:'", 'user_id']);
        $guestPhone = $concat(["'guest:'", $name, "'|phone:'", $phone]);
        $guestEmail = $concat(["'guest:'", $name, "'|email:'", 'LOWER(TRIM(guest_email))']);
        $guestName = $concat(["'guest:'", $name, "'|no-contact'"]);
        $key = "CASE WHEN user_id IS NOT NULL THEN {$user} WHEN {$phone} <> '' THEN {$guestPhone} WHEN TRIM(COALESCE(guest_email, '')) <> '' THEN {$guestEmail} WHEN {$name} <> '' THEN {$guestName} ELSE NULL END";

        Schema::table('reservations', function (Blueprint $table) use ($sqlite, $key): void {
            // SQLite uses text bindings while MariaDB/MySQL require an exact byte comparison.
            $column = $sqlite
                ? $table->string('customer_group_key')->collation('BINARY')
                : $table->binary('customer_group_key', 2064);
            $column->nullable()->virtualAs($key);
            $table->index(['customer_group_key', 'deleted_at', 'starts_at'], 'reservations_customer_group_schedule_index');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropIndex('reservations_customer_group_schedule_index');
            $table->dropColumn('customer_group_key');
        });
    }
};
