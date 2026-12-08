// Alpine components the CSP build cannot express inline.
document.addEventListener('alpine:init', function () {
  // Inventory page: the "Adjust stock" modal.
  Alpine.data('inventoryAdjust', function () {
    return {
      adjust: { open: false, id: null, name: '', current: '', qty: '', loc: '', loading: false, reason: '', sn: false },
      openAdjust: function (id, name, current) {
        var loc = this.$root.querySelector('select[name="location_id"]');
        this.adjust = { open: true, id: id, name: name, current: current, qty: current, loc: loc ? loc.value : '', loading: false, reason: '', sn: false };
        this.loadStock();
      },
      loadStock: function () {
        var self = this, a = this.adjust, ticket = (this.ticket = (this.ticket || 0) + 1);
        a.loading = true;
        fetch(this.$root.getAttribute('data-onhand') + '&pid=' + encodeURIComponent(a.id) + '&loc=' + encodeURIComponent(a.loc || ''), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (ticket !== self.ticket) return;
            if (!d.ok) { if (window.bizz) window.bizz.error(d.error || 'Could not load the stock.'); return; }
            a.current = d.qty; a.qty = d.qty; a.sn = !!d.sn;
            self.$nextTick(function () { if (self.$refs.adjQty) self.$refs.adjQty.select(); });
          })
          .catch(function () { if (window.bizz) window.bizz.error('No connection. Try again.'); })
          .then(function () { if (ticket === self.ticket) a.loading = false; });
      },
      change: function () {
        var n = parseFloat(this.adjust.qty), c = parseFloat(this.adjust.current);
        return isNaN(n) || isNaN(c) ? 0 : Math.round((n - c) * 10000) / 10000;
      },
      noChange: function () { return this.adjust.loading || this.change() === 0; },
      isLoss: function () { return this.change() < 0; },
      isGain: function () { return this.change() > 0; },
      askSerials: function () { return this.adjust.sn && this.change() !== 0; },
      cannotSave: function () {
        var r = this.adjust.reason, ok = this.isLoss() ? ['damaged', 'expired', 'missing', 'correction'] : ['found', 'correction'];
        return this.noChange() || ok.indexOf(r) < 0;
      },
      changeText: function () {
        var d = this.change();
        return d === 0 ? 'No change yet' : (d > 0 ? 'Adds ' + d : 'Removes ' + (-d));
      },
      changeClass: function () {
        var d = this.change();
        return d > 0 ? 'text-success-fg' : (d < 0 ? 'text-danger-fg' : 'text-ink-3');
      },
    };
  });

});
