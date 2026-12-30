const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');

test('public stylesheets contain no PHP source', () => {
  for (const file of fs.readdirSync('public/assets/css').filter(name=>name.endsWith('.css'))) {
    assert.doesNotMatch(fs.readFileSync('public/assets/css/'+file,'utf8'), /<\?(php|=)/i, file);
  }
});
test('servers stylesheet includes desktop, mobile and enrollment controls', () => {
  const css = fs.readFileSync('public/assets/css/servers.css','utf8');
  for(const selector of ['.sv-grid','.sv-metrics','#sv-detail','#sv-confirm','#sv-dialog','#sv-feedback','.sv-open']) {
    assert.ok(css.includes(selector),selector);
  }
  assert.match(css,/@media\s*\(max-width:\s*760px\)/);
  assert.equal(css.split('{').length,css.split('}').length);
});
