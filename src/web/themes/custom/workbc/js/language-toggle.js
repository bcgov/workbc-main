/**
 * This language toggle between English and French invokes Google Translate to do its job
 * UNLESS the Drupal settings include a `languageToggle` key, in which case it uses those settings to
 * redirect between English page and French page.
 */
(function (Drupal, $, once) {
  const KEY_LANGUAGE_TOGGLE = 'WorkBC.languageToggle';
  let isFrench;
  let translationRequest = 0;

	Drupal.behaviors.languageToggle = {
    attach: function (context, settings) {
      once('languageToggle', 'html', context).forEach(function() {
        window.addEventListener('pageshow', pageLoad);
        window.addEventListener('pagehide', pageUnload);
        window.addEventListener('beforeunload', pageUnload);
      });

      function pageUnload() {
        window.gt_translate_script?.remove();
        window.gt_translate_script = null;
      }

      once('languageToggle', 'app-root[jbsearch]', context).forEach(function() {
        window.addEventListener('load', jobFindPageChanges);
        window.addEventListener('hashchange', jobFindPageChanges);
      });

      if (isFrench === undefined) {
        const googtrans = document.cookie
          .split("; ")
          .find((row) => row.startsWith("googtrans="))
          ?.split("=")[1];

        // Detect language from the Drupal settings, session, or Google cookie.
        isFrench =
          settings.languageToggle?.isFrench === true ||
          window.sessionStorage.getItem(KEY_LANGUAGE_TOGGLE) === 'fr' ||
          googtrans === '/en/fr';
        window.sessionStorage.setItem(KEY_LANGUAGE_TOGGLE, isFrench ? 'fr' : 'en');
      }

      function updateLanguageLinks() {
        $('.language-toggle-link.nav-link, .language-toggle-link.mm-listitem__text').text(isFrench ? 'English' : 'Français')
          .attr('lang', isFrench ? 'en' : 'fr');

        $('#breadcrumb-label').text(isFrench ? "Fil d'Ariane" : 'Breadcrumb')
          .attr('lang', isFrench ? 'fr' : 'en');

        if (isFrench) {
          $('.french-callout-french').addClass('is-hidden');
          $('.french-callout-english').removeClass('is-hidden');
        }
        else {
          $('.french-callout-french').removeClass('is-hidden');
          $('.french-callout-english').addClass('is-hidden');
        }
      }

      updateLanguageLinks();

      // Handle switching languages from either account menu.
      $(once('languageToggle', '.language-toggle-link', context)).on('click', (e) => {
        e.preventDefault();
        isFrench = !isFrench;
        window.sessionStorage.setItem(KEY_LANGUAGE_TOGGLE, isFrench ? 'fr' : 'en');

        if ('languageToggle' in settings) {
          window.location = settings.languageToggle.url;
          return;
        }

        updateLanguageLinks();
        if (window.location.hash.startsWith('#/job-details/')) {
          const $jobLanguage = $('app-job-detail #job-language');
          if ($jobLanguage.length && $jobLanguage.is(':checked') !== isFrench) {
            $jobLanguage.click();
          }
          doGTranslate();
        }
        else {
          doGTranslate();
        }
      });

      // Handle selecting the Google Translate dropdown.
      $(once('languageToggle', '.gt_selector', context)).on('change', (e) => {
        const lang = $(e.target).val();
        if ('languageToggle' in settings) {
          if (
            (lang === 'en|fr' && !settings.languageToggle.isFrench) ||
            (lang === 'en|en' && settings.languageToggle.isFrench)
          ) {
            window.sessionStorage.setItem(KEY_LANGUAGE_TOGGLE, lang.split('|')[1]);
            window.location = settings.languageToggle.url;
            return;
          }
        }
        isFrench = lang === 'en|fr';
        window.sessionStorage.setItem(KEY_LANGUAGE_TOGGLE, isFrench ? 'fr' : 'en');
        updateLanguageLinks();
      });

      // Handle initial page load.
      function pageLoad() {
        updateLanguageLinks();

        if ('languageToggle' in settings) {
          // Redirect to correct language if needed.
          if (isFrench !== settings.languageToggle.isFrench) {
            window.location = settings.languageToggle.url;
            return;
          }

          // Set the Google Translate widget.
          doGTranslate();
        }
        else {
          // Set the Google Translate widget.
          doGTranslate();
        }
      }

      // Handle special case for Job Board detail screen.
      function jobFindPageChanges() {
        if (window.location.hash.startsWith('#/job-details/')) {
          doGTranslate();

          // Sync the Job Board language toggle with ours.
          waitForEl('app-job-detail #job-language', () => {
            $(once('languageToggle', 'app-job-detail #job-language')).each(function() {
              if ($(this).is(':checked') !== isFrench) {
                this.click();
              }

              $(this).on('change', (e) => {
                isFrench = e.target.checked;
                window.sessionStorage.setItem(
                  KEY_LANGUAGE_TOGGLE, isFrench ? 'fr' : 'en'
                );
                updateLanguageLinks();
                doGTranslate();
              });
            });
          });
        }
        else {
          doGTranslate();
        }
      }

      // Activate Google Translate.
      async function doGTranslate() {
        const request = ++translationRequest;
        const lang = isFrench ? 'en|fr' : 'en|en';
        const script = window.gt_translate_script;

        if (script && !window.__GT?.translator) {
          try {
            await new Promise((resolve, reject) => {
              function cleanup() {
                script.removeEventListener('load', onLoad);
                script.removeEventListener('error', onError);
              }

              function onLoad() {
                cleanup();
                resolve();
              }

              function onError() {
                cleanup();
                reject(new Error('Google Translate failed to load'));
              }

              script.addEventListener('load', onLoad);
              script.addEventListener('error', onError);
            });
          }
          catch (error) {
            console.error('[Language toggle]', error);
            return;
          }
        }

        if (request !== translationRequest) return;

        $('.gt_selector', context).val(lang).each(function() {
          this.dispatchEvent(new Event('change'));
        });
      }

      // Wait for an element to be available before calling a function.
      function waitForEl(selector, callback) {
        if ($(selector).length) {
          callback();
        } else {
          setTimeout(function() {
            waitForEl(selector, callback);
          }, 100);
        }
      }
    }
  }
})(Drupal, jQuery, once);
