const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../js/workbc_jobboard.js'), 'utf8');

function setup(counts) {
  const search = { counts };
  const requests = [];
  const errors = [];
  const Drupal = { behaviors: {} };
  const $ = (selector, context) => {
    assert.equal(selector, '.job-search__count');
    assert.equal(context, search);
    return {
      length: search.counts.length,
      text(value) {
        search.counts.forEach(count => { count.text = value; });
      },
    };
  };
  $.ajax = options => requests.push(options);
  const once = (id, selector) => selector === '.job-search' ? [search] : [];
  vm.runInNewContext(script, {
    Drupal, jQuery: $, once, console: { error: (...args) => errors.push(args) },
  });
  Drupal.behaviors.jobBoard.attach({}, { jobboard: { totalJobs: '/jobs' } });
  return { requests, errors };
}

test('updates each count without changing translated heading content', () => {
  const count = { text: '32\u202f920' };
  const secondCount = { text: '32 920' };
  const { requests } = setup([count, secondCount]);

  assert.equal(requests.length, 1);
  requests[0].success('32921');
  assert.equal(count.text, '32,921');
  assert.equal(secondCount.text, '32,921');
});

test('preserves the displayed count and logs invalid responses', () => {
  const count = { text: '32\u202f920' };
  const { requests, errors } = setup([count]);

  for (const response of ['', null, -1, 1.5, '32,920', '123x']) {
    requests[0].success(response);
    assert.equal(count.text, '32\u202f920');
  }
  assert.equal(errors.length, 6);
  requests[0].success(0);
  assert.equal(count.text, '0');
});

test('does not request a count when the title has no placeholder', () => {
  assert.equal(setup([]).requests.length, 0);
});
