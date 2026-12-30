const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync('public/assets/js/servers.js','utf8');
function page(mobile){
  const nodes={}, events={};
  const get=id=>nodes[id]??={value:'',replaceChildren(){},classList:{toggle(){}},addEventListener(){},querySelector(){return {};}};
  const time=Date.now()/1000;
  get('sv-data').textContent=JSON.stringify([
    {id:1,name:'Bell1',host:'bell.example.org',configured:true,active:true,stats:{ok:true,time,ip:'192.0.2.1',history:[{time,delta:12345}]}},
    {id:2,name:'vip',configured:true,active:true,stats:{time,error:'<img onerror=alert()>'}}
  ]);
  const location={hash:'',pathname:'/admin/servers',search:''};
  vm.runInNewContext(source,{document:{getElementById:get},location,window:{scrollTo(){}},
    addEventListener:(k,fn)=>events[k]=fn,matchMedia:()=>({matches:mobile,addEventListener(){}})});
  return {get,events,location};
}
test('desktop prioritizes failed SSH and escapes diagnostic text',()=>{
  const {get}=page(false);
  assert.match(get('sv-detail').innerHTML,/&lt;img/);
  assert.doesNotMatch(get('sv-detail').innerHTML,/<img/);
  assert.match(get('sv-plot').innerHTML,/نمونه/);
});
test('mobile search, deep link and period change use real samples',()=>{
  const {get,location,events}=page(true);
  get('sv-q').value='192.0.2';
  get('sv-q').oninput();
  assert.doesNotMatch(get('sv-list').innerHTML,/vip/);
  location.hash='#server-1';
  events.hashchange();
  assert.match(get('sv-detail').innerHTML,/Bell1/);
  get('sv-period').onchange({target:{value:'30'}});
  assert.match(get('sv-plot').innerHTML,/<svg/);
});
test('admin bottom bar order and mobile home label',()=>{
  const php=fs.readFileSync('src/View/Layout.php','utf8');
  const bar=php.split('private const ADMIN_BOTTOM = [')[1].split('];')[0];
  assert.deepEqual([...bar.matchAll(/'label' => '([^']+)'/g)].map(m=>m[1]),['منو','کاربران','مسیریابی','بک آپ','گواهی SSL']);
  assert.match(php,/\$key === 'dashboard' \? 'خانه'/);
});
