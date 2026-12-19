<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 412: one booking. starts_at / ends_at are Manila time (the app's timezone). slot_hold is 1 while the booking holds
 * its time and NULL once cancelled: the unique key (host_key, page_key, staff_id, starts_at, slot_hold) refuses a second
 * booking of the same staff member and start, and a cancelled one frees it (NULLs never collide). Customer name, phone,
 * notes and field values are untrusted text: shown as text only, never logged.
 *
 * Spec 444: the kind of entry is its source: messenger (the chat), manual (staff, before 444, and the bot's desk),
 * walk_in and phone (the desk), block (a staff member's blocked time: no service, status blocked while it holds its
 * time, cancelled once unblocked). Visit statuses add arrived. hold_until: until when a pending Messenger booking made
 * since 444 holds its time (NULL = no expiry). Every change is a row of appointment_history.
 */
class Appointment extends Model
{
    public const STATUSES = ['pending' => 'Pending confirmation', 'confirmed' => 'Confirmed', 'arrived' => 'Arrived', 'done' => 'Completed', 'no_show' => 'No-show',
        'cancelled' => 'Cancelled', 'blocked' => 'Blocked'];
    /** The statuses that still expect the customer (a reminder is sent, the hours count it as a clash). */
    public const ACTIVE = ['pending', 'confirmed'];
    /** Spec 444: the statuses the card's status control sets (back and forth); cancelled only through Cancel. */
    public const VISIT = ['pending', 'confirmed', 'arrived', 'done', 'no_show'];
    public const SOURCES = ['messenger' => 'Messenger', 'manual' => 'Manual', 'walk_in' => 'Walk-in', 'phone' => 'Phone', 'block' => 'Blocked time'];
    /** Spec 444: the sources the desk's Add booking takes (Messenger only comes from the chat). */
    public const DESK_SOURCES = ['walk_in', 'phone'];
    public const BLOCK = 'block';
    /** Spec 447: skipped = not sent, with the reason in reminder_error (e.g. "Time already passed"). */
    public const REMINDER = ['scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped', 'off' => 'Off'];
    /**
     * Spec 444: field rows the system writes (never a service's custom field, never shown as one). Spec 447: the
     * reminder preset, the customer's reply to the reminder and the times last offered for a reschedule. Spec 449: the
     * cancel question asked after a typed cancel ({at, chat}).
     */
    public const SYSTEM_FIELDS = ['contact_name', 'request_key', 'reminder_preset', 'reply_status', 'reschedule_offers', 'cancel_ask'];
    /**
     * Spec 447: the customer's reply to the reminder (appointment_fields key reply_status; no row = none yet). Never the
     * visit status. The contract with spec 446 (Needs attention): these three values, no other.
     */
    public const REPLY_STATUSES = ['awaiting_reply' => 'Awaiting reply', 'reconfirmed' => 'Reconfirmed', 'reschedule_requested' => 'Reschedule requested'];

    protected $table = 'appointments';

    protected $fillable = ['host_scope', 'page_key', 'page_name', 'page_id', 'service_id', 'staff_id', 'psid', 'customer_name', 'phone', 'starts_at', 'ends_at',
        'duration_min', 'status', 'source', 'notes', 'cancel_reason', 'reminder_at', 'reminder_status', 'reminder_error', 'reminder_sent_at', 'reminded_starts', 'clash', 'slot_hold',
        'hold_until', 'created_by', 'updated_by'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'reminder_at' => 'datetime', 'reminder_sent_at' => 'datetime', 'hold_until' => 'datetime',
        'duration_min' => 'integer', 'service_id' => 'integer', 'staff_id' => 'integer', 'clash' => 'boolean', 'slot_hold' => 'integer'];

    public function fieldRows(): HasMany
    {
        return $this->hasMany(AppointmentField::class, 'appointment_id');
    }

    /**
     * Amendment 412-3 (b): the start times ("Y-m-d H:i", Manila) the reminder was already sent for.
     * @return list<string>
     */
    public function remindedStarts(): array
    {
        $list = json_decode((string) ($this->reminded_starts ?? ''), true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** The start as the reminders key it ("Y-m-d H:i"). */
    public function startKey(): string
    {
        return $this->starts_at instanceof \DateTimeInterface ? $this->starts_at->format('Y-m-d H:i') : substr((string) $this->starts_at, 0, 16);
    }

    public function active(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Spec 444: a blocked time, not a booking. */
    public function isBlock(): bool
    {
        return $this->source === self::BLOCK;
    }
}
