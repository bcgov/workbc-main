/**
 * This language toggle between English and French invokes Google Translate to do its job
 * UNLESS the Drupal settings include a `languageToggle` key, in which case it uses those settings to
 * redirect between English page and French page.
 */
(function (Drupal, $, once) {
  const KEY_LANGUAGE_TOGGLE = 'WorkBC.languageToggle';
  let isFrench;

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
        $('.language-toggle-link.nav-link').text(isFrench ? 'English' : 'Français')
          .attr('lang', isFrench ? 'en' : 'fr');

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
        console.log("jobFindPageChanges")
        if (window.location.hash.startsWith('#/job-details/')) {
          console.log("#/job-details/")
          doGTranslate();

          // Sync the Job Board language toggle with ours.
          waitForEl('app-job-detail #job-language', () => {
            console.log("waitForEl app-job-detail #job-language")
            if (isFrench) $('app-job-detail #job-language').click();

            $(once('languageToggle', 'app-job-detail #job-language')).on('change', (e) => {
              console.log("change app-job-detail #job-language")
              isFrench = $(e.target).prop('checked');
              window.sessionStorage.setItem(KEY_LANGUAGE_TOGGLE, isFrench ? 'fr' : 'en');
              updateLanguageLinks();
              doGTranslate();
            });
          });
        }
        else {
          doGTranslate();
        }
      }

      // Activate / reset Google Translate.
      function doGTranslate(reset = false) {
          const lang = isFrench && !reset ? 'en|fr' : 'en|en';
          $('.gt_selector', context).val(lang).each(function() {
            if (!reset) this.dispatchEvent(new Event("change"));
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
