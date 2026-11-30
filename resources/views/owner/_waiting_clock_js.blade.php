{{-- Spec 334: how long a page has waited without progress, the same on /owner/private, /item and /item/photo. Inside the
     object of their component, which has waitPaused(): whether the time stops now (a hidden tab, an open edit window). --}}
      // The time since the last progress (ms), also while a request is on its way. It is counted in steps of 1 s, and
      // only when it isn't paused at both ends of a step. A longer gap (the computer slept) counts as 5 s at most.
      clockMs:0, clockAt:0, clockPaused:false, clockTimer:null,
      startClock(){
        this.clockMs = 0; this.clockAt = Date.now(); this.clockPaused = this.waitPaused();
        this.runClock();
      },
      runClock(){
        clearTimeout(this.clockTimer);
        const now = Date.now();
        const paused = this.waitPaused();
        if (!paused && !this.clockPaused) this.clockMs += Math.max(0, Math.min(now - this.clockAt, 5000));
        this.clockAt = now; this.clockPaused = paused;
        this.clockTimer = setTimeout(() => this.runClock(), 1000);
      },
      stopClock(){
        clearTimeout(this.clockTimer); this.clockTimer = null;
      },
      // After 5 minutes, no new request starts. One that is on its way may end.
      waitIsOver(){
        this.runClock();
        return this.clockMs >= 5 * 60 * 1000;
      },
