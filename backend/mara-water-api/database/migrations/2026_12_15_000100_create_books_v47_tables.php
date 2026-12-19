<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * v4.7 double-entry books. Additive only: no existing table changes.
 * A journal is never deleted; a correction is a reversing journal.
 * (source_table, source_id) ties every carried-over journal to the record
 * it came from, so re-running the carry-over never posts twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('books_journals')) {
            Schema::create('books_journals', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->date('entry_date');
                $table->string('memo', 300);
                $table->string('source', 40);
                $table->string('source_table', 60)->nullable();
                $table->string('source_id', 120)->nullable();
                $table->string('fingerprint', 64)->nullable();
                $table->uuid('reverses_id')->nullable();
                $table->uuid('reversed_by_id')->nullable();
                $table->string('reason', 300)->nullable();
                $table->uuid('posted_by')->nullable();
                $table->timestamps();
                $table->index('entry_date');
                $table->index('source');
                $table->index(['source_table', 'source_id']);
            });
        }

        if (! Schema::hasTable('books_lines')) {
            Schema::create('books_lines', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('journal_id');
                $table->string('account_code', 8);
                $table->decimal('debit', 14, 2)->default(0);
                $table->decimal('credit', 14, 2)->default(0);
                $table->string('memo', 200)->nullable();
                $table->index('journal_id');
                $table->index('account_code');
            });
        }

        if (! Schema::hasTable('paybill_imports')) {
            Schema::create('paybill_imports', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('file_name', 255);
                $table->unsignedInteger('rows_total')->default(0);
                $table->unsignedInteger('rows_new')->default(0);
                $table->unsignedInteger('rows_skipped')->default(0);
                $table->unsignedInteger('balance_breaks')->default(0);
                $table->decimal('opening_balance', 14, 2)->nullable();
                $table->decimal('closing_balance', 14, 2)->nullable();
                $table->dateTime('first_at')->nullable();
                $table->dateTime('last_at')->nullable();
                $table->uuid('uploaded_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('paybill_lines')) {
            Schema::create('paybill_lines', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('import_id');
                $table->string('receipt', 30)->unique();
                $table->dateTime('completed_at');
                $table->string('details', 300)->nullable();
                $table->string('status', 30)->nullable();
                $table->decimal('paid_in', 14, 2)->default(0);
                $table->decimal('withdrawn', 14, 2)->default(0);
                $table->decimal('balance', 14, 2)->nullable();
                $table->string('reason_type', 120)->nullable();
                $table->string('other_party', 200)->nullable();
                $table->string('payer_name', 150)->nullable();
                $table->string('account_text', 120)->nullable();
                $table->string('linked_txn', 40)->nullable();
                $table->string('kind', 20);
                $table->string('matched_type', 30)->nullable();
                $table->string('matched_id', 60)->nullable();
                $table->string('match_note', 300)->nullable();
                $table->uuid('matched_by')->nullable();
                $table->timestamps();
                $table->index('completed_at');
                $table->index('kind');
            });
        }

        if (! Schema::hasTable('paybill_withdrawal_splits')) {
            Schema::create('paybill_withdrawal_splits', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('paybill_line_id');
                $table->string('use', 30);
                $table->string('account_code', 8);
                $table->decimal('amount', 14, 2);
                $table->string('note', 300)->nullable();
                $table->uuid('created_by')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();
                $table->index('paybill_line_id');
            });
        }

        if (! Schema::hasTable('stock_lots')) {
            Schema::create('stock_lots', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->unsignedInteger('lot_no')->unique();
                $table->date('received_on');
                $table->string('supplier', 150)->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('stock_lot_items')) {
            Schema::create('stock_lot_items', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('lot_id');
                $table->string('kind', 20);
                $table->string('size', 10)->nullable();
                $table->string('description', 200);
                $table->decimal('qty', 14, 3)->nullable();
                $table->decimal('amount', 14, 2)->default(0);
                $table->decimal('units_per_bale', 10, 3)->nullable();
                $table->string('source_ref', 60)->nullable();
                $table->timestamps();
                $table->index('lot_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['stock_lot_items', 'stock_lots', 'paybill_withdrawal_splits', 'paybill_lines', 'paybill_imports', 'books_lines', 'books_journals'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
