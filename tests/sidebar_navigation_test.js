// node tests/sidebar_navigation_test.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const code = fs.readFileSync(path.join(__dirname, '../sidebar.php'), 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1];
function makeClasses(...initial) {
  const classes = new Set(initial);
  return {
    contains: name => classes.has(name),
    toggle(name, force) {
      const next = force === undefined ? !classes.has(name) : !!force;
      if (next) classes.add(name); else classes.delete(name);
      return next;
    }
  };
}
const groups = ['estoque', 'manutencao', 'relatorios', 'cadastros', 'configuracoes'].map((name, i) => {
  const attrs = {'aria-controls': name, 'aria-expanded': String(i === 0)};
  return {
    attrs, classList: makeClasses(...(i === 0 ? ['open'] : [])),
    content: {classList: makeClasses(...(i === 0 ? ['is-open'] : []))},
    getAttribute: k => attrs[k],
    setAttribute: (k, v) => { attrs[k] = v; },
    addEventListener: (event, callback) => { if (event === 'click') groups[i].click = callback; }
  };
});
const sidebar = {querySelectorAll: () => groups, classList: makeClasses()};
const window = {};
const document = {
  getElementById(id) { return id === 'sidebar' ? sidebar : groups.find(g => g.attrs['aria-controls'] === id)?.content; },
  querySelector: () => null,
  addEventListener(event, cb) { if (event === 'DOMContentLoaded') cb(); }
};
vm.runInNewContext(code, {document, window});
function verify(index) {
  groups.forEach((g, i) => {
    assert.equal(g.classList.contains('open'), i === index);
    assert.equal(g.content.classList.contains('is-open'), i === index);
    assert.equal(g.attrs['aria-expanded'], String(i === index));
  });
}
verify(0);
groups[1].click(); verify(1);
groups[2].click(); verify(2);
groups[2].click(); verify(-1);
groups[4].click(); verify(4);
groups[0].click(); verify(0);
console.log('OK: accordion exclusivo e aria-expanded sincronizado');
