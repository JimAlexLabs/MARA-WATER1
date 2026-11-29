<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 7: debt tickets + payments, COP columns, sale_kind, min price,
 * refill archive section, wage cap soft-disable flag, QA chlorine settings.
 * Reversible — down() drops only what this migration added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debt_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('ticket_no')->unique();
            $table->uuid('customer_id')->nullable()->index();
            $table->string('customer_name')->nullable();
            $table->date('taken_at');
            $table->date('expected_pay_at')->nullable();
            $table->decimal('agreed_amount', 14, 2);
            $table->decimal('balance', 14, 2);
            $table->string('status', 20)->default('open')->index(); // open|partial|cleared|archived
            $table->text('notes')->nullable();
            $table->boolean('items_pending')->default(false);
            $table->uuid('legacy_debt_id')->nullable()->index();
            $table->uuid('cleared_order_id')->nullable()->index();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('debt_ticket_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('debt_ticket_id')->index();
            $table->uuid('sku_id')->nullable()->index();
            $table->decimal('qty_bales', 12, 2)->default(0);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('line_amount', 14, 2)->default(0);
            $table->boolean('below_min_price')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('debt_ticket_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('debt_ticket_id')->index();
            $table->date('paid_at');
            $table->decimal('amount', 14, 2);
            $table->uuid('recorded_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'sale_kind')) {
                $table->string('sale_kind', 32)->default('sale')->after('sale_channel');
            }
            if (!Schema::hasColumn('orders', 'debt_ticket_id')) {
                $table->uuid('debt_ticket_id')->nullable()->after('sale_kind')->index();
            }
            if (!Schema::hasColumn('orders', 'stock_lot_tag')) {
                $table->string('stock_lot_tag', 64)->nullable()->after('debt_ticket_id');
            }
            if (!Schema::hasColumn('orders', 'archived_at')) {
                $table->timestamp('archived_at')->nullable()->after('deleted_at');
            }
        });

        Schema::table('order_items', function (Blueprint $table) {
            if (!Schema::hasColumn('order_items', 'cop_per_bale')) {
                $table->decimal('cop_per_bale', 12, 4)->nullable();
            }
            if (!Schema::hasColumn('order_items', 'gross_profit')) {
                $table->decimal('gross_profit', 14, 2)->nullable();
            }
            if (!Schema::hasColumn('order_items', 'below_min_price')) {
                $table->boolean('below_min_price')->default(false);
            }
        });

        if (Schema::hasTable('driver_trip_sale_items')) {
            Schema::table('driver_trip_sale_items', function (Blueprint $table) {
                if (!Schema::hasColumn('driver_trip_sale_items', 'cop_per_bale')) {
                    $table->decimal('cop_per_bale', 12, 4)->nullable();
                }
                if (!Schema::hasColumn('driver_trip_sale_items', 'gross_profit')) {
                    $table->decimal('gross_profit', 14, 2)->nullable();
                }
                if (!Schema::hasColumn('driver_trip_sale_items', 'below_min_price')) {
                    $table->boolean('below_min_price')->default(false);
                }
            });
        }

        if (Schema::hasTable('debts')) {
            Schema::table('debts', function (Blueprint $table) {
                if (!Schema::hasColumn('debts', 'archived_at')) {
                    $table->timestamp('archived_at')->nullable();
                }
                if (!Schema::hasColumn('debts', 'archive_reason')) {
                    $table->string('archive_reason')->nullable();
                }
                if (!Schema::hasColumn('debts', 'debt_ticket_id')) {
                    $table->uuid('debt_ticket_id')->nullable()->index();
                }
            });
        }

        if (Schema::hasTable('refill_tallies')) {
            Schema::table('refill_tallies', function (Blueprint $table) {
                if (!Schema::hasColumn('refill_tallies', 'section')) {
                    $table->string('section', 32)->default('current')->index();
                }
                if (!Schema::hasColumn('refill_tallies', 'archived_at')) {
                    $table->timestamp('archived_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('water_tests')) {
            Schema::table('water_tests', function (Blueprint $table) {
                if (!Schema::hasColumn('water_tests', 'baseline_tds')) {
                    $table->decimal('baseline_tds', 10, 2)->nullable()->after('tds');
                }
            });
        }

        Schema::create('sku_production_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('sku_id')->unique();
            $table->decimal('cop_per_bale', 12, 4);
            $table->json('breakdown_json')->nullable();
            $table->timestamp('effective_from')->nullable();
            $table->timestamps();
        });

        // Seed settings (idempotent).
        $seeds = [
            'min_bale_price' => 350,
            'qa_chlorine_target_mg_l' => 0.200,
            'qa_chlorine_max_mg_l' => 2.0,
            'qa_require_daily_for_production' => true,
            'production_wage_per_bale' => 12,
            'production_wage_cap_enabled' => false,
            'planning_facts' => [
                'driver_salary' => 18000,
                'sales_salary' => 16000,
                'manager_salary' => 18000,
                'cleaning' => 4000,
                'bonuses' => 0,
                'finalis' => 0,
                'jim_stipend' => 0,
                'weekly_fuel' => 25000,
                'electricity_month' => 45000,
                'airtime' => 3000,
                'internet' => 2000,
                'parking_month' => 1000,
            ],
            'floor_prices_by_size' => [
                '0.5' => 360,
                '1' => 360,
                '1.5' => 370,
                '5' => 350,
                '10' => 350,
                '20' => 350,
            ],
        ];
        foreach ($seeds as $key => $value) {
            $exists = DB::table('settings')->where('key', $key)->exists();
            if (!$exists) {
                DB::table('settings')->insert([
                    'key' => $key,
                    'value' => json_encode($value),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sku_production_costs');
        Schema::dropIfExists('debt_ticket_payments');
        Schema::dropIfExists('debt_ticket_items');
        Schema::dropIfExists('debt_tickets');

        Schema::table('orders', function (Blueprint $table) {
            foreach (['sale_kind', 'debt_ticket_id', 'stock_lot_tag', 'archived_at'] as $col) {
                if (Schema::hasColumn('orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('order_items', function (Blueprint $table) {
            foreach (['cop_per_bale', 'gross_profit', 'below_min_price'] as $col) {
                if (Schema::hasColumn('order_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        if (Schema::hasTable('driver_trip_sale_items')) {
            Schema::table('driver_trip_sale_items', function (Blueprint $table) {
                foreach (['cop_per_bale', 'gross_profit', 'below_min_price'] as $col) {
                    if (Schema::hasColumn('driver_trip_sale_items', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
        if (Schema::hasTable('debts')) {
            Schema::table('debts', function (Blueprint $table) {
                foreach (['archived_at', 'archive_reason', 'debt_ticket_id'] as $col) {
                    if (Schema::hasColumn('debts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
        if (Schema::hasTable('refill_tallies')) {
            Schema::table('refill_tallies', function (Blueprint $table) {
                foreach (['section', 'archived_at'] as $col) {
                    if (Schema::hasColumn('refill_tallies', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
        if (Schema::hasTable('water_tests') && Schema::hasColumn('water_tests', 'baseline_tds')) {
            Schema::table('water_tests', function (Blueprint $table) {
                $table->dropColumn('baseline_tds');
            });
        }
    }
};
