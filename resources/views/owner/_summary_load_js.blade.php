{{-- Specs 326 and 334: how /owner/private and /item get their numbers from item-summary, say how new they are, and
     save them as a snapshot. Inside the object of privateUI(). The page has load(), which calls loadNumbers(), and
     rangeQs(), the query of the selected range. $inLine: the status line also says "Calculating…" and the load error
     (/owner/private has rows for them in its table). --}}
      inLine: @json($inLine),
      // How the numbers load. 202 "calculating" (some day has no numbers) asks again every 3 s; calcSince is the update it asks for.
      // An HTTP error, a timeout or an unreadable answer is loadError, never an empty table. loadSeq is the newest load.
      calculating:false, calcReady:0, calcTotal:0, calcSince:'', calcSeen:'', loadError:'', loadSeq:0, pollTimer:null,
      // How new the rows on the screen are (fresh | aged | updating | newer | failed) and their times, which parts are
      // empty, whether their J&T days have different page mappings, the query they belong to (shownQs), the update they
      // wait for, how often to ask, and its last progress.
      updState:'', updAsOf:'', updAt:'', updEmpty:[], updMixed:false, shownQs:'', updSince:'', updEvery:5000, updReady:'',
      // When fresh rows are no longer fresh (freshAt), and the server's record for a snapshot of them: its id, its end
      // (snapAt, shown as snapUntil; snapEnded: it is over), and the rows as they were sent (text). ageTimer looks at
      // both times.
      freshAt:0, snapId:'', snapAt:0, snapUntil:'', snapEnded:false, snapRows:'', ageTimer:null,
      // How many notes, and how many changes of the edit window, are being saved, and whether the numbers must load
      // again because something was saved here.
      notesSaving:0, changesSaving:0, reloadDue:false,
      watched:false,   // watchPage() listens only once, also when init() runs twice

@include('owner._waiting_clock_js')
      // A hidden tab or an open edit window: the page asks for nothing, and the time doesn't count.
      waitPaused(){ return document.hidden || this.editing(); },

      // Whether the complete answer of the selected range is on the screen (also one without rows). Before that, no
      // rows, items, totals or counts are shown: they would be zeros, or those of other dates.
      hasNumbers(){
        return this.shownQs === this.rangeQs() && !this.calculating && !this.loadError;
      },

      // A new load: any older one, and its asking, stops.
      loadNumbers(forQs, forceRefreshFlag){
        this.calcSince = ''; this.calcSeen = ''; this.reloadDue = false;
        this.startClock();
        return this.askNumbers(forQs, ++this.loadSeq, forceRefreshFlag);
      },

      // Asks for the numbers (seq = the load it belongs to):
      // - 202: "Calculating…" without any numbers, also when those of the same range were on the screen: nothing says
      //   how old they are. The same question again in 3 s. It stops after 5 minutes without progress.
      // - 200: complete numbers show at once. If they are updating, pollUpdate() asks until one complete new answer is
      //   there, and then no more. Both use the one pollTimer.
      async askNumbers(forQs, seq, forceRefreshFlag){
        if (seq !== this.loadSeq) return;
        clearTimeout(this.pollTimer); this.pollTimer = null;
        this.loading = true; this.loadError = '';
        if (forQs !== this.shownQs && (this.shownQs || this.rows.length)) this.clearNumbers();   // of another range
        const qs = new URLSearchParams(forQs);
        if (forceRefreshFlag) qs.set('refresh', '1');
        qs.set('async', '1');
        qs.set('saved', '1');   // this page says how old its numbers are, so the server may send saved ones
        if (this.calcSince) qs.set('asked', this.calcSince);   // still the same update while it says "Calculating…"
        const askedAt = Date.now();
        try{
          const r = await fetch('{{ route('owner.private.item-summary') }}?'+qs.toString());
          if (seq !== this.loadSeq) return;
          if (r.status === 202) {
            let c = {};
            try { c = await r.json(); } catch (e) { c = {}; }
            if (seq !== this.loadSeq) return;
            if (this.waitIsOver()) throw new Error('no progress for 5 minutes');
            if (this.shownQs) this.clearNumbers();
            const seen = String(c.ready);
            if (this.calcSeen !== '' && seen !== this.calcSeen) this.startClock();   // progress
            this.calcSeen = seen;
            this.calculating = true;
            this.calcReady = Number(c.ready || 0);
            this.calcTotal = Number(c.total || 0);
            this.calcSince = this.calcSince || (c.update && c.update.since) || '';
            this.askAgain(forQs, seq);
            return;
          }
          if (!r.ok) throw new Error('HTTP ' + r.status + (r.status === 504 ? ', the server took too long' : ''));
          let j;
          try { j = await r.json(); } catch (e) { throw new Error('the answer could not be read'); }
          if (seq !== this.loadSeq) return;
          this.calculating = false;
          this.showNumbers(j, forQs, askedAt);
          if (this.updState === 'updating') {
            this.startClock();
            this.waitForUpdate(seq);
          }
          // Show cache freshness in the save banner kapag may explicit refresh. Until it is done, the status line says it.
          if (forceRefreshFlag && ['fresh', 'aged', ''].includes(this.updState)) {
            this.saveMsg = j._cache === 'hit' ? '✓ Cache hit (already fresh)' : '✓ Refreshed from database';
            setTimeout(() => { this.saveMsg = ''; }, 4000);
          }
        }catch(e){
          console.error(e);
          if (seq === this.loadSeq) this.loadFailed(forQs, e);
        }
        finally{ if (seq === this.loadSeq) this.loading = this.calculating; }
      },

      loadFailed(forQs, e){
        this.calculating = false; this.loading = false;
        this.stopClock();
        if (forQs === this.shownQs) return this.updateFailed();   // the same range's numbers stay
        this.clearNumbers();
        this.loadError = (e && e.message && e.message !== 'Failed to fetch') ? e.message : 'no answer from the server';
      },

      askAgain(forQs, seq){
        this.pollTimer = setTimeout(() => {
          if (seq !== this.loadSeq) return;
          if (this.waitPaused()) return this.askAgain(forQs, seq);
          if (this.waitIsOver()) return this.loadFailed(forQs, new Error('no progress for 5 minutes'));
          this.askNumbers(forQs, seq);
        }, 3000);
      },

      // Puts a complete answer on the screen: the query it belongs to, and when the page asked for it. Its times count
      // from there, so a slow answer is never called new, or offered as a snapshot, for too long.
      showNumbers(j, forQs, askedAt){
        const rows = j.rows||[];
        const u = j.update || {};
        const snap = u.snapshot || null;
        this.snapRows = snap ? JSON.stringify(rows) : '';
        this.rows = rows;
        this.skippedCount = j.skipped_count || 0;
        this.skippedPages = j.skipped_pages || [];
        this.isSingleDate = !!j.is_single_date;
        this.rangeDays    = Number(j.range_days || 1);
        // Sync UI toggle with server's echoed mode (CEO only).
        if (j.is_ceo && j.view_as) this.viewAs = j.view_as;
        this.shownQs = forQs;
        this.updState = u.state || ''; this.updAsOf = u.as_of || ''; this.updAt = u.updated_at || '';
        this.updEmpty = u.empty || []; this.updMixed = u.mixed_mappings === true;
        this.updSince = u.since || ''; this.updReady = '';
        this.stopClock();
        this.freshAt = u.fresh_for == null ? 0 : askedAt + 1000 * u.fresh_for;
        this.snapId = snap ? snap.id : ''; this.snapUntil = snap ? snap.until : '';
        this.snapAt = snap ? askedAt + 1000 * snap.seconds : 0;
        // null: the server couldn't keep its record. (Other users don't save snapshots.)
        this.snapEnded = this.isCeoView && this.updState === 'fresh' && u.snapshot === null;
        this.watchAge();
      },

      clearNumbers(){
        this.rows = [];
        this.skippedCount = 0; this.skippedPages = [];
        this.shownQs = ''; this.updState = ''; this.snapId = '';
      },

      updateFailed(){
        this.updState = 'failed'; this.snapId = '';
        this.stopClock();
      },

      // Ends "Updated" and the time to save a snapshot by itself, without a request. It looks at the clock at least
      // every 5 s while one of them is still going on, so it also sees that the computer slept.
      watchAge(){
        clearTimeout(this.ageTimer); this.ageTimer = null;
        const now = Date.now();
        if (this.updState === 'fresh' && this.freshAt && now >= this.freshAt) this.updState = 'aged';
        if (this.snapId && now >= this.snapAt) { this.snapId = ''; this.snapEnded = true; }
        const ends = [];
        if (this.updState === 'fresh' && this.freshAt) ends.push(this.freshAt);
        if (this.snapId) ends.push(this.snapAt);
        if (ends.length) this.ageTimer = setTimeout(() => this.watchAge(), Math.min(5000, Math.min(...ends) - now));
      },

      // The status line. All times are the server's, in Manila time.
      updText(){
        if (this.calculating) return this.inLine ? ('Calculating… ' + this.calcProgress()).trim() : '';
        if (this.loadError) return this.inLine ? 'Could not load the numbers.' : '';
        if (this.updState === 'updating') return 'Updating... numbers as of ' + this.updAsOf;
        if (this.updState === 'failed') {
          // The time is only that of the other parts.
          const empty = this.updEmpty.includes('jnt') ? ['J&T numbers are unavailable.'] : [];
          if (this.updEmpty.includes('projection')) empty.push('Projected RTS and Mira profit are unavailable.');
          return ['Could not update.', ...empty, (empty.length ? 'Other numbers' : 'Numbers') + ' as of ' + (this.updAsOf || this.updAt) + '.'].join(' ');
        }
        if (this.updState === 'newer') return 'Numbers as of ' + this.updAsOf + '. Newer changes came afterwards.';
        if (this.updState === 'aged') return 'Numbers as of ' + this.updAt + '. They may have changed since.';
        return this.updState === 'fresh' && this.updAt ? 'Updated ' + this.updAt : '';
      },

      // Beside it, while some days or parts of a day can be newer than others.
      updNote(){
        if (!['updating', 'newer', 'failed'].includes(this.updState)) return '';
        return 'Profit can be too high or too low until the update is complete.'
          + (this.updMixed ? ' J&T numbers may mix old and new page mappings until the update is complete.' : '');
      },

      canTryAgain(){ return this.updState === 'failed' || (this.inLine && this.loadError !== ''); },
      canLoadAgain(){ return ['aged', 'newer'].includes(this.updState) || (this.updState === 'fresh' && this.snapEnded); },

      // "Try again" and "Load again": a normal load of the selected range.
      retryLoad(){
        return this.load();
      },

      // "Calculating…": how much of the range is ready (the server counts each day's reads).
      calcProgress(){
        return this.calcTotal > 0 ? `(${Math.floor(100 * this.calcReady / this.calcTotal)}% ready)` : '';
      },

      // An open edit or note window (or row edit, or /item's stock or quote editor) works on the table: its rows aren't
      // replaced under it. The stock and quote editors are in a row: without numbers they aren't on the screen, so nobody
      // could close them.
      editing(){
        return this.editIdx >= 0 || this.edit.open || Object.keys(this).some(k => k.endsWith('Modal') && this[k] && this[k].open === true)
          || (this.shownQs !== '' && ['stockEdit', 'quoteForm'].some(k => this[k] && this[k].key));
      },

      waitForUpdate(seq){
        clearTimeout(this.pollTimer);
        this.pollTimer = setTimeout(() => this.pollUpdate(seq), this.updEvery);
      },

      // Asks whether the update of the rows on the screen is done. They stay as they are until the complete new ones
      // come. Then it stops, also when a day has changed again ("newer"): the server reads only for an open, a Refresh or
      // a save, once each. When it fails, or makes no progress for 5 minutes, they stay and the line says so.
      async pollUpdate(seq){
        if (seq !== this.loadSeq) return;
        this.pollTimer = null;
        if (this.waitPaused()) return this.waitForUpdate(seq);
        if (this.waitIsOver()) return this.updateFailed();
        const askedAt = Date.now();
        try {
          const r = await fetch('{{ route('owner.private.item-summary') }}?'+this.shownQs+'&async=1&saved=1&since='+encodeURIComponent(this.updSince));
          const j = await r.json();
          if (seq !== this.loadSeq) return;
          if (r.status === 202 && j.status !== 'failed') {
            if (!this.waitIsOver()) {
              const ready = j.status + ' ' + j.ready;
              if (this.updReady !== '' && ready !== this.updReady) this.startClock();   // progress
              this.updReady = ready;
              return this.waitForUpdate(seq);
            }
          } else if (r.status === 200) {
            if (this.editing()) return this.waitForUpdate(seq);
            return this.showNumbers(j, this.shownQs, askedAt);
          }
        } catch (e) {
          console.error(e);
        }
        if (seq === this.loadSeq) this.updateFailed();
      },

      // Leaving the page: no timer goes on and no answer counts any more. Back to a page that the browser kept as it
      // was, or to its tab: the line is right at once, and a kept page loads again.
      watchPage(){
        if (this.watched) return;
        this.watched = true;
        window.addEventListener('pagehide', () => this.stopLoading());
        window.addEventListener('pageshow', e => { if (e.persisted) { this.watchAge(); this.load(); } });
        document.addEventListener('visibilitychange', () => {
          this.watchAge();
          if (this.clockTimer) this.runClock();
        });
      },
      stopLoading(){
        this.loadSeq++;
        clearTimeout(this.pollTimer); this.pollTimer = null;
        clearTimeout(this.ageTimer); this.ageTimer = null;
        this.stopClock();
      },

      // Saves (or deletes) a note and returns the answer; an error is thrown. Meanwhile no snapshot can be saved. Then
      // the numbers load again, unless the answer says that nothing was saved.
      async postNote(url, body){
        this.notesSaving++;
        let saved = true;   // after no answer or an unclear one, it may have been saved
        try {
          const r = await fetch(url, {
            method:'POST',
            headers:{
              'Content-Type':'application/json',
              'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
              'Accept':'application/json',
            },
            body: JSON.stringify(body),
          });
          if (r.status >= 400 && r.status < 500) saved = false;
          const j = await r.json();
          if (r.ok && !j.ok) saved = false;
          if (!r.ok || !j.ok) throw new Error(j.message || ('HTTP '+r.status));
          return j;
        } finally {
          this.notesSaving--;
          if (saved) this.changedHere();
        }
      },

      // Something was saved on this page. An answer to a question from before now may not have it, so it doesn't count
      // any more (also the one that an update waits for), and nothing on the screen can be saved as a snapshot. The
      // numbers load again as soon as no window is open and nothing else is being saved.
      changedHere(){
        this.loadSeq++;
        this.snapId = ''; this.reloadDue = true;
        this.stopClock();
        this.reloadSoon();
      },
      savingHere(){ return this.notesSaving + this.changesSaving > 0; },
      reloadSoon(){
        clearTimeout(this.pollTimer);
        this.pollTimer = setTimeout(() => this.waitPaused() || this.savingHere() ? this.reloadSoon() : this.load(), 600);
      },

      // Why a snapshot can't be saved now, or ''. It is kept for good, so its rows must be complete, of the selected
      // dates, and up to date when the server sent them, or all of one update. The server has its own record of them
      // (snapId), for 10 minutes.
      snapshotWhy(){
        if (this.loadError) return 'Snapshot: there are no numbers to save.';
        if (this.notesSaving) return 'Snapshot: a note is being saved.';
        if (this.changesSaving) return 'A change is being saved.';
        if (this.loading || this.calculating || this.reloadDue || !this.shownQs) return 'Snapshot: the numbers are still loading.';
        if (this.shownQs !== this.rangeQs()) return 'Snapshot: the rows are not of the selected dates.';
        if (this.snapId) return '';
        if (this.updState === 'newer' && !this.snapEnded) return 'Snapshot: some of these numbers changed outside their update. Press Load again first.';
        return ['fresh', 'aged', 'newer'].includes(this.updState)
          ? 'Snapshot: these numbers can no longer be saved. Press Load again first.' : 'Snapshot: only when the update is complete.';
      },

      // A snapshot has exactly the rows that the server sent. If anything on the page has changed them, they load again
      // instead. (_… only opens a text.)
      snapshotReady(){
        if (JSON.stringify(this.rows, (k, v) => k.startsWith('_') ? undefined : v) === this.snapRows) return true;
        this.load();
        return false;
      },
