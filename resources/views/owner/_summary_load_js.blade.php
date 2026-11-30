{{-- Specs 326 and 334: how /owner/private and /item get their numbers from item-summary, say how new they are, and
     save them as a snapshot. Inside the object of privateUI(). The page has load(), which calls loadNumbers(), and
     rangeQs(), the query of the selected range. $inLine: the status line also says "Calculating…" and the load error
     (/owner/private has rows for them in its table). --}}
      inLine: @json($inLine),
      // How the numbers load. 202 "calculating" (some day has no numbers) asks again every 3 s; calcSince is the update it asks for.
      // An HTTP error, a timeout or an unreadable answer is loadError, never an empty table. loadSeq is the newest load.
      calculating:false, calcReady:0, calcTotal:0, calcSince:'', calcSeen:'', calcWaited:0, loadError:'', loadSeq:0, pollTimer:null,
      // How new the rows on the screen are (fresh | aged | updating | newer | failed) and their times, the query they
      // belong to (shownQs), the update they wait for, how often to ask, and how long there has been no progress (ms).
      updState:'', updAsOf:'', updAt:'', shownQs:'', updSince:'', updEvery:5000, updReady:'', updWaited:0,
      // When fresh rows are no longer fresh (freshAt), and the server's record for a snapshot of them: its id, its end
      // (snapAt, shown as snapUntil), and the rows as they were sent (text). ageTimer looks at both times.
      freshAt:0, snapId:'', snapAt:0, snapUntil:'', snapRows:'', ageTimer:null,
      watched:false,   // watchPage() listens only once, also when init() runs twice

      // A new load: any older one, and its asking, stops.
      loadNumbers(forQs, forceRefreshFlag){
        this.calcSince = ''; this.calcSeen = ''; this.calcWaited = 0;
        return this.askNumbers(forQs, ++this.loadSeq, forceRefreshFlag);
      },

      // Asks for the numbers (seq = the load it belongs to):
      // - 202: "Calculating…", and the same question again in 3 s. A hidden tab doesn't ask, and that time doesn't
      //   count. It stops after 5 minutes without progress.
      // - 200: complete numbers show at once. If they are updating, pollUpdate() asks until one complete new answer is
      //   there, and then no more. Both use the one pollTimer.
      async askNumbers(forQs, seq, forceRefreshFlag){
        if (seq !== this.loadSeq) return;
        clearTimeout(this.pollTimer); this.pollTimer = null;
        this.loading = true; this.loadError = '';
        if (forQs !== this.shownQs) this.updState = '';   // the line is about the rows of another range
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
            const seen = String(c.ready);
            this.calcWaited = seen === this.calcSeen ? this.calcWaited + 3000 : 0;
            this.calcSeen = seen;
            if (this.calcWaited >= 5 * 60 * 1000) throw new Error('no progress for 5 minutes');
            this.calculating = true;
            this.calcReady = Number(c.ready || 0);
            this.calcTotal = Number(c.total || 0);
            this.calcSince = this.calcSince || (c.update && c.update.since) || '';
            this.clearNumbers();
            this.askAgain(forQs, seq);
            return;
          }
          if (!r.ok) throw new Error('HTTP ' + r.status + (r.status === 504 ? ', the server took too long' : ''));
          let j;
          try { j = await r.json(); } catch (e) { throw new Error('the answer could not be read'); }
          if (seq !== this.loadSeq) return;
          this.calculating = false;
          this.showNumbers(j, forQs, askedAt);
          if (this.updState === 'updating') this.waitForUpdate(seq);
          // Show cache freshness in the save banner kapag may explicit refresh. Until it is done, the status line says it.
          if (forceRefreshFlag && ['fresh', 'aged', ''].includes(this.updState)) {
            this.saveMsg = j._cache === 'hit' ? '✓ Cache hit (already fresh)' : '✓ Refreshed from database';
            setTimeout(() => { this.saveMsg = ''; }, 4000);
          }
        }catch(e){
          console.error(e);
          if (seq !== this.loadSeq) return;
          this.calculating = false;
          if (forQs === this.shownQs) {
            this.updateFailed();   // the same range's numbers stay
          } else {
            this.clearNumbers();
            this.loadError = (e && e.message && e.message !== 'Failed to fetch') ? e.message : 'no answer from the server';
          }
        }
        finally{ if (seq === this.loadSeq) this.loading = this.calculating; }
      },

      askAgain(forQs, seq){
        this.pollTimer = setTimeout(() => document.hidden ? this.askAgain(forQs, seq) : this.askNumbers(forQs, seq), 3000);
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
        this.updSince = u.since || ''; this.updReady = ''; this.updWaited = 0;
        this.freshAt = u.fresh_for == null ? 0 : askedAt + 1000 * u.fresh_for;
        this.snapId = snap ? snap.id : ''; this.snapUntil = snap ? snap.until : '';
        this.snapAt = snap ? askedAt + 1000 * snap.seconds : 0;
        this.watchAge();
      },

      clearNumbers(){
        this.rows = [];
        this.shownQs = ''; this.updState = ''; this.snapId = '';
      },

      updateFailed(){
        this.updState = 'failed'; this.snapId = '';
      },

      // Ends "Updated" and the time to save a snapshot by itself, without a request. It looks at the clock at least
      // every 5 s while one of them is still going on, so it also sees that the computer slept.
      watchAge(){
        clearTimeout(this.ageTimer); this.ageTimer = null;
        const now = Date.now();
        if (this.updState === 'fresh' && this.freshAt && now >= this.freshAt) this.updState = 'aged';
        if (this.snapId && now >= this.snapAt) this.snapId = '';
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
        if (this.updState === 'failed') return 'Could not update. Numbers as of ' + (this.updAsOf || this.updAt) + '.';
        if (this.updState === 'newer') return 'Numbers as of ' + this.updAsOf + '. Newer changes: press Refresh.';
        if (this.updState === 'aged') return 'Numbers as of ' + this.updAt + '. They may have changed since.';
        return this.updState === 'fresh' && this.updAt ? 'Updated ' + this.updAt : '';
      },

      // Beside it, while some days or parts of a day can be newer than others.
      updNote(){
        return ['updating', 'newer', 'failed'].includes(this.updState) ? 'Profit can be too high or too low until the update is complete.' : '';
      },

      canTryAgain(){ return this.updState === 'failed' || (this.inLine && this.loadError !== ''); },
      canLoadAgain(){ return this.updState === 'aged'; },

      // "Try again" and "Load again": a normal load of the selected range.
      retryLoad(){
        return this.load();
      },

      // "Calculating…": how much of the range is ready (the server counts each day's reads).
      calcProgress(){
        return this.calcTotal > 0 ? `(${Math.floor(100 * this.calcReady / this.calcTotal)}% ready)` : '';
      },

      // An open edit or note window (or row edit, or /item's stock or quote editor) works on the table: its rows aren't replaced under it.
      editing(){
        return this.editIdx >= 0 || this.edit.open || Object.keys(this).some(k => k.endsWith('Modal') && this[k] && this[k].open === true)
          || ['stockEdit', 'quoteForm'].some(k => this[k] && this[k].key);
      },

      waitForUpdate(seq){
        clearTimeout(this.pollTimer);
        this.pollTimer = setTimeout(() => this.pollUpdate(seq), this.updEvery);
      },

      // Asks whether the update of the rows on the screen is done. They stay as they are until the complete new ones
      // come. Then it stops, also when a day has changed again ("newer"): the server reads only for an open, a Refresh or
      // a save, once each. When it fails, or makes no progress for 5 minutes, they stay and the line says so. A hidden tab and an
      // open edit window ask for nothing, and that time doesn't count.
      async pollUpdate(seq){
        if (seq !== this.loadSeq) return;
        this.pollTimer = null;
        if (document.hidden || this.editing()) return this.waitForUpdate(seq);
        const askedAt = Date.now();
        try {
          const r = await fetch('{{ route('owner.private.item-summary') }}?'+this.shownQs+'&async=1&saved=1&since='+encodeURIComponent(this.updSince));
          const j = await r.json();
          if (seq !== this.loadSeq) return;
          if (r.status === 202 && j.status !== 'failed') {
            const ready = j.status + ' ' + j.ready;
            this.updWaited = ready === this.updReady ? this.updWaited + this.updEvery : 0;
            this.updReady = ready;
            if (this.updWaited < 5 * 60 * 1000) return this.waitForUpdate(seq);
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
        document.addEventListener('visibilitychange', () => this.watchAge());
      },
      stopLoading(){
        this.loadSeq++;
        clearTimeout(this.pollTimer); this.pollTimer = null;
        clearTimeout(this.ageTimer); this.ageTimer = null;
      },

      // Why a snapshot can't be saved now, or ''. It is kept for good, so it needs rows that were up to date when the
      // server sent them, of the selected dates. The server has its own record of them (snapId), for 10 minutes.
      snapshotWhy(){
        if (this.loadError) return 'Snapshot: there are no numbers to save.';
        if (this.loading || this.calculating || !this.shownQs) return 'Snapshot: the numbers are still loading.';
        if (this.shownQs !== this.rangeQs()) return 'Snapshot: the rows are not of the selected dates.';
        if (this.snapId) return '';
        return ['fresh', 'aged'].includes(this.updState)
          ? 'Snapshot: these numbers can no longer be saved. Press Refresh first.' : 'Snapshot: only when the line says "Updated".';
      },

      // A snapshot has exactly the rows that the server sent. A note that was saved on this page since then isn't in
      // them, so the numbers load first, with the note. False: they can't be saved yet. (_… only opens a text.)
      async snapshotReady(){
        if (JSON.stringify(this.rows, (k, v) => k.startsWith('_') ? undefined : v) === this.snapRows) return true;
        await this.load();
        if (this.snapshotWhy() === '') return true;
        if (this.updState === 'updating' || this.calculating) this.saveMsg = 'Your note came after these numbers, so they are loading again. Save when the line says "Updated".';
        return false;
      },
