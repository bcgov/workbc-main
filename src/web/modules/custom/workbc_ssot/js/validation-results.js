(function (Drupal, once) {
  async function loadResults(link, target, appendPage) {
    if (target.dataset.loading === 'true') {
      return;
    }
    target.dataset.loading = 'true';
    target.setAttribute('aria-busy', 'true');
    const error = target.querySelector('.ssot-validation-load-error');
    if (error) {
      error.remove();
    }
    try {
      const url = new URL(link.href);
      url.searchParams.set('ajax', '1');
      const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      if (!response.ok) {
        throw new Error(`Validation request failed: ${response.status}`);
      }
      const result = await response.json();
      if (typeof result.html !== 'string') {
        throw new Error('Invalid validation response.');
      }
      if (appendPage) {
        const template = document.createElement('template');
        template.innerHTML = result.html;
        const nextPage = template.content.querySelector('.ssot-validation-row-page');
        if (!nextPage) {
          throw new Error('Invalid validation page.');
        }
        nextPage.querySelectorAll('[data-validation-direction="previous"]').forEach((previous) => previous.remove());
        Drupal.detachBehaviors(link);
        link.remove();
        target.after(nextPage);
        Drupal.attachBehaviors(nextPage.parentElement);
        const firstSummary = nextPage.querySelector('summary');
        if (firstSummary) {
          firstSummary.focus();
        }
      } else {
        Drupal.detachBehaviors(target);
        target.innerHTML = result.html;
        target.dataset.loaded = 'true';
        Drupal.attachBehaviors(target);
      }
    } catch (error) {
      const message = document.createElement('p');
      message.className = 'ssot-validation-load-error';
      message.setAttribute('role', 'alert');
      message.textContent = Drupal.t('Validation results could not be loaded. Close and reopen the row, or use the link to retry.');
      target.appendChild(message);
      Drupal.announce(message.textContent);
    } finally {
      target.dataset.loading = 'false';
      target.removeAttribute('aria-busy');
    }
  }

  Drupal.behaviors.ssotValidationResults = {
    attach(context) {
      once('ssot-validation-row', 'details[data-validation-row]', context).forEach((details) => {
        const content = details.querySelector('.ssot-validation-row-content');
        const link = content.querySelector('.ssot-validation-load-row');
        details.addEventListener('toggle', () => {
          if (details.open && content.dataset.loaded !== 'true') {
            loadResults(link, content, false);
          }
        });
        link.addEventListener('click', (event) => {
          event.preventDefault();
          loadResults(link, content, false);
        });
      });
      once('ssot-validation-page', '.ssot-validation-page-link[data-validation-direction="next"]', context).forEach((link) => {
        link.addEventListener('click', (event) => {
          event.preventDefault();
          loadResults(link, link.closest('.ssot-validation-row-page'), true);
        });
      });
    },
  };
})(Drupal, once);
