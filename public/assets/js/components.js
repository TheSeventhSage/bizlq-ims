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
      adjust: { open: false, id: null, name: '' },
      openAdjust: function (id, name) { this.adjust = { open: true, id: id, name: name }; },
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
