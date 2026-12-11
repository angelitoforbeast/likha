<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c, amendment 368c-5: the Facebook page id and the company of each new order, in a small side table (as
 * macro_output_telesms, spec 314-1). No DDL on macro_output: its FULLTEXT index allows no instant ALTER, and a table copy
 * would block the orders. No foreign key either (it would lock the big table when made and on every write).
 *
 * page_id: NULL when the order's page name has no page id in the page settings ("Page not in your page list").
 * host_scope: the company, NULL = the server's own (368a). Old orders get no row: no row = the server's company.
 * The page_id index serves the owner's list of orders saved with no page id. A plain CREATE TABLE: safe to rerun.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('macro_output_pages')) return;

        Schema::create('macro_output_pages', function (Blueprint $t) {
            $t->unsignedBigInteger('macro_output_id')->primary();
            $t->string('page_id', 32)->nullable();
            $t->string('host_scope', 20)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index('page_id', 'macro_output_pages_page_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('macro_output_pages');
    }
};
