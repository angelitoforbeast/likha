{{-- Spec 351: the creative preview modal's Alpine state and helpers (members of an object literal), shared by
     /owner/private and /ads_manager/daily-output. Moved here unchanged from /owner/private. --}}
      // Creative preview modal — opened by clicking campaign/adset/ad name
      // sa expanded campaigns panel. Lazy-fetches creative content via
      // /ads_manager/creative-preview, then renders 3-section modal:
      //   1. FB post iframe embed (via ad_link)
      //   2. Body + headline (text backup)
      //   3. Messenger UI mockup (page + welcome msg + quick replies)
      creativeModal: {
        open: false,
        loading: false,
        error: null,
        level: null,    // 'campaign' | 'adset' | 'ad'
        id: null,
        data: null,     // server response payload
        pick: 0,       // spec 254: which of data.creatives is shown
      },

      // ── Creative preview modal helpers ──────────────────────────────────
      // Opens the modal at given level/id, fetches creative data, renders.
      // entityName/pageName are optimistically passed so the header shows
      // immediately instead of waiting for fetch to finish.
      async openCreativePreview(level, id, entityName, pageName){
        if (!level || !id) return;
        this.creativeModal.open    = true;
        this.creativeModal.loading = true;
        this.creativeModal.error   = null;
        this.creativeModal.level   = level;
        this.creativeModal.id      = String(id);
        this.creativeModal.pick    = 0;
        // Optimistic header (overridden by server response)
        this.creativeModal.data    = { entity_name: entityName || '', page_name: pageName || '', creative: {} };
        try {
          const url = '/ads_manager/creative-preview?level=' + encodeURIComponent(level) + '&id=' + encodeURIComponent(id);
          const r = await fetch(url, { headers: { 'Accept': 'application/json' } });
          const j = await r.json();
          if (!r.ok || !j.ok) { this.creativeModal.error = j.message || 'Fetch failed'; return; }
          this.creativeModal.data = j;
        } catch (e) {
          this.creativeModal.error = 'Network error: ' + e.message;
        } finally {
          this.creativeModal.loading = false;
        }
      },

      // First letter of page name for the avatar circle. Falls back to '?'.
      pageInitial(pageName) {
        const s = (pageName || '').trim();
        return s ? s.charAt(0).toUpperCase() : '?';
      },

      // Deterministic color per page name — same page always gets same avatar
      // color. Uses a small HSL palette for variety.
      avatarColor(pageName) {
        const s = (pageName || 'Page').toString();
        let hash = 0;
        for (let i = 0; i < s.length; i++) hash = ((hash << 5) - hash + s.charCodeAt(i)) | 0;
        const hue = Math.abs(hash) % 360;
        return 'hsl(' + hue + ', 55%, 50%)';
      },

      // Convert an ad_link (FB post / reel / video URL) to the FB plugins
      // iframe src. Falls back to the original URL if it doesn't match a
      // known FB pattern (iframe will likely show an error but the "Open
      // on Facebook" button still works).
      fbEmbedSrc(adLink) {
        if (!adLink) return '';
        // Strip query/hash to normalize
        const clean = adLink.split('#')[0].split('?')[0];
        const encoded = encodeURIComponent(adLink);
        // FB plugin width — narrower (380) para magfit sa 3-col modal layout.
        // Reels + videos use the video plugin; posts + photos use post plugin.
        if (/facebook\.com\/(reel|watch|.*\/videos)/i.test(clean)) {
          return 'https://www.facebook.com/plugins/video.php?href=' + encoded + '&show_text=true&width=380';
        }
        return 'https://www.facebook.com/plugins/post.php?href=' + encoded + '&width=380&show_text=true';
      },
