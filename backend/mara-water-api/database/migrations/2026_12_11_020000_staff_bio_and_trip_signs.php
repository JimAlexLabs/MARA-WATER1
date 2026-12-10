<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'initials')) {
                $table->string('initials', 8)->nullable()->after('last_name');
            }
            if (! Schema::hasColumn('users', 'spouse_name')) {
                $table->string('spouse_name')->nullable()->after('initials');
            }
            if (! Schema::hasColumn('users', 'relationship')) {
                $table->string('relationship', 80)->nullable()->after('spouse_name');
            }
            if (! Schema::hasColumn('users', 'related_user_id')) {
                $table->uuid('related_user_id')->nullable()->after('relationship');
            }
            if (! Schema::hasColumn('users', 'extra_phones')) {
                $table->string('extra_phones')->nullable()->after('phone');
            }
            if (! Schema::hasColumn('users', 'bio_notes')) {
                $table->text('bio_notes')->nullable()->after('address');
            }
        });

        Schema::table('driver_trips', function (Blueprint $table) {
            if (! Schema::hasColumn('driver_trips', 'salesperson_id')) {
                $table->uuid('salesperson_id')->nullable()->after('driver_id');
            }
            if (! Schema::hasColumn('driver_trips', 'driver_sign')) {
                $table->string('driver_sign', 8)->nullable()->after('notes');
            }
            if (! Schema::hasColumn('driver_trips', 'sales_sign')) {
                $table->string('sales_sign', 8)->nullable()->after('driver_sign');
            }
            if (! Schema::hasColumn('driver_trips', 'approver_sign')) {
                $table->string('approver_sign', 8)->nullable()->after('sales_sign');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['initials', 'spouse_name', 'relationship', 'related_user_id', 'extra_phones', 'bio_notes'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('driver_trips', function (Blueprint $table) {
            foreach (['salesperson_id', 'driver_sign', 'sales_sign', 'approver_sign'] as $col) {
                if (Schema::hasColumn('driver_trips', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
