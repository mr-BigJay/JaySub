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
function start(fail=false, edit=false, shared=false, mismatch=false,bell=false){
  const els=new Map(), page=new El(), requests=[];
  const get=id=>{if(!els.has(id))els.set(id,new El());return els.get(id);};
  const document={querySelector:()=>page,getElementById:get,createElement:tag=>new El(tag)};
  const rule=(raw)=>({raw,destination:raw.outboundTag});
  const data={
    1:[rule({type:'field',outboundTag:'api'}),rule({type:'field',outboundTag:'one'})],
    2:[rule({outboundTag:'api',type:'field'}),rule({type:'field',outboundTag:'two'})],
  };
  if(edit)data[1]=Array.from({length:6},(_,i)=>rule({type:'field',outboundTag:'target'+i}));
  if(shared){data[2]=data[1].slice();if(mismatch)[data[2][4],data[2][5]]=[data[2][5],data[2][4]];}
  if(bell){
    data[1].push(rule({outboundTag:'Sadra2054'}));
    for(let i=2;i<=8;i++)data[i]=data[1].slice();
    for(const id of [7,8])data[id].splice(6,0,rule({outboundTag:'DEIR'}));
    [data[8][2],data[8][3]]=[data[8][3],data[8][2]];
  }
  vm.runInNewContext(block,{document,fetch:async(url,opts)=>{
    requests.push({url,method:opts.method||'GET',body:opts.body});
    if(url.endsWith('/rules/save'))return {ok:true,json:async()=>({ok:true,msg:'saved'})};
    if(url.endsWith('/panels'))return {ok:true,json:async()=>({ok:true,panels:Object.keys(data).map(id=>({id:Number(id),name:'Panel '+id}))})};
    const id=Number(url.split('/').at(-2));
    return {ok:!(fail&&id===2),json:async()=>fail&&id===2?{ok:false,error:'offline'}:{ok:true,rules:data[id],edit_enabled:edit,shared_edit_enabled:shared,revision:'rev'}};
  },window:{confirm:()=>edit}});
  return {get,requests,document};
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

test('single-panel editor reorders only unlocked rules and saves an explicit draft',async()=>{
  const {get,requests}=start(false,true);await settle();
  const check=get('routing-panel-list').children[1].children[0];
  check.checked=false;check.handlers.change();await settle();
  let cards=get('rm-rules').children;
  assert.equal(cards.length,6);
  assert.equal(cards[3].children[0].children[2].textContent,'🔒 ثابت');
  assert.equal(get('rm-save').disabled,true);
  assert.equal(cards[4].children[0].children[3].disabled,true);
  cards[5].children[0].children[3].handlers.click();
  cards=get('rm-rules').children;
  assert.equal(cards[4].children[0].children[1].textContent,'target5');
  assert.equal(get('rm-save').disabled,false);
  await get('rm-save').handlers.click();
  const req=requests.find(r=>r.method==='POST');
  assert.ok(req);
  assert.deepEqual(JSON.parse(req.body).draft.map(r=>r.index),[0,1,2,3,5,4]);
  assert.equal(JSON.parse(req.body).revision,'rev');
});

test('matching selected panels save one common draft with only selected IDs',async()=>{
  const {get,requests}=start(false,true,true);await settle();
  assert.equal(get('rm-view-mode').textContent,'ویرایش مشترک 2 پنل');
  get('rm-rules').children[5].children[0].children[3].handlers.click();
  await get('rm-save').handlers.click();
  const posts=requests.filter(r=>r.method==='POST');
  assert.equal(posts.length,1);
  assert.equal(posts[0].url,'/admin/routing/api/selected/rules/save');
  assert.deepEqual(JSON.parse(posts[0].body).targets,[{id:1,revision:'rev'},{id:2,revision:'rev'}]);
  assert.deepEqual(JSON.parse(posts[0].body).draft.map(r=>r.index),[0,1,2,3,5,4]);
});
test('different order or a failed read blocks shared edits',async()=>{
  for(const [fail,mismatch] of [[false,true],[true,false]]){
    const {get,requests}=start(fail,true,true,mismatch);await settle();
    assert.equal(get('rm-add').disabled,true);
    assert.equal(get('rm-save').disabled,true);
    assert.ok(requests.every(r=>r.method==='GET'));
  }
});

test('six standard panels and two Bell panels reorder only shared neighbors',async()=>{
  const {get,requests}=start(false,true,true,false,true);await settle();
  const cards=()=>get('rm-rules').children;
  assert.equal(get('rm-loaded').textContent,'8/8');
  assert.equal(get('rm-add').disabled,true);
  assert.equal(cards()[6].children.length,3);
  assert.equal(cards()[7].children.length,3);
  assert.equal(cards()[5].children[0].children.at(-1).disabled,true);
  cards()[4].children[0].children.at(-1).handlers.click();
  assert.equal(cards()[4].children[1].children[0].children[0].textContent,'target5');
  assert.equal(get('rm-save').disabled,false);
  await get('rm-save').handlers.click();
  const payload=JSON.parse(requests.find(r=>r.method==='POST').body);
  assert.equal(payload.targets.length,8);
  assert.deepEqual(payload.draft,{shared_order:[0,1,2,3,5,4,6,7]});
});

test('mixed drag rejects a private target and accepts a shared neighbor',async()=>{
  const {get,document}=start(false,true,true,false,true);await settle();
  const cards=get('rm-rules').children;
  const handle=cards[4].children[0].children[3];
  handle.hasPointerCapture=()=>true;
  handle.releasePointerCapture=()=>{};
  cards[4].classList={remove(){}};
  const drop=i=>{
    document.elementFromPoint=()=>({closest:()=>({dataset:{ruleIndex:String(i)}})});
    handle.handlers.pointerup({pointerId:1});
  };
  drop(6);
  assert.equal(get('rm-save').disabled,true);
  drop(5);
  assert.equal(get('rm-save').disabled,false);
});
