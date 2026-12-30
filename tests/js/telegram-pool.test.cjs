const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const importer = require('../../public/assets/js/outbound-import.js');

test('auto import on paste, reject invalid data and prevent double submission', () => {
  const events = {};
  let posts = 0;
  const form = {
    elements: {node:{}},
    addEventListener(key,fn) {events[key] = fn;},
    requestSubmit() {events.submit({preventDefault(){}});},
    submit() {posts++;}
  };
  const input = {addEventListener:form.addEventListener};
  const items = {'tg-add':form,'tg-link':input,'tg-note':{}};
  vm.runInNewContext(fs.readFileSync(require.resolve('../../public/assets/js/telegram-pool.js'),'utf8'), {
    window:{JaySubOutboundImport:importer}, document:{getElementById:id=>items[id]}
  });
  const paste = link => events.paste({preventDefault(){},clipboardData:{getData:()=>link}});
  paste('bad');
  assert.equal(posts,0);
  paste('vless://11111111-2222-4333-8444-555555555555@example.org:443?security=tls&type=xhttp&path=%2Fvideo#Jay');
  form.requestSubmit();
  assert.equal(posts,1);
  assert.equal(input.value,'');
  assert.equal(JSON.parse(form.elements.node.value).streamSettings.xhttpSettings.path,'/video');
});
