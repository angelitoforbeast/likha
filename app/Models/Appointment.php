<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 412: one booking. starts_at / ends_at are Manila time (the app's timezone). slot_hold is 1 while the booking holds
 * its time and NULL once cancelled: the unique key (host_key, page_key, staff_id, starts_at, slot_hold) refuses a second
 * booking of the same staff member and start, and a cancelled one frees it (NULLs never collide). Customer name, phone,
 * notes and field values are untrusted text: shown as text only, never logged.
 */
class Appointment extends Model
{
    public const STATUSES = ['pending' => 'Pending', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled', 'no_show' => 'No-show', 'done' => 'Done'];
    /** The statuses that still expect the customer (a reminder is sent, the hours count it as a clash). */
    public const ACTIVE = ['pending', 'confirmed'];
    public const SOURCES = ['messenger' => 'Messenger', 'manual' => 'Manual'];
    public const REMINDER = ['scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed', 'off' => 'Off'];

    protected $table = 'appointments';

    protected $fillable = ['host_scope', 'page_key', 'page_name', 'page_id', 'service_id', 'staff_id', 'psid', 'customer_name', 'phone', 'starts_at', 'ends_at',
        'duration_min', 'status', 'source', 'notes', 'cancel_reason', 'reminder_at', 'reminder_status', 'reminder_error', 'reminder_sent_at', 'reminded_starts', 'clash', 'slot_hold',
        'created_by', 'updated_by'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'reminder_at' => 'datetime', 'reminder_sent_at' => 'datetime', 'duration_min' => 'integer',
        'service_id' => 'integer', 'staff_id' => 'integer', 'clash' => 'boolean', 'slot_hold' => 'integer'];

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
}
