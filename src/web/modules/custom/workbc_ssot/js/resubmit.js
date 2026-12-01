(function (Drupal, once) {
  Drupal.behaviors.ssotResubmit = {
    attach: function (context) {
      once('ssot-resubmit', 'form[data-ssot-resubmit]', context).forEach(function (form) {
        const button = form.querySelector('[data-ssot-resubmit-submit]');
        if (button) {
          form.requestSubmit(button);
        }
      });
    }
  };
})(Drupal, once);
