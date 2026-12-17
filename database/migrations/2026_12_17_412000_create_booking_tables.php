<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 412: the booking tables, new and small (a plain `migrate`). Company as the tables since spec 368 carry it:
 * host_scope VARCHAR(20) NULL (NULL = the server's own company), and host_key = COALESCE(host_scope, '') where a unique
 * key must hold per company. A page is its page_key (Company::pageKey), so a page without a Facebook id works.
 *
 * appointments: one booking per page + staff member + start while it holds its time: the unique key (host_key, page_key,
 * staff_id, starts_at, slot_hold) with slot_hold 1 for a booking that holds its time and NULL once cancelled (NULLs never
 * collide in a unique key, so a cancelled booking frees its time). Custom fields are rows (appointment_fields), never
 * columns. Nothing here touches macro_output or any order table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('booking_services')) {
            Schema::create('booking_services', function (Blueprint $t) {
                $t->id();
                $t->string('host_scope', 20)->nullable();
                $t->string('page_key', 255);
                $t->string('page_name', 255);
                $t->string('name', 80);
                $t->unsignedSmallInteger('duration_min');
                $t->decimal('price', 12, 2)->nullable();
                $t->string('color', 20)->default('green');
                $t->boolean('active')->default(true);
                $t->unsignedSmallInteger('sort')->default(0);
                $t->json('fields')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
                $t->index(['page_key', 'host_scope', 'sort'], 'booking_services_page_idx');
            });
        }
        if (!Schema::hasTable('booking_staff')) {
            Schema::create('booking_staff', function (Blueprint $t) {
                $t->id();
                $t->string('host_scope', 20)->nullable();
                $t->string('page_key', 255);
                $t->string('page_name', 255);
                $t->string('name', 80);
                $t->string('title', 30)->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->json('services')->nullable();
                $t->boolean('active')->default(true);
                $t->unsignedSmallInteger('sort')->default(0);
                $t->timestamps();
                $t->index(['page_key', 'host_scope', 'sort'], 'booking_staff_page_idx');
            });
        }
        if (!Schema::hasTable('staff_hours')) {
            Schema::create('staff_hours', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('staff_id');
                $t->unsignedTinyInteger('weekday')->nullable(); // 0 = Sunday .. 6 = Saturday
                $t->date('date')->nullable();
                $t->string('start_time', 5)->nullable(); // HH:MM, Manila
                $t->string('end_time', 5)->nullable();
                $t->boolean('off')->default(false);
                $t->string('note', 120)->nullable();
                $t->timestamps();
                $t->index(['staff_id', 'date'], 'staff_hours_staff_date_idx');
                $t->index(['staff_id', 'weekday'], 'staff_hours_staff_weekday_idx');
            });
        }
        if (!Schema::hasTable('appointments')) {
            Schema::create('appointments', function (Blueprint $t) {
                $t->id();
                $t->string('host_scope', 20)->nullable();
                $t->string('host_key', 20)->virtualAs("coalesce(host_scope, '')");
                $t->string('page_key', 255);
                $t->string('page_name', 255);
                $t->string('page_id', 40)->nullable(); // the Facebook page id when known (inbox link, reminder)
                $t->unsignedBigInteger('service_id');
                $t->unsignedBigInteger('staff_id')->nullable();
                $t->string('psid', 40)->nullable();
                $t->string('customer_name', 120);
                $t->string('phone', 40)->nullable();
                $t->dateTime('starts_at');
                $t->dateTime('ends_at');
                $t->unsignedSmallInteger('duration_min');
                $t->string('status', 12)->default('pending'); // pending, confirmed, cancelled, no_show, done
                $t->string('source', 12)->default('messenger'); // messenger, manual
                $t->text('notes')->nullable();
                $t->string('cancel_reason', 300)->nullable();
                $t->dateTime('reminder_at')->nullable();
                $t->string('reminder_status', 12)->default('off'); // scheduled, sending, sent, failed, off
                $t->string('reminder_error', 255)->nullable();
                $t->dateTime('reminder_sent_at')->nullable();
                $t->boolean('clash')->default(false);
                $t->unsignedTinyInteger('slot_hold')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
                $t->unique(['host_key', 'page_key', 'staff_id', 'starts_at', 'slot_hold'], 'appointments_one_per_slot');
                $t->index(['page_key', 'starts_at'], 'appointments_page_start_idx');
                $t->index(['staff_id', 'starts_at'], 'appointments_staff_start_idx');
                $t->index(['reminder_status', 'reminder_at'], 'appointments_reminder_idx');
                $t->index(['page_key', 'psid'], 'appointments_page_psid_idx');
            });
        }
        if (!Schema::hasTable('appointment_fields')) {
            Schema::create('appointment_fields', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('appointment_id');
                $t->string('key', 40);
                $t->text('value')->nullable();
                $t->timestamps();
                $t->unique(['appointment_id', 'key']);
            });
        }
    }

    public function down(): void
    {
        foreach (['appointment_fields', 'appointments', 'staff_hours', 'booking_staff', 'booking_services'] as $t) Schema::dropIfExists($t);
    }
};
