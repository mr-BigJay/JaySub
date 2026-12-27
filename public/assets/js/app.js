document.addEventListener('DOMContentLoaded', () => {
  // The shared admin clock must not depend on the browser or VPS timezone.
  const tehranClock = document.querySelector('[data-tehran-clock]');
  if (tehranClock && typeof Intl !== 'undefined' && Intl.DateTimeFormat) {
    try {
      const formatter = new Intl.DateTimeFormat('fa-IR', {
        timeZone: 'Asia/Tehran',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
      });
      const updateTehranClock = () => {
        const now = new Date();
        tehranClock.textContent = formatter.format(now);
        tehranClock.dateTime = now.toISOString();
      };
      updateTehranClock();
      window.setInterval(updateTehranClock, 15000);
      document.addEventListener('visibilitychange', () => {
        if (!document.hidden) updateTehranClock();
      });
    } catch (_) {
      // PHP renders an Asia/Tehran timestamp as the no-JavaScript fallback.
    }
  }
  const dashboardTraffic = document.querySelector('[data-dashboard-traffic]');
  if (dashboardTraffic) {
    const status = dashboardTraffic.querySelector('[data-dashboard-status]');
    const chart = dashboardTraffic.querySelector('[data-dashboard-chart]');
    const retry = dashboardTraffic.querySelector('[data-dashboard-retry]');
    let busy = false;
    const loadTraffic = async (attempt = 0) => {
      if (busy) return;
      busy = true;
      if(retry)retry.hidden=true;
      if(status)status.textContent='در حال دریافت آمار مصرف…';
      try {
        const response = await fetch(dashboardTraffic.dataset.dashboardTraffic,{credentials:'same-origin',cache:'no-store'});
        const data = await response.json();
        if(response.status===503 && data.busy && attempt<5){
          busy=false;
          window.setTimeout(()=>loadTraffic(attempt+1),2000);
          return;
        }
        if(!response.ok||!data.ok)throw Error(data.error||'خطا در خواندن آمار');
        dashboardTraffic.querySelectorAll('[data-dashboard-period]').forEach(el=>{
          el.textContent=data.periods?.[el.dataset.dashboardPeriod]??'—';
        });
        if(chart)chart.innerHTML=data.chart_html;
        if(status){
          const stamp=new Date(data.generated_at*1000);
          status.textContent='آخرین محاسبه: '+stamp.toLocaleTimeString('fa-IR',{timeZone:'Asia/Tehran',hour:'2-digit',minute:'2-digit',second:'2-digit'});
        }
      }catch(e){
        if(status)status.textContent=e.message||'خواندن آمار مصرف ناموفق بود';
        if(retry)retry.hidden=false;
      }finally{busy=false;}
    };
    retry?.addEventListener('click',()=>loadTraffic());
    loadTraffic();
  }

  const bars = document.querySelectorAll('[data-progress]');
  bars.forEach((el) => {
    const pct = parseFloat(el.getAttribute('data-progress') || '0');
    const fill = el.querySelector('span');
    if (fill) {
      fill.style.width = Math.min(100, pct) + '%';
    }
    if (pct >= 90) el.classList.add('danger');
    else if (pct >= 80) el.classList.add('warn');
  });

  const copyText = (text, onDone) => {
    if (!text) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(onDone);
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      onDone();
    }
  };

  document.querySelectorAll('[data-copy-target]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-copy-target');
      const input = id ? document.getElementById(id) : null;
      if (!input) return;
      input.select();
      input.setSelectionRange(0, 99999);
      const text = input.value;
      const label = btn.textContent;
      copyText(text, () => {
        btn.textContent = 'Copied';
        setTimeout(() => { btn.textContent = label; }, 1500);
      });
    });
  });

  document.querySelectorAll('[data-copy-text]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const text = btn.getAttribute('data-copy-text') || '';
      copyText(text, () => {
        btn.classList.add('copied');
        const prev = btn.getAttribute('data-copy-label') || btn.textContent;
        btn.setAttribute('data-copy-label', prev);
        btn.textContent = 'کپی شد ✓';
        setTimeout(() => {
          btn.classList.remove('copied');
          btn.textContent = prev;
        }, 1400);
      });
    });
  });

  const openModal = (id) => {
    const modal = document.getElementById(id);
    if (!modal) return;
    modal.hidden = false;
    document.body.classList.add('modal-open');
    const focusable = modal.querySelector('input, select, button, textarea');
    if (focusable) focusable.focus();
  };

  const closeModal = (modal) => {
    modal.hidden = true;
    if (!document.querySelector('.app-modal:not([hidden])')) {
      document.body.classList.remove('modal-open');
    }
  };

  document.querySelectorAll('[data-open-modal]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-open-modal');
      if (id) openModal(id);
    });
  });

  document.querySelectorAll('[data-close-modal]').forEach((el) => {
    el.addEventListener('click', () => {
      const modal = el.closest('.app-modal');
      if (modal) closeModal(modal);
    });
  });

  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    document.querySelectorAll('.app-modal:not([hidden])').forEach((modal) => closeModal(modal));
  });

  document.querySelectorAll('.app-modal[data-auto-open]').forEach((modal) => {
    modal.hidden = false;
    document.body.classList.add('modal-open');
  });

  document.querySelectorAll('select[data-ssl-host-prefill]').forEach((sel) => {
    const form = sel.closest('form');
    const hostInput = form ? form.querySelector('input[name="host"]') : null;
    if (!hostInput) return;
    const isAddForm = sel.id === 'ssl-panel-select';
    sel.addEventListener('change', () => {
      const opt = sel.options[sel.selectedIndex];
      const host = opt ? opt.getAttribute('data-host') || '' : '';
      if (!host) return;
      if (isAddForm || !hostInput.value.trim()) {
        hostInput.value = host;
      }
    });
  });

  const adminMenuSheet = document.getElementById('admin-nav-sheet');
  const adminMenuTriggers = document.querySelectorAll('[data-open-admin-menu]');

  const closeAdminMenu = () => {
    if (!adminMenuSheet) return;
    adminMenuSheet.classList.remove('is-open');
    document.body.classList.remove('admin-menu-open');
    adminMenuTriggers.forEach((btn) => btn.setAttribute('aria-expanded', 'false'));
    window.setTimeout(() => {
      if (adminMenuSheet && !adminMenuSheet.classList.contains('is-open')) {
        adminMenuSheet.hidden = true;
      }
    }, 340);
  };

  const positionAdminMenuPanel = () => {
    const trigger = document.querySelector('.bottom-nav-menu-trigger');
    const panel = adminMenuSheet?.querySelector('.admin-nav-sheet-panel');
    if (!trigger || !panel) return;
    const tr = trigger.getBoundingClientRect();
    const width = Math.min(292, window.innerWidth - 16);
    const right = Math.max(8, window.innerWidth - tr.right + (tr.width - width) / 2);
    panel.style.width = `${width}px`;
    panel.style.right = `${right}px`;
    panel.style.left = 'auto';
  };

  const openAdminMenu = () => {
    if (!adminMenuSheet) return;
    adminMenuSheet.hidden = false;
    positionAdminMenuPanel();
    document.body.classList.add('admin-menu-open');
    adminMenuTriggers.forEach((btn) => btn.setAttribute('aria-expanded', 'true'));
    requestAnimationFrame(() => {
      requestAnimationFrame(() => adminMenuSheet.classList.add('is-open'));
    });
  };

  window.addEventListener('resize', () => {
    if (adminMenuSheet?.classList.contains('is-open')) positionAdminMenuPanel();
  });

  adminMenuTriggers.forEach((btn) => {
    btn.addEventListener('click', () => {
      if (adminMenuSheet?.classList.contains('is-open')) closeAdminMenu();
      else openAdminMenu();
    });
  });

  document.querySelectorAll('[data-close-admin-menu]').forEach((el) => {
    el.addEventListener('click', closeAdminMenu);
  });

  adminMenuSheet?.querySelectorAll('a.sidebar-link').forEach((link) => {
    link.addEventListener('click', closeAdminMenu);
  });

  document.querySelectorAll('[data-admin-back]').forEach((link) => {
    link.addEventListener('click', (e) => {
      if (window.history.length > 1) {
        e.preventDefault();
        window.history.back();
      }
    });
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && adminMenuSheet && adminMenuSheet.classList.contains('is-open')) closeAdminMenu();
  });

  const migrationPage = document.querySelector('.migration-page');
  if (migrationPage) {
    const form = document.getElementById('migration-form');
    const panels = migrationPage.querySelectorAll('[data-migration-wizard-panel]');
    const navNodes = migrationPage.querySelectorAll('[data-migration-nav-step]');
    const sourceSelect = document.getElementById('migration-source-ssl');
    const reviewSource = document.getElementById('migration-review-source');
    const reviewTarget = document.getElementById('migration-review-target');
    const reviewInstallMode = document.getElementById('migration-review-install-mode');
    const offlineInstallCheckbox = document.getElementById('migration-xui-install-mode');
    const offlineInstallModeValue = document.getElementById('migration-xui-install-mode-value');
    const syncOfflineInstallModeField = () => {
      if (offlineInstallModeValue) {
        offlineInstallModeValue.value = offlineInstallCheckbox && offlineInstallCheckbox.checked ? 'offline' : 'online';
      }
    };
    offlineInstallCheckbox?.addEventListener('change', syncOfflineInstallModeField);
    syncOfflineInstallModeField();
    const sourceSummary = document.getElementById('migration-source-summary');
    const targetHost = document.getElementById('migration-target-host');
    const topBar = document.getElementById('migration-top-bar');
    const topBarFill = document.getElementById('migration-top-bar-fill');
    const runBlock = document.getElementById('migration-run-block');
    const startActions = document.getElementById('migration-start-actions');
    const completeBox = document.getElementById('migration-complete');
    const completeMsg = document.getElementById('migration-complete-msg');
    const stepsEl = document.getElementById('migration-steps');
    const logEl = document.getElementById('migration-log');
    const startBtn = document.getElementById('migration-start-btn');
    let wizardStep = 1;

    const selectedSourceLabel = () => {
      if (!sourceSelect || sourceSelect.selectedIndex < 0) return '—';
      const opt = sourceSelect.options[sourceSelect.selectedIndex];
      return opt ? opt.textContent.trim() : '—';
    };

    const updateReview = () => {
      if (reviewSource) reviewSource.textContent = selectedSourceLabel();
      const host = targetHost && targetHost.value.trim() ? targetHost.value.trim() : '—';
      if (reviewTarget) reviewTarget.textContent = host;
      if (reviewInstallMode) {
        reviewInstallMode.textContent = offlineInstallCheckbox && offlineInstallCheckbox.checked
          ? 'آفلاین — فایل از سرور مدیریت JaySub'
          : 'آنلاین (پیش‌فرض)';
      }
    };

    const syncWizardFields = () => {
      panels.forEach((el) => {
        const isHidden = el.hidden;
        el.querySelectorAll('input, select, textarea').forEach((field) => {
          if (isHidden) {
            if (field.required) {
              field.dataset.migrationRequired = '1';
              field.required = false;
            }
            field.disabled = true;
          } else {
            field.disabled = false;
            if (field.dataset.migrationRequired === '1') {
              field.required = true;
            }
          }
        });
      });
    };

    const prepareWizardSubmit = () => {
      panels.forEach((el) => {
        el.querySelectorAll('input, select, textarea').forEach((field) => {
          field.disabled = false;
          if (field.dataset.migrationRequired === '1') {
            field.required = true;
          }
        });
      });
    };

    const setWizardStep = (n) => {
      wizardStep = n;
      panels.forEach((el) => {
        const sn = parseInt(el.getAttribute('data-migration-wizard-panel') || '0', 10);
        el.hidden = sn !== n;
      });
      syncWizardFields();
      navNodes.forEach((node) => {
        const sn = parseInt(node.getAttribute('data-migration-nav-step') || '0', 10);
        node.classList.toggle('is-active', sn === n);
        node.classList.toggle('is-done', sn < n);
        const circle = node.querySelector('.migration-wizard-circle');
        if (circle && sn < n) circle.textContent = '✓';
        else if (circle) circle.textContent = String(sn);
      });
      if (n === 3) updateReview();
    };

    const validateStep = (n) => {
      if (n === 1 && sourceSelect) {
        const val = sourceSelect.value;
        if (!val) {
          sourceSelect.focus();
          return false;
        }
        const opt = sourceSelect.options[sourceSelect.selectedIndex];
        const panelId = opt ? parseInt(opt.getAttribute('data-panel-id') || '0', 10) : 0;
        if (panelId <= 0) {
          window.alert('این سرور SSL به پنل X-UI لینک نیست. از منوی بکاپ SSL آن را به پنل وصل کنید.');
          return false;
        }
        if (sourceSummary && opt) {
          const pl = opt.getAttribute('data-panel-label') || '';
          sourceSummary.textContent = pl ? 'پنل: ' + pl : '';
          sourceSummary.hidden = !pl;
        }
      }
      if (n === 2 && form) {
        const hostInp = form.querySelector('input[name="target_host"]');
        const secret = form.querySelector('textarea[name="target_secret"]');
        if (hostInp && !hostInp.value.trim()) {
          hostInp.focus();
          return false;
        }
        if (secret && !secret.value.trim()) {
          secret.focus();
          return false;
        }
      }
      return true;
    };

    migrationPage.querySelectorAll('[data-migration-next]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (!validateStep(wizardStep)) return;
        if (wizardStep < 3) setWizardStep(wizardStep + 1);
      });
    });
    migrationPage.querySelectorAll('[data-migration-prev]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (wizardStep > 1) setWizardStep(wizardStep - 1);
      });
    });
    if (sourceSelect) {
      sourceSelect.addEventListener('change', () => {
        if (sourceSummary) {
          const opt = sourceSelect.options[sourceSelect.selectedIndex];
          const pl = opt ? opt.getAttribute('data-panel-label') || '' : '';
          sourceSummary.textContent = pl ? 'پنل: ' + pl : '';
          sourceSummary.hidden = !pl;
        }
      });
    }
    if (targetHost) targetHost.addEventListener('input', updateReview);

    if (form) {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (startBtn?.disabled) return;
        if (!validateStep(1)) {
          e.preventDefault();
          setWizardStep(1);
          return;
        }
        if (!validateStep(2)) {
          e.preventDefault();
          setWizardStep(2);
          return;
        }
        syncOfflineInstallModeField();
        prepareWizardSubmit();
        const body = new FormData();
        const names = ['_csrf','source_ssl_server_id','target_host','target_port','target_user'];
        names.forEach(k=>body.set(k,form.elements.namedItem(k).value));
        if(startBtn) startBtn.disabled=true;
        try {
          const r=await fetch('/admin/migration/identity',{method:'POST',body});
          const d=await r.json();
          if(!r.ok || !d.ok) throw new Error(d.error||'بررسی مقصد ناموفق بود');
          if(names.some(k=>form.elements.namedItem(k).value!==body.get(k))) throw new Error('آدرس یا کاربر تغییر کرد. دوباره بررسی کنید.');
          if(!window.confirm('اثر انگشت را با اطلاعات معتبر سرور جدید تطبیق دهید.\n'+d.ip+' · ED25519\n'+d.fingerprint+'\nپس از بازیابی موفق، مقصد جایگزین مبدأ در سرورها و بکاپ SSL می‌شود. ادامه می‌دهید؟'))return;
          const approval=document.createElement('input');
          approval.type='hidden'; approval.name='target_approval'; approval.value=d.token;
          form.append(approval);
          HTMLFormElement.prototype.submit.call(form);
        }catch(err){window.alert(err.message);}
        finally{syncWizardFields();if(startBtn)startBtn.disabled=false;}
      });
    }

    const stepIcon = (st) => {
      if (st === 'ok') return '<span class="migration-step-mark ok" aria-hidden="true">✓</span>';
      if (st === 'skipped') return '<span class="migration-step-mark skip" aria-hidden="true">—</span>';
      if (st === 'running') return '<span class="migration-step-mark run" aria-hidden="true"></span>';
      if (st === 'error') return '<span class="migration-step-mark err" aria-hidden="true">!</span>';
      return '<span class="migration-step-mark pending" aria-hidden="true"></span>';
    };

    const renderJob = (job) => {
      if (!job || !Array.isArray(job.steps) || !stepsEl) return;
      const total = job.steps.length;
      let done = 0;
      let hasRunning = false;
      stepsEl.innerHTML = job.steps.map((s) => {
        const st = s.status || 'pending';
        if (st === 'ok' || st === 'skipped') done += 1;
        if (st === 'running') hasRunning = true;
        const cls = 'migration-step migration-step-' + st;
        const safe=value=>String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
        const msg = s.message ? '<span class="migration-step-msg">' + safe(s.message) + '</span>' : '';
        return '<li class="' + cls + '">' + stepIcon(st) + '<span class="migration-step-text"><strong>'
          + safe(s.label || s.id) + '</strong>' + msg + '</span></li>';
      }).join('');
      if (logEl) {
        const lines = Array.isArray(job.log) ? job.log.map((e) => (e.line || '')) : [];
        logEl.textContent = lines.join('\n');
        logEl.scrollTop = logEl.scrollHeight;
      }
      if (topBarFill) {
        let pct = total > 0 ? (done / total) * 100 : 0;
        if (hasRunning && pct < 95) pct += 8;
        if (job.status === 'done' || job.status === 'partial') pct = 100;
        topBarFill.style.width = Math.min(100, pct) + '%';
      }
      if ((job.status === 'done' || job.status === 'partial') && completeBox) {
        completeBox.hidden = false;
        completeBox.classList.remove('is-error');
        if (job.status === 'partial') {
          completeBox.classList.add('is-partial');
        } else {
          completeBox.classList.remove('is-partial');
        }
        if (completeMsg) {
          if (job.migration_outcome === 'verified_only' || job.status === 'partial') {
            completeMsg.textContent = job.result_summary || 'فقط بررسی شد؛ SSL و Restore انجام نشد.';
          } else {
            const last = Array.isArray(job.log) && job.log.length ? job.log[job.log.length - 1].line : '';
            completeMsg.textContent = last || 'انتقال با موفقیت انجام شد.';
          }
        }
        navNodes.forEach((node) => {
          node.classList.add('is-done');
          node.classList.remove('is-active');
          const circle = node.querySelector('.migration-wizard-circle');
          if (circle) circle.textContent = job.status === 'partial' ? 'i' : '✓';
        });
      }
      if (job.status === 'error' && completeBox) {
        completeBox.hidden = false;
        completeBox.classList.add('is-error');
        if (completeMsg) completeMsg.textContent = 'انتقال با خطا متوقف شد. جزئیات را در لاگ ببینید.';
      }
    };

    const beginJobUi = () => {
      setWizardStep(3);
      if (topBar) topBar.hidden = false;
      if (runBlock) runBlock.hidden = false;
      if (startActions) startActions.hidden = true;
      const review = document.getElementById('migration-review');
      if (review) review.hidden = true;
      if (startBtn) startBtn.disabled = true;
    };

    const jobId = migrationPage.getAttribute('data-migration-job');
    if (jobId && stepsEl && logEl) {
      beginJobUi();
      const poll = () => {
        fetch('/admin/migration/status?job=' + encodeURIComponent(jobId), { credentials: 'same-origin' })
          .then((r) => {
            if (!r.ok) {
              throw new Error('status ' + r.status);
            }
            return r.json();
          })
          .then((job) => {
            if (job && job.error) {
              if (logEl) logEl.textContent = 'خطا: ' + job.error;
              return;
            }
            renderJob(job);
            if (job.status === 'running' || job.status === 'queued') {
              setTimeout(poll, 1200);
            }
          })
          .catch((err) => {
            if (logEl) logEl.textContent = 'خطا در دریافت وضعیت job. صفحه را رفرش کنید.\n' + (err.message || '');
            setTimeout(poll, 2500);
          });
      };
      poll();
    } else {
      setWizardStep(1);
    }
  }

  const routingPage = document.querySelector('.routing-modern');
  if (routingPage) {
    const byId = (id) => document.getElementById(id);
    const csrf = routingPage.dataset.csrf || '';
    const list = byId('routing-panel-list'), all = byId('routing-select-all');
    const rules = byId('rm-rules'), errors = byId('rm-errors');
    const status = byId('routing-editor-status'), operationStatus = byId('routing-swap-5-6-status');
    const preview = byId('routing-swap-5-6-preview'), apply = byId('routing-swap-5-6-apply');
    const results = byId('routing-swap-5-6-results'), refresh = byId('rm-refresh');
    let panels = [], selected = new Set(), states = new Map(), allowed = [];
    let writeEnabled = false, loading = false, operating = false, revision = 0, approved = '';
    const node = (tag, cls, value) => {
      const el = document.createElement(tag);
      if (cls) el.className = cls;
      if (value !== undefined) el.textContent = String(value);
      return el;
    };
    const get = async (url, body) => {
      const res = await fetch(url, {credentials: 'same-origin', cache: 'no-store',
        ...(body ? {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)} : {})});
      const data = await res.json();
      if (!res.ok || data.ok === false) throw new Error(data.error || 'خطا در دریافت اطلاعات');
      return data;
    };
    const ids = () => [...selected].sort((a,b)=>a-b);
    const signature = () => ids().join(',');
    const exact = () => allowed.length === 8 && allowed.join(',') === signature();
    const add=byId('rm-add'), save=byId('rm-save'), dialog=byId('rm-rule-dialog');
    let draft=null, dirty=false, editIndex=-1;
    const ruleSignature=state=>JSON.stringify(state.rules.map(r=>canonical(r.raw_json?JSON.parse(r.raw_json):r.raw)));
    const single=()=>{
      const current=ids().map(id=>states.get(id));
      if(!current.length||current.some(s=>!s?.ok||!s.edit_enabled))return null;
      if(current.length===1)return current[0];
      if(current.length>8||current.some(s=>!s.shared_edit_enabled))return null;
      const first=current[0], sig=ruleSignature(first);
      if(current.some(s=>ruleSignature(s)!==sig)){
        const rows=current.map(s=>JSON.parse(ruleSignature(s)).map(r=>JSON.stringify(r)));
        const rules=Array.from({length:Math.max(...rows.map(row=>row.length))},(_,i)=>({
          protected:i<4 || current.some((s,n)=>!s.rules[i] || s.rules[i].protected || rows[n][i]!==rows[0][i])
        }));
        if(!rules.some((r,i)=>!r.protected && i>0 && !rules[i-1].protected))return null;
        return {partial:true,rules};
      }
      const common=key=>(first[key]||[]).filter(tag=>current.every(s=>(s[key]||[]).includes(tag)));
      return {...first,outbound_tags:common('outbound_tags'),balancer_tags:common('balancer_tags')};
    };
    const canEdit=()=>!loading && !operating && !!single();
    const discard=()=>{
      if(dirty && !window.confirm('تغییرات ذخیره نشده حذف شوند؟'))return false;
      dirty=false;draft=null;return true;
    };
    const locked=(i)=>i<4||!!draft?.[i]?.protected;
    const allowedMove=(from,to)=>draft && from>=0 && to>=0 && from<draft.length && to<draft.length
      && !locked(from) && !locked(to) && !draft.slice(Math.min(from,to),Math.max(from,to)+1).some((r,i)=>locked(Math.min(from,to)+i));
    const move=(from,to)=>{
      if(!canEdit()||!allowedMove(from,to)||from===to)return;
      const [item]=draft.splice(from,1);draft.splice(to,0,item);dirty=true;renderRules();updateButtons();
    };
    const markChanged=()=>{dirty=true;renderRules();updateButtons();};
    const editorButton=(label,fn,disabled=false,title=label)=>{
      const b=node('button','btn btn-secondary rm-rule-btn',label);b.type='button';b.disabled=disabled;b.title=title;b.setAttribute('aria-label',title);b.addEventListener('click',fn);return b;
    };
    const fields=['source','sourcePort','network','protocol','attrs','ip','domain','user','port','inboundTag'];
    const lists=new Set(['source','protocol','ip','domain','user','inboundTag']);
    const openRule=(index=-1)=>{
      if(!canEdit()||single().partial)return;
      editIndex=index;
      const state=single();
      const raw=index<0?{}:draft[index].raw;
      byId('rm-dialog-title').textContent=index<0?'+ Routing Rules':'Edit Routing Rule';
      byId('rm-dialog-submit').textContent=index<0?'Create':'Update';
      byId('rm-dialog-error').textContent='';
      for(const field of fields)byId('rm-field-'+field).value='';
      for(const key of ['outboundTag','balancerTag']){
        const select=byId('rm-field-'+key);select.replaceChildren();
        const none=node('option','','(none)');none.value='';select.append(none);
        const tags=key==='outboundTag'?state.outbound_tags:state.balancer_tags;
        for(const tag of tags||[]){const o=node('option','',tag);o.value=tag;select.append(o);}
        select.value='';
      }
      // Existing rules use exact JSON editing so unknown fields are never silently dropped.
      byId('rm-basic-fields').hidden=index>=0;
      byId('rm-advanced').open=index>=0;
      byId('rm-json').value=index>=0?JSON.stringify(raw,null,2):'';
      dialog.showModal();
    };
    const appendMoves=(head,card,i)=>{
          const handle=editorButton('⠿',()=>{},false,'درگ برای تغییر اولویت');
          handle.className+=' rm-drag';
          handle.addEventListener('pointerdown',ev=>{if(!canEdit()||ev.button!==0)return;ev.preventDefault();handle.setPointerCapture(ev.pointerId);card.classList.add('rm-dragging');});
          handle.addEventListener('pointerup',ev=>{if(!handle.hasPointerCapture(ev.pointerId))return;handle.releasePointerCapture(ev.pointerId);card.classList.remove('rm-dragging');const target=document.elementFromPoint(ev.clientX,ev.clientY)?.closest('[data-rule-index]');if(target)move(i,Number(target.dataset.ruleIndex));});
          handle.addEventListener('pointercancel',()=>card.classList.remove('rm-dragging'));
          head.append(handle,editorButton('↑',()=>move(i,i-1),!allowedMove(i,i-1),'بالا'),editorButton('↓',()=>move(i,i+1),!allowedMove(i,i+1),'پایین'));
    };
    const renderEditor=()=>{
      if(!draft)draft=single().rules.map((r,index)=>({index,raw:r.raw_json?JSON.parse(r.raw_json):r.raw,protected:r.protected}));
      status.textContent=(dirty?'تغییرات ذخیره نشده — ':'')+draft.length+' قانون · '+selected.size+' پنل انتخاب‌شده · چهار قانون اول و API/Metrics قفل';
      draft.forEach((item,i)=>{
        const card=node('article','rm-rule'+([4,5].includes(i)?' rm-focus':''));card.dataset.ruleIndex=String(i);
        const head=node('header','rm-rule-head');
        head.append(node('span','rm-priority',i+1),node('strong','rm-target',item.raw.outboundTag||item.raw.balancerTag||'—'));
        if(locked(i))head.append(node('span','rm-pill','🔒 ثابت'));
        else{
          appendMoves(head,card,i);
        }
        card.append(head);
        const detail=node('details','rm-variant');detail.append(node('summary','rm-variant-summary','جزئیات قانون'));
        const body=node('div','rm-detail');const dl=node('dl','rm-fields');
        for(const [k,v] of Object.entries(item.raw)){const field=node('div');field.append(node('dt','',k),node('dd','',typeof v==='object'?JSON.stringify(v):v));dl.append(field);}
        body.append(dl);
        if(!locked(i)){
          const actions=node('div','rm-rule-edit-actions');
          actions.append(editorButton('ویرایش',()=>openRule(i)),editorButton('حذف',()=>{if(!canEdit())return;if(draft.slice(i+1).some(r=>r.protected)){status.textContent='حذف باعث تغییر اولویت قانون محافظت‌شده می‌شود.';return;}if(window.confirm('قانون از پیش‌نویس حذف شود؟')){draft.splice(i,1);markChanged();}}));
          body.append(actions);
        }
        detail.append(body);card.append(detail);rules.append(card);
      });
    };
    add?.addEventListener('click',()=>openRule());
    byId('rm-dialog-close')?.addEventListener('click',()=>dialog.close());
    byId('rm-dialog-cancel')?.addEventListener('click',()=>dialog.close());
    byId('rm-rule-form')?.addEventListener('submit',ev=>{
      ev.preventDefault();if(!canEdit()||single().partial)return;
      try{
        const json=byId('rm-json').value.trim();let raw;
        if(json)raw=JSON.parse(json);
        else{
          raw={type:'field'};
          for(const k of fields){const v=byId('rm-field-'+k).value.trim();if(v)raw[k]=lists.has(k)?v.split(',').map(x=>x.trim()).filter(Boolean):v;}
          for(const k of ['outboundTag','balancerTag']){const v=byId('rm-field-'+k).value;if(v)raw[k]=v;}
        }
        if(!raw||Array.isArray(raw)||raw.type!=='field'||!!raw.outboundTag===!!raw.balancerTag)throw Error('Choose exactly one outbound or balancer tag.');
        const item={raw,protected:false,json:JSON.stringify(raw)};
        if(editIndex<0)draft.push(item);else if(!locked(editIndex))draft[editIndex]=item;
        dialog.close();markChanged();
      }catch(e){byId('rm-dialog-error').textContent=e.message;}
    });
    save?.addEventListener('click',async()=>{
      if(!canEdit()||!dirty||!draft)return;
      const targets=ids().map(id=>({id,revision:states.get(id).revision}));
      if(!window.confirm('تغییرات روی '+targets.length+' پنل انتخاب‌شده ذخیره شود؟ ممکن است Xray مجدداً راه‌اندازی شود.'))return;
      const id=targets[0].id, state=single();operating=true;updateButtons();
      status.textContent='در حال بک‌آپ، ذخیره و بررسی سلامت…';
      try{
        const entries=draft.map(r=>r.json?{json:r.json}:{index:r.index});
        let res;
        if(targets.length===1)res=await get('/admin/routing/api/panel/'+id+'/rules/save',{_csrf:csrf,revision:state.revision,draft:entries});
        else {
          const response=await fetch('/admin/routing/api/selected/rules/save',{credentials:'same-origin',method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({_csrf:csrf,targets,draft:state.partial?{shared_order:draft.map(r=>r.index)}:entries})});
          res=await response.json();
          if(res.results?.length)showResults(res.results);
          if(!response.ok||!res.ok)throw Error(res.error||'ذخیره گروهی ناموفق');
        }
        dirty=false;draft=null;targets.forEach(t=>states.delete(t.id));operating=false;await loadSelected();
        status.textContent=res.msg||'ذخیره شد';
      }catch(e){const msg=e.message;dirty=false;draft=null;targets.forEach(t=>states.delete(t.id));operating=false;await loadSelected();status.textContent=msg+' — وضعیت پنل‌ها را بررسی کنید.';}
      finally{operating=false;updateButtons();}
    });
    const updateButtons = () => {
      if(add)add.disabled=!canEdit()||!!single()?.partial;
      if(save)save.disabled=!canEdit()||!dirty;
      byId('rm-view-mode').textContent=canEdit()?(selected.size===1?'ویرایش تک‌پنل':'ویرایش مشترک '+selected.size+' پنل'):'نمای تجمیعی';
      preview.disabled = operating || loading || dirty || selected.size !== 8;
      apply.disabled = operating || loading || dirty || !writeEnabled || !exact() || approved !== signature() || !approved;
      refresh.disabled = operating || loading;
      all.disabled = operating || loading || panels.length === 0;
      list.querySelectorAll('input').forEach(el => {el.disabled = operating || loading;});
    };
    const invalidate = () => {
      approved = '';
      results.hidden = true;
      results.replaceChildren();
      operationStatus.textContent = writeEnabled ? 'ابتدا پیش‌نمایش را اجرا کنید.' : 'پیش‌نمایش فعال است؛ مجوز اعمال تغییرات بسته است.';
      updateButtons();
    };
    const renderPanels = () => {
      list.replaceChildren();
      all.checked = panels.length > 0 && selected.size === panels.length;
      all.indeterminate = selected.size > 0 && selected.size < panels.length;
      byId('rm-total').textContent = panels.length;
      byId('rm-selected').textContent = selected.size;
      for (const p of panels) {
        const card = node('label','rm-panel' + (selected.has(p.id) ? ' is-selected':''));
        const cb = node('input'); cb.type = 'checkbox'; cb.checked = selected.has(p.id);
        cb.setAttribute('aria-label','انتخاب '+p.name);
        const info = node('span','rm-panel-info');
        info.append(node('strong','',p.name),node('small','muted',p.customer_name || ''));
        const connected = ['ok','connected'].includes(String(p.connection_status).toLowerCase());
        const dot = node('span','rm-connection'+(connected?' is-online':''),connected?'متصل':'نامشخص / خطا');
        info.append(dot); card.append(cb,info);
        cb.addEventListener('change',()=>{
          if(!discard()){cb.checked=selected.has(p.id);return;}
          if(cb.checked) selected.add(p.id); else selected.delete(p.id);
          invalidate(); renderPanels(); loadSelected();
        });
        list.append(card);
      }
      if (!panels.length) list.append(node('p','muted','پنلی ثبت نشده است.'));
      updateButtons();
    };
    const canonical = (v) => {
      if (Array.isArray(v)) return v.map(canonical);
      if (v !== null && typeof v === 'object') return Object.fromEntries(Object.keys(v).sort().map(k=>[k,canonical(v[k])]));
      return v;
    };
    const renderRules = () => {
      rules.replaceChildren(); errors.replaceChildren(); errors.hidden=true;
      const chosen = panels.filter(p=>selected.has(p.id));
      const loaded = chosen.filter(p=>states.get(p.id)?.ok);
      byId('rm-loaded').textContent = loaded.length+'/'+chosen.length;
      if (!chosen.length) {status.textContent='حداقل یک پنل انتخاب کنید.';return;}
      if (loading) {status.textContent='در حال خواندن قوانین پنل‌ها…';return;}
      status.textContent = loaded.length+' از '+chosen.length+' پنل خوانده شد؛ قانون‌های یکسان در هر اولویت یک‌بار نمایش داده می‌شوند.';
      for (const p of chosen.filter(p=>!states.get(p.id)?.ok)) {
        errors.hidden=false; errors.append(node('p','rm-error',p.name+' — '+(states.get(p.id)?.error || 'خواندن ناموفق')));
      }
      if (!loaded.length) return;
      const editor=canEdit()?single():null;
      if(editor && !editor.partial){renderEditor();return;}
      if(editor?.partial){
        if(!draft)draft=editor.rules.map((r,index)=>({index,protected:r.protected}));
        status.textContent=(dirty?'تغییرات ذخیره نشده — ':'')+'فقط قوانین مشترک مجاور جابه‌جا می‌شوند. قوانین اختصاصی هر پنل محفوظ می‌مانند.';
       }else if(chosen.length>1){
        status.textContent+=' برای جابه‌جایی، دو قانون مشترک مجاور و مجوز ویرایش همه پنل‌ها لازم است.';
      }
      const max = Math.max(...loaded.map(p=>states.get(p.id).rules.length));
      for (let i=0;i<max;i++) {
        const priority=i+1, groups=new Map();
        for (const p of loaded) {
          const rule=states.get(p.id).rules[editor?.partial?draft[i].index:i];
          const key=rule ? JSON.stringify(canonical(rule.raw || rule)) : '__missing__';
          if(!groups.has(key))groups.set(key,{rule,names:[]});
          groups.get(key).names.push(p.name);
        }
        const card=node('article','rm-rule'+(priority===5||priority===6?' rm-focus':''));
        const head=node('header','rm-rule-head');
        head.append(node('span','rm-priority',priority),node('strong','',priority<=4?'قانون ثابت':priority===5?'اولویت بالاتر':priority===6?'اولویت پایین‌تر':'قانون مسیریابی'));
        const shared=groups.size===1 && loaded.length===chosen.length && [...groups.values()][0].rule;
        head.append(node('span','rm-pill',shared?'مشترک '+loaded.length+'/'+chosen.length:groups.size>1?'متفاوت':'اطلاعات ناقص'));
        if(editor?.partial && (allowedMove(i,i-1)||allowedMove(i,i+1))){
          card.dataset.ruleIndex=String(i);
          appendMoves(head,card,i);
        }else if(priority<=4 || editor?.partial) head.append(node('span','rm-lock','🔒'));
        card.append(head);
        for(const {rule,names} of groups.values()){
          const detail=node('details','rm-variant');
          const summary=node('summary','rm-variant-summary');
          summary.append(node('span','rm-target',rule?.destination || 'قانون موجود نیست'),node('span','rm-count',names.length+'/'+chosen.length));
          detail.append(summary);
          const body=node('div','rm-detail');
          body.append(node('p','muted',names.join(' · ')));
          if(rule) {
            const dl=node('dl','rm-fields');
            for(const [key,value] of Object.entries(rule.raw || {})){
              const field=node('div');
              field.append(node('dt','',key),node('dd','',typeof value==='object'?JSON.stringify(value):value));dl.append(field);
            }
            body.append(dl);
          }
          detail.append(body);card.append(detail);
        }
        rules.append(card);
      }
      if(!max)rules.append(node('p','muted','قانونی یافت نشد.'));
    };
    const loadSelected = async () => {
      const token=++revision; loading=true; updateButtons();renderRules();
      const queue=ids().filter(id=>!states.has(id));
      // Bound concurrent requests to avoid flooding PHP-FPM.
      for(let i=0;i<queue.length;i+=3){
        await Promise.all(queue.slice(i,i+3).map(async id=>{
          try {
            const data=await get('/admin/routing/api/panel/'+id+'/rules');
            if(token===revision)states.set(id,{...data,ok:true,rules:Array.isArray(data.rules)?data.rules:[]});
          } catch(e) {if(token===revision)states.set(id,{ok:false,error:e.message});}
        }));
        if(token!==revision)return;
      }
      if(token!==revision)return;
      loading=false;renderRules();updateButtons();
    };
    all.addEventListener('change',()=>{
      if(!discard()){renderPanels();return;}
      selected=new Set(all.checked?panels.map(p=>p.id):[]);
      invalidate();renderPanels();loadSelected();
    });
    const loadFleet = async () => {
      loading=true;updateButtons();invalidate();status.textContent='در حال دریافت پنل‌ها…';
      try{
        const data=await get('/admin/routing/api/panels');
        writeEnabled=!!data.swap_enabled;
        allowed=(data.swap_panel_ids||[]).map(Number).sort((a,b)=>a-b);
        const previous=selected;
        const initial=panels.length===0;
        panels=(data.panels||[]).map(p=>({...p,id:Number(p.id)}));
        selected=new Set(panels.filter(p=>initial?(!writeEnabled||allowed.includes(p.id)):previous.has(p.id)).map(p=>p.id));
        states=new Map();
        byId('rm-write-mode').textContent=writeEnabled?'مجوز اعمال فعال':'فقط خواندنی';
        invalidate();renderPanels();await loadSelected();
      }catch(e){loading=false;status.textContent=e.message;list.textContent='بارگذاری پنل‌ها ناموفق بود؛ دوباره تلاش کنید.';updateButtons();}
    };
    refresh.addEventListener('click',()=>{if(discard())loadFleet();});
    const showResults = rows => {
      results.replaceChildren();results.hidden=false;
      for(const r of rows){
        const row=node('article','rm-result');
        row.append(node('strong','',r.panel_name||'#'+r.panel_id),node('span','muted',r.message||r.status||''));
        if(r.priority_5_before || r.priority_6_before){
          row.append(node('span','rm-result-route','۵: '+(r.priority_5_before||'—')+' ← '+(r.priority_5_after||'—')),
            node('span','rm-result-route','۶: '+(r.priority_6_before||'—')+' ← '+(r.priority_6_after||'—')));
        }
        results.append(row);
      }
    };
    preview.addEventListener('click',async()=>{
      if(operating||selected.size!==8)return;
      approved='';operating=true;updateButtons();results.hidden=true;
      operationStatus.textContent='در حال پیش‌بررسی ۸ پنل…';
      try{
        const res=await get('/admin/routing/api/bulk/swap-5-6/preview',{_csrf:csrf,panel_ids:ids()});
        showResults(res.panels||[]);
        if(res.ready)approved=signature();
        operationStatus.textContent=res.message||'پیش‌نمایش دریافت شد.';
      }catch(e){operationStatus.textContent=e.message;}
      finally{operating=false;updateButtons();}
    });
    apply.addEventListener('click',async()=>{
      if(operating||!writeEnabled||!exact()||approved!==signature())return;
      if(!window.confirm('اولویت ۵ و ۶ هر هشت پنل جابه‌جا شود؟ این عملیات ممکن است خروجی پنل‌ها را متفاوت نگه دارد.'))return;
      approved='';operating=true;updateButtons();
      operationStatus.textContent='در حال اعمال گروهی و بررسی سلامت Xray…';
      try{
        const res=await get('/admin/routing/api/bulk/swap-5-6/apply',{_csrf:csrf,panel_ids:ids()});
        showResults(res.results||[]);
        operationStatus.textContent=res.critical?'هشدار بحرانی: بازگردانی کامل نشده است.':res.stopped?'عملیات متوقف شد؛ نتایج هر پنل را بررسی کنید.':'عملیات پایان یافت؛ نتایج را بررسی کنید.';
      }catch(e){operationStatus.textContent=e.message+' — وضعیت پنل‌ها را بررسی کنید.';}
      finally{operating=false;draft=null;states=new Map();await loadSelected();updateButtons();}
    });
    loadFleet();
  }

  const outboundPage = document.querySelector('.outbound-page');
  if (outboundPage) {
    const csrf = outboundPage.getAttribute('data-csrf') || '';
    const byId = (id) => document.getElementById(id);
    const panelListEl = byId('outbound-panel-list');
    const selectAllEl = byId('outbound-select-all');
    const editorStatus = byId('outbound-editor-status');
    const listWrap = byId('outbound-list-wrap');
    const templateBody = byId('outbound-template-body');
    const templateCards = byId('outbound-template-cards');
    const subscriptionBody = byId('outbound-subscription-body');
    const subscriptionCards = byId('outbound-subscription-cards');
    let panels = [];
    let activePanelId = 0;
    let persistEnabled = false;
    let saveMode = 'disabled';
    let allowedPanelIds = [];
    let createBusy = false;

    const selectedPanelIds = () => panels.filter((p) => p._checked).map((p) => Number(p.id));
    const sortedIds = (ids) => ids.map(Number).sort((a, b) => a - b);
    const exactAllowedSelection = (ids) => {
      const selected = sortedIds(ids);
      const allowed = sortedIds(allowedPanelIds);
      if(saveMode==='selected')return selected.length>0 && new Set(selected).size===selected.length && selected.every(id=>allowed.includes(id));
      return allowed.length > 0 && selected.length === allowed.length
        && selected.every((id, index) => id === allowed[index]);
    };
    const modal = () => window.JaySubOutboundModal;
    const appendTextCell = (tr, text) => {
      const td = document.createElement('td');
      td.textContent = text == null ? '' : String(text);
      tr.appendChild(td);
    };

    const fetchJson = async (url, options = {}) => {
      const response = await fetch(url, { credentials: 'same-origin', ...options });
      let data;
      try {
        data = await response.json();
      } catch {
        throw new Error('پاسخ سرور JSON معتبر نبود؛ عملیات را دوباره اجرا نکنید و وضعیت پنل‌ها را بررسی کنید.');
      }
      if (!response.ok || data.ok === false) {
        throw new Error(data.error || 'درخواست با خطا مواجه شد (HTTP ' + response.status + ')');
      }
      return data;
    };

    const postJson = (url, payload) => fetchJson(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ _csrf: csrf, ...payload }),
    });

    const normalizedStatus = (status) => String(status || '').replace(/[^a-z0-9_-]/gi, '');
    const labelForStatus = (status) => ({
      ready: 'آماده افزودن', already_exists: 'از قبل موجود',
      tag_conflict: 'تداخل Tag', invalid: 'نامعتبر',
      connection_failed: 'عدم اتصال', failed: 'ناموفق',
      success: 'ایجاد شد', critical: 'خطای بحرانی',
    })[status] || status || 'نامشخص';

    const renderActionResults = (rows, summary) => {
      const box = byId('outbound-action-results');
      const list = byId('outbound-action-rows');
      if (!box || !list) return;
      box.hidden = false;
      byId('outbound-action-summary').textContent = summary;
      list.replaceChildren();
      (rows || []).forEach((r) => {
        const line = document.createElement('div');
        line.className = 'outbound-action-row outbound-status-' + normalizedStatus(r.status);
        const name = r.panel_name || ('#' + (r.panel_id || '?'));
        const details = r.message ? ' — ' + r.message : '';
        line.textContent = name + ': ' + labelForStatus(r.status) + details;
        list.appendChild(line);
      });
    };

    const statusClass = (p) => {
      const st = (p.connection_status || '').toLowerCase();
      if (st === 'ok' || st === 'connected') return 'ok';
      if (st === 'error' || st === 'failed') return 'err';
      return 'unknown';
    };

    const renderPanelList = () => {
      if (!panelListEl) return;
      panelListEl.replaceChildren();
      if (!panels.length) {
        panelListEl.textContent = 'پنلی ثبت نشده است.';
        if (selectAllEl) selectAllEl.checked = false;
        return;
      }
      panels.forEach((p) => {
        const row = document.createElement('div');
        row.className = 'routing-panel-item rm-panel' + (p._checked ? ' is-selected' : '') + (p.id === activePanelId ? ' is-active' : '');
        const label = document.createElement('label');
        label.className = 'routing-panel-check';
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'routing-panel-cb';
        cb.checked = !!p._checked;
        cb.disabled = createBusy || (persistEnabled && !allowedPanelIds.includes(Number(p.id)));
        label.appendChild(cb);
        const meta = document.createElement('div');
        meta.className = 'routing-panel-meta';
        const strong = document.createElement('strong');
        strong.className = 'routing-panel-name';
        strong.textContent = p.name || '';
        const st = document.createElement('span');
        st.className = 'routing-status ' + statusClass(p);
        st.textContent = p.connection_status || 'unknown';
        meta.appendChild(strong);
        meta.appendChild(st);
        row.appendChild(label);
        row.appendChild(meta);
        meta.addEventListener('click', () => loadOutbounds(p.id));
        cb.addEventListener('click', (ev) => ev.stopPropagation());
        cb.addEventListener('change', () => {
          if(createBusy){cb.checked=!!p._checked;return;}
          p._checked = cb.checked;
          row.classList.toggle('is-selected',cb.checked);
          if (selectAllEl) {
            selectAllEl.checked = panels.every((x) => x._checked);
            selectAllEl.indeterminate = panels.some((x) => x._checked) && !selectAllEl.checked;
          }
        });
        panelListEl.appendChild(row);
      });
      if (selectAllEl) {
        selectAllEl.checked = panels.every((x) => x._checked);
        selectAllEl.indeterminate = panels.some((x) => x._checked) && !selectAllEl.checked;
      }
    };

    const fillOutboundTable = (tbody, cardsEl, rows, showKind) => {
      tbody?.replaceChildren();
      cardsEl?.replaceChildren();
      (rows || []).forEach((ob) => {
        const prot = ob.protected ? 'محافظت‌شده' : 'عادی';
        const kind = ob.kind === 'subscription' ? 'اشتراک' : 'قالب';
        if (tbody) {
          const tr = document.createElement('tr');
          appendTextCell(tr, ob.priority);
          appendTextCell(tr, ob.tag);
          appendTextCell(tr, ob.protocol);
          appendTextCell(tr, showKind ? kind : prot);
          tbody.appendChild(tr);
        }
        if (cardsEl) {
          const card = document.createElement('article');
          card.className = 'routing-rule-card rm-outbound-card';
          const title = document.createElement('strong');
          title.textContent = ob.tag || '';
          const detail = document.createElement('span');
          detail.textContent = ' — ' + (ob.protocol || '') + ' (' + (showKind ? kind : prot) + ')';
          card.append(title, detail);
          cardsEl.appendChild(card);
        }
      });
    };

    const loadOutbounds = async (panelId) => {
      activePanelId = panelId;
      renderPanelList();
      if (editorStatus) editorStatus.textContent = 'در حال دریافت…';
      if (listWrap) listWrap.hidden = true;
      try {
        const data = await fetchJson('/admin/outbounds/api/panel/' + panelId + '/outbounds');
        if (activePanelId !== panelId) return;
        const tc = (data.template_outbounds || []).length;
        const sc = (data.subscription_outbounds || []).length;
        if (editorStatus) editorStatus.textContent = 'اتصال: ' + (data.connection_ok ? 'OK' : 'خطا') + ' — ' + tc + ' قالب، ' + sc + ' اشتراک';
        if (listWrap) listWrap.hidden = false;
        fillOutboundTable(templateBody, templateCards, data.template_outbounds || [], false);
        fillOutboundTable(subscriptionBody, subscriptionCards, data.subscription_outbounds || [], true);
      } catch (error) {
        if (editorStatus && activePanelId === panelId) editorStatus.textContent = error.message || 'خطا در خواندن پنل';
      }
    };

    byId('outbound-add-btn')?.addEventListener('click', () => modal()?.open());
    selectAllEl?.addEventListener('change', () => {
      if(createBusy)return;
      panels.forEach((p) => {
        p._checked = !!selectAllEl.checked
          && (!persistEnabled || allowedPanelIds.includes(Number(p.id)));
      });
      renderPanelList();
    });

    // "Create" is the only write entry point. Always read/preview all selected
    // panels first, fail closed on any conflict, then call the existing guarded
    // apply endpoint. The backend lock remains authoritative.
    document.addEventListener('jaysub:outbound-create', async (event) => {
      if (createBusy) return;
      const raw = event.detail?.json;
      const ids = selectedPanelIds();
      if (!ids.length) {
        modal()?.setState({ kind: 'error', message: 'حداقل یک پنل مقصد را انتخاب کنید.' });
        return;
      }
      if (typeof raw !== 'string' || !raw.trim()) {
        modal()?.setState({ kind: 'error', message: 'JSON اوتباند نامعتبر است.' });
        return;
      }

      createBusy = true;
      renderPanelList();
      if(selectAllEl)selectAllEl.disabled=true;
      modal()?.setState({ busy: true, kind: 'info', message: 'در حال بررسی همه پنل‌های انتخاب‌شده…', rows: [] });
      const payload = { outbound_json: raw, panel_ids: ids };
      try {
        const preview = await postJson('/admin/outbounds/api/bulk/preview-json', payload);
        const rows = Array.isArray(preview.panels) ? preview.panels : [];
        if (rows.length !== ids.length || sortedIds(rows.map(r=>r.panel_id)).join(',')!==sortedIds(ids).join(',')) {
          modal()?.setState({ kind: 'error', message: 'پاسخ پیش‌نمایش برای همه پنل‌ها کامل نیست؛ هیچ تغییری اعمال نشد.', rows });
          return;
        }
        const invalid = rows.filter((r) => !['ready', 'already_exists'].includes(r.status));
        if (invalid.length) {
          modal()?.setState({
            kind: 'error',
            message: invalid.length + ' پنل آماده نیستند (تداخل Tag یا مشکل اتصال). برای ایمنی هیچ اوتباندی ایجاد نشد.',
            rows,
          });
          return;
        }
        if (!persistEnabled) {
          modal()?.setState({
            kind: 'warning',
            message: 'پیش‌نمایش ' + ids.length + ' پنل انجام شد، اما ذخیره واقعی Outbound هنوز قفل است؛ هیچ تغییری روی سرورها انجام نشد.',
            rows,
          });
          return;
        }
        if (!exactAllowedSelection(ids)) {
          modal()?.setState({
            kind: 'warning',
            message: saveMode === 'fleet'
              ? 'در حالت Fleet باید دقیقاً همان ۸ پنل مجاز انتخاب شوند؛ هیچ تغییری اعمال نشد.'
              : 'ذخیره فقط برای یک پنل آزمایشی (Canary) مجاز است؛ هیچ تغییری اعمال نشد.',
            rows,
          });
          return;
        }
        if (rows.every((r) => r.status === 'already_exists')) {
          modal()?.setState({ kind: 'info', message: 'این Outbound از قبل روی تمام پنل‌های انتخاب‌شده وجود دارد.', rows });
          return;
        }

        const ready = rows.filter((r) => r.status === 'ready').length;
        // A single explicit confirmation after all read-only checks.
        if (!window.confirm('ایجاد Outbound روی ' + ready + ' پنل؟ این عملیات تنظیمات Xray را تغییر می‌دهد.')) {
          modal()?.setState({ kind: 'info', message: 'عملیات لغو شد؛ هیچ تغییری انجام نشد.', rows });
          return;
        }

        modal()?.setState({ kind: 'info', message: 'در حال اعمال روی پنل‌ها؛ فرم را نبندید…', rows });
        const applied = await postJson('/admin/outbounds/api/bulk/apply-json', payload);
        const results = Array.isArray(applied.results) ? applied.results : [];
        const allOk = !applied.stopped && results.length === ids.length
          && results.every((r) => r.ok === true && ['success', 'already_exists'].includes(r.status));
        renderActionResults(
          results,
          allOk ? 'ایجاد Outbound روی پنل‌های انتخاب‌شده انجام شد.' : 'عملیات کامل نشد؛ وضعیت هر پنل را بررسی کنید.',
        );
        if (!allOk) {
          modal()?.setState({ kind: 'error', message: 'برخی پنل‌ها ناموفق بودند؛ نتیجه هر پنل را بررسی کنید. برای جلوگیری از تکرار، عملیات را بدون بررسی دوباره اجرا نکنید.', rows: results });
          return;
        }
        modal()?.setState({ kind: 'success', message: 'Outbound با موفقیت روی پنل‌های انتخاب‌شده ایجاد شد.', rows: results, close: true });
        if (activePanelId) void loadOutbounds(activePanelId);
      } catch (error) {
        modal()?.setState({
          kind: 'error',
          message: (error.message || 'خطای نامشخص') + ' — وضعیت پنل‌ها را قبل از تلاش مجدد بررسی کنید.',
        });
      } finally {
        createBusy = false;
        if(selectAllEl)selectAllEl.disabled=false;
        renderPanelList();
        modal()?.setState({ busy: false });
      }
    });

    fetchJson('/admin/outbounds/api/panels')
      .then((res) => {
        persistEnabled = !!res.persist_enabled;
        saveMode = String(res.save_mode || 'disabled');
        allowedPanelIds = Array.isArray(res.allowed_panel_ids)
          ? res.allowed_panel_ids.map(Number).filter((id) => Number.isInteger(id) && id > 0)
          : [];
        const candidate = Number(res.canary_panel_id);
        // Backward compatibility for older API responses that exposed only canary_panel_id.
        if (persistEnabled && saveMode === 'disabled'
            && Number.isInteger(candidate) && candidate > 0) {
          saveMode = 'canary';
        }
        if (saveMode === 'canary' && allowedPanelIds.length === 0
            && Number.isInteger(candidate) && candidate > 0) {
          allowedPanelIds = [candidate];
        }
        const allowed = new Set(allowedPanelIds);
        // Locked mode previews all panels. Canary/Fleet modes preselect only the exact allowlist.
        panels = (res.panels || []).map((p) => ({
          ...p, id: Number(p.id),
          _checked: persistEnabled ? allowed.has(Number(p.id)) : true,
        }));
        const hint = outboundPage.querySelector('.outbound-safety-hint');
        if (hint && saveMode === 'canary') {
          const canaryTarget = allowedPanelIds[0] || candidate;
          hint.textContent = 'حالت Canary: ذخیره فقط روی پنل آزمایشی #' + canaryTarget + ' مجاز است.';
        } else if (hint && saveMode === 'selected') {
          hint.textContent = 'ساخت گروهی فعال است: فقط پنل‌های تیک‌خورده و مجاز تغییر می‌کنند. پیشوند JaySub- خودکار است.';
        } else if (hint && saveMode === 'fleet') {
          hint.textContent = 'حالت Fleet: ذخیره فقط روی همان ۸ پنل مجاز انجام می‌شود؛ پیش از هر تغییر، پیش‌نمایش همه پنل‌ها بررسی می‌شود.';
        } else if (hint) {
          hint.textContent = 'حالت فقط‌خواندنی: پیش‌نمایش فعال است؛ برای نوشتن باید Canary یا whitelist دقیق ۸ پنل در config.php فعال شود.';
        }
        renderPanelList();
      })
      .catch((error) => {
        if (panelListEl) panelListEl.textContent = error.message || 'بارگذاری پنل‌ها ناموفق بود.';
      });

  }
});
