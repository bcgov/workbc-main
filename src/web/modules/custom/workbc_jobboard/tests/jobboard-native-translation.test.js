const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const template = fs.readFileSync(
  path.join(__dirname, '../templates/node-page-jobboard-findjobs.html.twig'), 'utf8'
);
const script = template.match(/<script>([\s\S]*?)<\/script>/)[1];

function setup(language, cookie = '') {
  let elements = [];
  let backLabel = null;
  let onMutation;
  let onChange;
  const app = {
    querySelectorAll: () => elements,
    querySelector: () => backLabel,
  };
  class HTMLSelectElement {
    constructor(value) { this.value = value; }
    matches(selector) { return selector === '.gt_selector'; }
  }
  class MutationObserver {
    constructor(callback) { onMutation = callback; }
    observe(target, options) {
      assert.equal(target, app);
      assert.equal(options.childList, true);
      assert.equal(options.characterData, true);
      assert.equal(options.subtree, true);
    }
  }
  vm.runInNewContext(script, {
    document: {
      currentScript: { previousElementSibling: app },
      cookie,
      addEventListener(event, callback, capture) {
        assert.equal(event, 'change');
        assert.equal(capture, true);
        onChange = callback;
      },
    },
    sessionStorage: { getItem: () => language },
    HTMLSelectElement,
    MutationObserver,
  });
  return {
    render() {
      const classes = new Set();
      elements = [{ classList: {
        toggle(name, enabled) {
          if (enabled) classes.add(name);
          else classes.delete(name);
        },
      } }];
      onMutation();
      return classes;
    },
    renderBackLabel(text) {
      const textNode = { nodeType: 3, nodeValue: text };
      backLabel = {
        firstChild: textNode,
        childNodes: [textNode],
        get textContent() { return textNode.nodeValue; },
        set textContent(value) { textNode.nodeValue = value; },
      };
      onMutation();
      return backLabel;
    },
    mutate: () => onMutation(),
    select(value) { onChange({ target: new HTMLSelectElement(value) }); },
  };
}

test('protects native content on initial French renders and component replacements', () => {
  const app = setup('fr');
  assert.equal(app.render().has('notranslate'), true);
  assert.equal(app.render().has('notranslate'), true);
});

test('recognizes the French cookie on a fresh session', () => {
  assert.equal(setup(null, 'other=1; googtrans=/en/fr').render().has('notranslate'), true);
});

test('updates exclusion before dropdown translation and permits other languages', () => {
  const app = setup('en');
  const classes = app.render();
  assert.equal(classes.has('notranslate'), false);
  app.select('en|fr');
  assert.equal(classes.has('notranslate'), true);
  app.select('en|es');
  assert.equal(classes.has('notranslate'), false);
  app.select('en|fr');
  assert.equal(classes.has('notranslate'), true);
  app.select('en|en');
  assert.equal(classes.has('notranslate'), false);
});

test('localizes the search back label without affecting native content protection', () => {
  const app = setup('fr');
  const classes = app.render();
  const label = app.renderBackLabel('Job Search Results');
  assert.equal(label.textContent, "Résultats de recherche d'emploi");
  assert.equal(classes.has('notranslate'), true);

  app.select('en|en');
  assert.equal(label.textContent, 'Job Search Results');
  assert.equal(classes.has('notranslate'), false);
  app.select('en|fr');
  assert.equal(label.textContent, "Résultats de recherche d'emploi");

  label.textContent = 'Job Search Results';
  app.mutate();
  assert.equal(label.textContent, "Résultats de recherche d'emploi");
});

test('leaves other back destinations unchanged', () => {
  const app = setup('fr');
  const label = app.renderBackLabel('Saved Jobs');
  assert.equal(label.textContent, 'Saved Jobs');
  app.select('en|en');
  assert.equal(label.textContent, 'Saved Jobs');
  label.textContent = 'Recommended Jobs';
  app.select('en|fr');
  assert.equal(label.textContent, 'Recommended Jobs');
});
