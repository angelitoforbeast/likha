<?php

use App\Services\OrderEncode\PurchaseEventsTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 327: ang estado ng Purchase event ng bawat bagong order ng chat, sa sariling maliit na table (gaya ng
 * macro_output_telesms): isang row kada order, walang DDL at walang foreign key sa macro_output. Walang datos ng customer:
 * ang PSID ay binabasa mula sa row ng order sa oras ng padala.
 * Ang event_time, next_at at failed_at ay Unix seconds, kaya walang kinalaman ang time zone ng database. Ang value ay text
 * (eksaktong decimal). Ang page_name ay kopya ng PAGE ng order. Ang attempts ay ang bilang ng mga nasimulang tawag (hindi ito
 * bumababa). Ang target ay hash ng order_ref at page id, at ng address. Ang failed_at ay ang huling failure (null kapag walang
 * problema ang order), ang again_at ay ang dagdag na job na hindi pa tumatakbo, at ang trial_at ay ang napiling subok ng page.
 *
 * Ligtas ulitin (amendment 1). Sa MySQL, bawat DDL ay sariling commit (walang rollback ng buong migration), at bawat isa ay
 * buo o wala. Kapag huminto ito sa pagitan ng CREATE at ng huling index, hindi ito nakatala bilang tapos; ang ulit na takbo ay
 * nagdadagdag lang ng kulang na index. Ang table na may kulang o ibang column, primary key o index ay hindi ginagalaw: humihinto
 * ito nang may dahilan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(PurchaseEventsTable::NAME)) {
            Schema::create(PurchaseEventsTable::NAME, function (Blueprint $t) {
                $t->unsignedBigInteger('macro_output_id')->primary();
                $t->string('page_id', 32);
                // Eksakto ang paghahambing ng pangalan sa MySQL, gaya ng sa app.
                $t->string('page_name', 255)->collation(in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'utf8mb4_bin' : null);
                $t->string('value', 12)->nullable();
                $t->unsignedInteger('event_time');
                $t->string('state', 20);
                $t->unsignedInteger('next_at')->nullable();
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->string('target', 16)->nullable();
                $t->unsignedSmallInteger('http_status')->nullable();
                $t->string('error_code', 40)->nullable();
                $t->unsignedInteger('meta_code')->nullable();
                $t->unsignedInteger('meta_subcode')->nullable();
                $t->unsignedInteger('failed_at')->nullable();
                $t->unsignedInteger('again_at')->nullable();
                $t->unsignedInteger('trial_at')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->timestamps();
            });
        }

        if ($problems = PurchaseEventsTable::problems()) {
            throw new RuntimeException('The table ' . PurchaseEventsTable::NAME . ' exists but is not the one this migration makes, so nothing was changed: '
                . implode('; ', $problems) . '. Compare it by hand first; this migration never drops or rebuilds it.');
        }
        foreach (PurchaseEventsTable::missingIndexes() as $name) {
            Schema::table(PurchaseEventsTable::NAME, fn (Blueprint $t) => $t->index(PurchaseEventsTable::INDEXES[$name], $name));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(PurchaseEventsTable::NAME);
    }
};
