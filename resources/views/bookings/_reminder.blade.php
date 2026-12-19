{{--
  Spec 447: the booking card's Messenger reminder and its editors (included inside the Bookings page script, so it uses
  the page's el / lbl / inp / sel / iconLine / dialog / api). The reminder goes to the chat contact; walk-in, phone and
  blocks have no Messenger chat. Each booking picks a preset (1 day, 2 days, 4 hours, 2 hours, 1 hour before, or a
  custom date and time, Manila); no pick = the page's reminder. The reply line shows the customer's answer.
--}}
    /** The card's reminder section: recipient, due time (Manila), status (and why it failed or was skipped), the reply. */
    function reminderBox(b) {
      const r = b.reminder;
      if (!r || !r.messenger) {
        const none = el('div', 'bk-rem bk-rem-nochat');
        const head = el('div', 'bk-rem-head'); head.append(el('b', null, 'Appointment reminder'), el('span', 'bk-rem-st', 'No Messenger chat'));
        none.append(head, el('div', 'bk-rem-lead', b.kind === 'block' ? 'A blocked time has no reminder.' : 'Added at the desk (' + (b.source_label || 'staff') + '): no Messenger reminder.'));
        return none;
      }
      const rem = el('div', 'bk-rem bk-rem-' + r.status);
      rem.append(el('div', 'bk-rem-src', 'Messenger'));
      const head = el('div', 'bk-rem-head'); head.append(el('b', null, 'Appointment reminder'), el('span', 'bk-rem-st', r.status_label)); rem.append(head);
      const grid = el('dl', 'bk-rem-grid');
      const row = (k, v, cls) => { if (v === null || v === undefined || v === '') return; grid.append(el('dt', null, k), el('dd', cls || null, v)); };
      row('To', r.recipient);
      row('When', r.preset_label);
      row(r.status === 'sent' ? 'Sent' : 'Due', r.status === 'sent' && r.sent_label ? r.sent_label : r.due_label);
      if (r.reason) row(r.status === 'skipped' ? 'Skipped' : 'Failed', r.reason, 'bk-rem-why');
      else if (r.status === 'off' && r.note) row('Off', r.note === 'off by staff' ? 'Turned off by staff' : r.note);
      row('Reply', r.reply_label, 'bk-rem-reply bk-rem-reply-' + (r.reply_status || ''));
      rem.append(grid);
      if (r.can_edit && b.actions.includes('reminder')) { const a = el('button', 'bk-link', 'Edit reminder'); a.type = 'button'; a.onclick = () => editReminder(b); rem.append(a); }
      return rem;
    }

    /** The preset picker and its custom date and time (Manila); used by Edit reminder and Edit booking. */
    function reminderPick(b) {
      const r = b.reminder;
      const box = el('div', 'bk-rem-pick');
      const pick = sel('reminder_preset', [...(r.preset === 'default' ? [['default', r.preset_label]] : []), ...r.presets.map((p) => [p.value, p.label])], r.preset);
      const at = inp('datetime-local', 'reminder_at', r.preset === 'custom' && r.at ? r.at.replace(' ', 'T') : '', { step: 300 });
      const atLbl = lbl('Custom date and time (Manila)', at);
      const sync = () => { atLbl.hidden = pick.value !== 'custom'; };
      pick.addEventListener('change', sync); sync();
      box.append(lbl('Reminder', pick), atLbl);
      return box;
    }

    /** The chosen preset as the request fields, or null when it stays as it is (the page default kept). */
    function reminderInput(fd, b) {
      const p = String(fd.get('reminder_preset') || 'default');
      if (p === 'default') return null;
      const at = String(fd.get('reminder_at') || '').replace('T', ' ');
      if (p === 'custom' && !at) throw new Error('Pick the custom date and time.');
      if (p === b.reminder.preset && (p !== 'custom' || at === b.reminder.at)) return null;
      return p === 'custom' ? { reminder_preset: p, reminder_at: at } : { reminder_preset: p };
    }

    function editReminder(b) {
      const r = b.reminder;
      dialog('Edit reminder', (body) => {
        body.append(el('p', 'bk-hint', 'Sent once in Messenger to ' + r.recipient + ', before the ' + b.time + ' booking. Manila time. It asks them to confirm or ask for another time.'));
        body.append(reminderPick(b));
      }, 'Save reminder', async (f) => {
        const fd = new FormData(f);
        const p = String(fd.get('reminder_preset') || 'default');
        if (p === 'default') throw new Error('Pick when to send the reminder.');
        const at = String(fd.get('reminder_at') || '').replace('T', ' ');
        if (p === 'custom' && !at) throw new Error('Pick the custom date and time.');
        await api('PATCH', '/bookings/appointments/' + b.id, { action: 'reminder', reminder_preset: p, ...(p === 'custom' ? { reminder_at: at } : {}) });
        return 'Reminder saved.';
      }, { label: 'Turn off', run: async () => { await api('PATCH', '/bookings/appointments/' + b.id, { action: 'reminder', reminder_off: true }); return 'Reminder turned off.'; } });
    }
