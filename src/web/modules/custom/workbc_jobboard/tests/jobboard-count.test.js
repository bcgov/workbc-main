const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../js/workbc_jobboard.js'), 'utf8');

function setup(counts, language = 'en') {
  const search = {
    querySelectorAll(selector) {
      assert.equal(selector, '.job-search__count');
      return counts;
    },
  };
  const html = { lang: language };
  const requests = [];
  const errors = [];
  let languageChanged;
  const Drupal = { behaviors: {} };
  const $ = () => {
    throw new Error('Unexpected jQuery call');
  };
  $.ajax = options => requests.push(options);
  const once = (id, selector) => selector === 'html' ? [html] : selector === '.job-search' ? [search] : [];
  const document = { documentElement: html, querySelectorAll: selector => search.querySelectorAll(selector) };
  const window = { addEventListener() {} };
  class MutationObserver {
    constructor(callback) { languageChanged = callback; }
    observe(element, options) {
      assert.equal(element, html);
      assert.equal(options.attributeFilter[0], 'lang');
    }
  }
  vm.runInNewContext(script, {
    Drupal, jQuery: $, once, document, window, MutationObserver,
    console: { error: (...args) => errors.push(args) },
  });
  Drupal.behaviors.jobBoard.attach({}, { jobboard: { totalJobs: '/jobs' } });
  return {
    requests, errors,
    setLanguage(value) {
      html.lang = value;
      languageChanged();
    },
  };
}

function count(value) {
  return { dataset: { jobCount: String(value) }, textContent: '' };
}

test('formats cached and API counts when the language changes', () => {
  const first = count(32920);
  const second = count(32920);
  const { requests, setLanguage } = setup([first, second]);

  assert.equal(first.textContent, (32920).toLocaleString('en-CA'));
  assert.equal(requests.length, 1);
  setLanguage('fr-CA');
  assert.equal(first.textContent, (32920).toLocaleString('fr-CA'));
  requests[0].success('32921');
  assert.equal(first.textContent, (32921).toLocaleString('fr-CA'));
  assert.equal(second.textContent, (32921).toLocaleString('fr-CA'));
  setLanguage('en');
  assert.equal(first.textContent, '32,921');
  assert.equal(second.textContent, '32,921');
});

test('formats the cached count on an initially French page', () => {
  const first = count(32920);
  setup([first], 'fr');
  assert.equal(first.textContent, (32920).toLocaleString('fr-CA'));
});

test('preserves a stale count until a valid API response arrives', () => {
  const first = { dataset: {}, textContent: '32,920' };
  const { requests, errors } = setup([first], 'fr');
  assert.equal(first.textContent, '32,920');
  assert.equal(errors.length, 1);
  requests[0].success(32921);
  assert.equal(first.textContent, (32921).toLocaleString('fr-CA'));
});

test('preserves the displayed count and logs invalid responses', () => {
  const first = count(32920);
  const { requests, errors } = setup([first], 'fr');

  for (const response of ['', null, -1, 1.5, '32,920', '123x']) {
    requests[0].success(response);
    assert.equal(first.textContent, (32920).toLocaleString('fr-CA'));
  }
  assert.equal(errors.length, 6);
  requests[0].success(0);
  assert.equal(first.textContent, '0');
});

test('does not request a count when the title has no placeholder', () => {
  assert.equal(setup([]).requests.length, 0);
});
