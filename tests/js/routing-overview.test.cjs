const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/assets/js/app.js', 'utf8');
const block = source.slice(source.indexOf("  const routingPage = document.querySelector('.routing-modern');"), source.indexOf('  const outboundPage ='));
class El {
  constructor(tag='div') {this.tag=tag;this.children=[];this.dataset={};this.handlers={};this.textContent='';}
  append(...children){this.children.push(...children);}
  replaceChildren(){this.children=[];}
  setAttribute(){}
  addEventListener(name,fn){this.handlers[name]=fn;}
  querySelectorAll(tag){return this.children.flatMap(c=>[...(c.tag===tag?[c]:[]),...c.querySelectorAll(tag)]);}
}
function start(fail=false){
  const els=new Map(), page=new El(), requests=[];
  const get=id=>{if(!els.has(id))els.set(id,new El());return els.get(id);};
  const document={querySelector:()=>page,getElementById:get,createElement:tag=>new El(tag)};
  const rule=(raw)=>({raw,destination:raw.outboundTag});
  const data={
    1:[rule({type:'field',outboundTag:'api'}),rule({type:'field',outboundTag:'one'})],
    2:[rule({outboundTag:'api',type:'field'}),rule({type:'field',outboundTag:'two'})],
  };
  vm.runInNewContext(block,{document,fetch:async(url,opts)=>{
    requests.push({url,method:opts.method||'GET'});
    if(url.endsWith('/panels'))return {ok:true,json:async()=>({ok:true,panels:[{id:1,name:'A'},{id:2,name:'B'}]})};
    const id=Number(url.split('/').at(-2));
    return {ok:!(fail&&id===2),json:async()=>fail&&id===2?{ok:false,error:'offline'}:{ok:true,rules:data[id]}};
  },window:{confirm:()=>false}});
  return {get,requests};
}
const settle=()=>new Promise(resolve=>setImmediate(resolve));
test('selected panels group identical full rules at actual priority and show differences',async()=>{
  const {get,requests}=start();
  await settle();
  const cards=get('rm-rules').children;
  assert.equal(cards.length,2);
  assert.equal(cards[0].children[0].children[2].textContent,'مشترک 2/2');
  assert.equal(cards[0].children.length,2);
  assert.equal(cards[1].children[0].children[2].textContent,'متفاوت');
  assert.equal(cards[1].children.length,3);
  assert.equal(get('rm-loaded').textContent,'2/2');
  assert.equal(get('routing-swap-5-6-apply').disabled,true);
  assert.ok(requests.every(r=>r.method==='GET'));
  const check=get('routing-panel-list').children[1].children[0];
  check.checked=false;check.handlers.change();await settle();
  assert.equal(get('rm-loaded').textContent,'1/1');
  assert.equal(get('rm-rules').children[1].children[0].children[2].textContent,'مشترک 1/1');
});
test('failed reads are shown and never counted as identical',async()=>{
  const {get}=start(true);await settle();
  assert.equal(get('rm-loaded').textContent,'1/2');
  assert.equal(get('rm-errors').hidden,false);
  assert.match(get('rm-errors').children[0].textContent,/offline/);
  assert.equal(get('rm-rules').children[0].children[0].children[2].textContent,'اطلاعات ناقص');
  assert.equal(get('routing-swap-5-6-apply').disabled,true);
});
