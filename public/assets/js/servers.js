(() => {
  const $ = id => document.getElementById('sv-'+id);
  const root = document.getElementById('sv');
  if (!root) return;
  const rows = JSON.parse($('data').textContent);
  const form = $('form'), small = matchMedia('(max-width: 760px)');
  const esc = value => String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const fa = n => Number(n).toLocaleString('fa-IR',{maximumFractionDigits:1});
  const date = t => t ? new Date(t*1000).toLocaleString('fa-IR',{timeZone:'Asia/Tehran',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'}) : '—';
  function bytes(n){
    if(n==null)return '—';
    const i=Math.max(0,Math.min(4,Math.floor(Math.log(Math.max(n,1))/Math.log(1024))));
    return fa(n/1024**i)+' '+['B','KB','MB','GB','TB'][i];
  }
  for(const s of rows){
    s.status=!s.configured?'تنظیم نشده':!s.active?'غیرفعال':!s.stats.time?'بررسی نشده':
      Date.now()/1000-s.stats.time>129600?'قدیمی':s.stats.ok?'متصل':'قطع';
    s.tone=s.status==='متصل'?'good':s.status==='قطع'?'bad':'pending';
  }
  const rank={bad:0,pending:1,good:2};
  rows.sort((a,b)=>rank[a.tone]-rank[b.tone]);
  const badge=s=>'<span class="sv-tag '+s.tone+'">● '+s.status+'</span>';
  const total=t=>rows.filter(s=>s.tone===t).length;
  $('counts').innerHTML='<b>'+fa(rows.length)+' سرور</b><span class="good">● '+fa(total('good'))+' متصل</span><span class="bad">● '+fa(total('bad'))+' قطع</span>'+(total('pending')?'<span class="pending">'+fa(total('pending'))+' سایر</span>':'');
  let current, period=7, busy=false;
  function list(){
    const q=$('q').value.trim().toLowerCase();
    $('list').innerHTML=rows.filter(s=>[s.name,s.host,s.stats.ip,s.stats.addresses].join(' ').toLowerCase().includes(q))
      .map(s=>'<button data-row="'+s.id+'" aria-current="'+(current===s)+'"><bdi>'+esc(s.name)+'</bdi>'+badge(s)+'</button>').join('') || '<p>سروری پیدا نشد</p>';
  }
  $('q').oninput=list;
  const copy=ip=>ip?'<button class="sv-copy" title="کپی آدرس" data-copy="'+esc(ip)+'"><bdi dir="ltr">'+esc(ip)+'</bdi> ⧉</button>':'—';
  function metric(title,pct,pair){
    const value=pct==null?'—':fa(pct)+'٪';
    return '<div class="sv-box sv-metric"><span>'+title+'</span><strong>'+value+'</strong><small dir="ltr">'+(pair?bytes(pair[0])+' / '+bytes(pair[1]):'')+'</small><progress max="100" value="'+Number(pct||0)+'"></progress></div>';
  }
  function chart(){
    const history=(current.stats.history||[]).filter(h=>h.time>Date.now()/1000-period*86400);
    const data=history.filter(h=>h.delta!=null);
    const box=$('plot');
    if(!data.length){box.innerHTML='<p>برای نمایش مصرف به دو نمونه معتبر نیاز است.</p>';return;}
    const max=Math.max(1,...data.map(h=>h.delta));
    const x=i=>history.length===1?150:10+280*i/(history.length-1);
    const y=h=>93-82*h.delta/max;
    let paths='',dots='',start=0,points='';
    history.forEach((h,i)=>{
      if(h.delta==null)return;
      if(!points)start=x(i);
      points+=(points?' L':'M')+x(i)+' '+y(h);
      dots+='<circle cx="'+x(i)+'" cy="'+y(h)+'" r="2" fill="#c4b5fd"/>';
      if(history[i+1]?.delta==null){
        paths+='<path d="'+points+' L'+x(i)+' 95 L'+start+' 95 Z" fill="url(#sv-fill)"/><path d="'+points+'" fill="none" stroke="#a56bff" stroke-width="1.6"/>';
        points='';
      }
    });
    box.innerHTML='<div class="sv-line"><small>مجموع بازه‌های ثبت‌شده</small><bdi>'+bytes(data.reduce((n,h)=>n+h.delta,0))+'</bdi></div>'+
      '<svg viewBox="0 0 300 100" role="img" aria-label="نمودار مصرف"><defs><linearGradient id="sv-fill" x2="0" y2="1"><stop stop-color="#893af9"/><stop offset="1" stop-color="#7029df" stop-opacity=".07"/></linearGradient></defs>'+
      [15,35,55,75,95].map(v=>'<path stroke="#29344d" stroke-width=".5" d="M0 '+v+'H300"/>').join('')+paths+dots+'</svg><div class="sv-line" dir="ltr"><small>'+date(history[0].time)+'</small><small>'+date(history.at(-1).time)+'</small></div><output id="sv-value"></output>';
    const show=i=>{
      const h=history[i];
      $('value').textContent=(h.since?date(h.since)+' تا ':'')+date(h.time)+' · '+bytes(h.delta);
    };
    show(history.length-1);
    const svg=box.querySelector('svg');
    svg.onpointermove=svg.onpointerdown=e=>{
      const r=svg.getBoundingClientRect();
      show(Math.round(Math.min(1,Math.max(0,((e.clientX-r.left)/r.width*300-10)/280))*(history.length-1)));
    };
  }
  function render(){
    const target=rows.find(s=>'#server-'+s.id===location.hash);
    current=target || (!small.matches && rows[0]);
    root.classList.toggle('sv-open',!!target);
    list();
    const detail=$('detail');
    if(!current){detail.replaceChildren();return;}
    const s=current,m=s.stats;
    const ips=[...new Set((m.addresses||'').split(/[,\s]+/).map(x=>x.split('/')[0]).filter(ip=>ip && ip!=='-' && ip!==m.ip))];
    const boots=[...new Set([m.started,...(m.history||[]).slice().reverse().filter(h=>h.reboot).map(h=>h.started)].filter(Boolean))];
    detail.innerHTML='<button id="sv-back">→ فهرست سرورها</button>'+
      '<div class="sv-box"><div class="sv-line"><h2><bdi>'+esc(s.name)+'</bdi> '+badge(s)+'</h2><button id="sv-edit">⚙ تنظیمات SSH</button></div>'+
      '<div class="sv-line"><bdi>'+esc(s.host)+'</bdi>'+copy(m.ip)+'</div>'+
      '<div class="sv-line"><small>پینگ · '+esc(m.ping||'—')+' | آخرین بررسی · '+date(m.time)+'</small><button id="sv-test">↻ بررسی</button></div>'+
      (m.pending_ip?'<p class="pending">در انتظار تغییر DNS به <bdi>'+esc(m.pending_ip)+'</bdi></p>':'')+
      (m.started?'<small>زمان روشن بودن در آخرین بررسی · '+fa(Math.floor((m.time-m.started)/3600))+' ساعت | بار یک دقیقه · '+esc(m.load)+'</small>':'')+
      (m.error?'<details><summary>جزئیات خطا</summary><pre dir="auto">'+esc(m.error)+'</pre></details>':'')+'</div>'+
      '<div class="sv-metrics">'+metric('پردازنده CPU',m.cpu)+metric('حافظه RAM',m.ram,m.mem)+metric('فضای دیسک',m.disk?100*m.disk[0]/m.disk[1]:null,m.disk)+'</div>'+
      '<div class="sv-box"><div class="sv-line"><h3>ترافیک مصرفی</h3><select id="sv-period" aria-label="بازه مصرف"><option value="7">۷ روز گذشته</option><option value="30">۳۰ روز گذشته</option></select></div><div id="sv-plot"></div></div>'+
      '<div class="sv-pair"><div class="sv-box"><h3>رویدادهای ریبوت</h3>'+(boots.map(t=>'<p>⏻ '+date(t)+'</p>').join('')||'—')+'</div>'+
      '<div class="sv-box"><h3>آی‌پی‌های اضافی</h3>'+(ips.map(copy).join('')||'—')+'</div></div>';
    $('period').value=period;
    $('period').onchange=e=>{period=+e.target.value;chart();};
    chart();
    $('edit').onclick=()=>{
      if(busy)return;
      form.reset();
      $('name').textContent=s.name;
      for(const [key,val] of Object.entries({panel:s.id,user:s.user,port:s.port}))form.elements.namedItem(key).value=val;
      form.elements.password.required=!s.configured;
      $('dialog').showModal();
    };
    $('back').onclick=()=>{history.replaceState(null,'',location.pathname+location.search);render();};
    $('test').onclick=()=>check([s]);
  }
  async function check(items){
    if(busy)return;
    busy=true;
    const errors=[];
    for(const [i,s] of items.entries()){
      $('all').textContent='بررسی '+fa(i+1)+' از '+fa(items.length);
      if($('test'))$('test').textContent='در حال بررسی…';
      const body=new FormData(form);
      for(const k of ['user','port','password'])body.delete(k);
      body.set('panel',s.id);body.set('action','check');
      try{
        const r=await fetch('/admin/servers',{method:'POST',body,headers:{'X-JaySub-Check':'1'}});
        if(!r.ok||!(await r.json()).ok)errors.push(s.name);
      }catch{errors.push(s.name);}
    }
    if(errors.length)window.alert('بررسی کامل نشد · '+errors.join('، '));
    location.reload();
  }
  $('all').onclick=()=>check(rows);
  $('close').onclick=()=>$('dialog').close();
  let approval='',saving=false;
  function resetApproval(){
    approval='';
    $('confirm').hidden=true;
    $('save').textContent='ذخیره و تست اتصال';
    $('feedback').textContent='';
  }
  form.oninput=resetApproval;
  $('dialog').oncancel=e=>{if(saving)e.preventDefault();};
  $('dialog').onclose=()=>{form.reset();resetApproval();};
  form.onsubmit=async e=>{
    e.preventDefault();
    if(saving || busy)return;
    const body=new FormData(form);
    body.set('action','save');
    if(approval)body.set('approve_key',approval);
    saving=true;
    const fields=[...form.querySelectorAll('button,input')];
    fields.forEach(x=>x.disabled=true);
    $('feedback').textContent='در حال بررسی هویت و اتصال…';
    try{
      const response=await fetch('/admin/servers',{method:'POST',body,headers:{'X-JaySub-Check':'1'}});
      const result=await response.json();
      resetApproval();
      if(result.challenge){
        approval=result.token;
        $('endpoint').textContent=result.domain+' · '+result.ip+' : '+result.port;
        $('fingerprint').textContent='ED25519 '+result.fingerprint;
        $('confirm').hidden=false;
        $('save').textContent='اثر انگشت را تایید می‌کنم · اتصال و ذخیره';
        $('confirm').scrollIntoView({block:'nearest'});
      }else if(response.ok && result.ok){
        location.replace('/admin/servers#server-'+body.get('panel'));
        location.reload();
      }else $('feedback').textContent=result.error||'ذخیره ناموفق بود';
    }catch{
      resetApproval();
      $('feedback').textContent='پاسخ دریافت نشد. وضعیت اتصال را دوباره بررسی کنید.';
    }finally{
      saving=false;
      fields.forEach(x=>x.disabled=false);
    }
  };
  root.addEventListener('click',async e=>{
    const b=e.target.closest('button');
    if(!b)return;
    if(b.dataset.row)location.hash='server-'+b.dataset.row;
    if(b.dataset.copy){
      try{await navigator.clipboard.writeText(b.dataset.copy);const old=b.innerHTML;b.textContent='کپی شد';setTimeout(()=>b.innerHTML=old,1100);}
      catch{window.prompt('کپی آدرس',b.dataset.copy);}
    }
  });
  addEventListener('hashchange',()=>{render();if(small.matches)window.scrollTo(0,0);});
  small.addEventListener('change',render);
  render();
})();
