/*
 * Alpine components that need real JavaScript. The CSP build of Alpine (assets/vendor/alpine.csp.min.js)
 * cannot evaluate arrow functions, statements or object methods written inside an HTML attribute, so
 * anything beyond a property read, an assignment or a simple call lives here and the markup just names
 * it: x-data="flashMessage". Page-specific components (stockIntake, poForm, payPoll) register
 * themselves from their own page script. Loaded before Alpine, on every page that uses Alpine.
 */
document.addEventListener('alpine:init', function () {
  // The auto-dismissing flash banner in the app shell.
  Alpine.data('flashMessage', function () {
    return {
      show: true,
      init: function () {
        var self = this;
        setTimeout(function () { self.show = false; }, 5000);
      },
    };
  });

  // Inventory page: the "Adjust stock" modal.
  Alpine.data('inventoryAdjust', function () {
    return {
      adjust: { open: false, id: null, name: '', current: '0', qty: '0' },
      openAdjust: function (id, name, current) {
        this.adjust = { open: true, id: id, name: name, current: current, qty: current };
        this.$nextTick(function () { if (this.$refs.adjQty) this.$refs.adjQty.select(); }.bind(this));
      },
      change: function () {
        var n = parseFloat(this.adjust.qty), c = parseFloat(this.adjust.current);
        return isNaN(n) || isNaN(c) ? 0 : Math.round((n - c) * 10000) / 10000;
      },
      noChange: function () { return this.change() === 0; },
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

  // Closing stock: validate the count form, then ask before closing the day.
  Alpine.data('closeConfirm', function () {
    return {
      confirmClose: false,
      askClose: function () { if (this.$refs.closeForm.reportValidity()) this.confirmClose = true; },
      submitClose: function () { this.$refs.closeForm.submit(); },
    };
  });
});
