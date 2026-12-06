<?php
require_once __DIR__ . '/auth.php';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Plans & Payments - MT-API Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{--ink:#1e293b;--muted:#64748b;--line:#e6e9f2;--brand:#6366f1;--grad:linear-gradient(135deg,#6366f1 0%,#8b5cf6 48%,#06b6d4 100%);--shadow:0 1px 2px rgba(15,23,42,.06),0 10px 24px rgba(15,23,42,.10)}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,Arial,sans-serif;color:var(--ink);background:linear-gradient(135deg,#e0e7ff 0%,#fdf2f8 45%,#ecfeff 100%);min-height:100vh;font-size:14px}
.wrap{max-width:1200px;margin:0 auto;padding:16px}
.top{display:flex;gap:10px;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;box-shadow:var(--shadow);margin-bottom:14px;overflow:hidden}
.head{padding:12px 14px;background:linear-gradient(90deg,#4f46e5,#7c3aed 55%,#0891b2);color:#fff;font-weight:700;display:flex;justify-content:space-between;gap:10px;align-items:center}
.body{padding:14px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px}
label{display:block;font-size:12px;color:#475569;margin-bottom:4px;font-weight:600}
input,select{width:100%;height:40px;border:1px solid #cbd5e1;border-radius:10px;padding:0 10px;font:inherit}
.btn{height:38px;padding:0 14px;border:0;border-radius:10px;background:linear-gradient(135deg,#6366f1,#06b6d4);color:#fff;font-weight:700;cursor:pointer}
.btn2{background:#fff;color:var(--ink);border:1px solid #cbd5e1}
.btn-danger{background:linear-gradient(135deg,#f43f5e,#dc2626)}
table{width:100%;border-collapse:collapse}th,td{padding:8px 6px;border-bottom:1px solid #eef2f7;text-align:left;font-size:13px;vertical-align:top}
th{color:#475569;font-size:12px}
.muted{color:var(--muted);font-size:12px}
.msg{padding:10px 12px;border-radius:10px;margin-bottom:12px;display:none}.msg.ok{display:block;background:#ecfdf5;border:1px solid #86efac;color:#166534}.msg.err{display:block;background:#fef2f2;border:1px solid #fca5a5;color:#991b1b}
.pill{display:inline-block;padding:2px 8px;border-radius:999px;background:#eef2ff;font-size:11px;font-weight:700}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:end}
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div>
      <h2 style="margin:0">Plans & Payments</h2>
      <div class="muted">Super admin: manage captive portal plans, payment providers (sandbox), and orders.</div>
    </div>
    <div class="row">
      <a class="btn btn2" href="admin.php" style="display:inline-flex;align-items:center;text-decoration:none">Back to Admin</a>
      <a class="btn btn2" href="index.php" style="display:inline-flex;align-items:center;text-decoration:none">Panel</a>
    </div>
  </div>
  <div id="msg" class="msg"></div>

  <div class="card">
    <div class="head"><span>Payment Settings</span><span class="pill">Sandbox first</span></div>
    <div class="body">
      <div class="grid">
        <div><label>Mode</label><select id="sandbox_mode"><option value="1">Sandbox / Test</option><option value="0">Live</option></select></div>
        <div><label>Tanzania default provider</label><select id="active_tz_provider"><option value="harakapay">HarakaPay (default)</option><option value="abliner">Abliner</option></select></div>
        <div><label>Portal title</label><input id="portal_title" placeholder="Internet Access"></div>
      </div>
      <div class="grid" style="margin-top:10px">
        <div><label>Paystack secret key (Kenya)</label><input id="paystack_secret_key" placeholder="sk_test_..."></div>
        <div><label>Paystack public key</label><input id="paystack_public_key" placeholder="pk_test_..."></div>
        <div><label>Paystack base URL</label><input id="paystack_base_url" placeholder="https://api.paystack.co"></div>
        <div><label>HarakaPay API key (TZ)</label><input id="harakapay_api_key" placeholder="hpk_..."></div>
        <div><label>HarakaPay base URL</label><input id="harakapay_base_url" placeholder="https://harakapay.net"></div>
        <div><label>HarakaPay webhook secret</label><input id="harakapay_webhook_secret" placeholder="webhook secret"></div>
        <div><label>Abliner API key (TZ)</label><input id="abliner_api_key" placeholder="api key"></div>
        <div><label>Abliner base URL</label><input id="abliner_base_url" placeholder="https://abliner.net/api/v1"></div>
        <div><label>Abliner webhook secret</label><input id="abliner_webhook_secret" placeholder="webhook secret"></div>
      </div>
      <div class="row" style="margin-top:12px">
        <button class="btn" id="saveSettingsBtn">Save settings</button>
        <div class="muted">Kenya uses Paystack. Tanzania uses selected default (HarakaPay/Abliner). Captive uses this automatically.</div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="head"><span>Create / Edit Plan</span></div>
    <div class="body">
      <input type="hidden" id="plan_id">
      <div class="grid">
        <div><label>Name</label><input id="name" placeholder="1 Hour"></div>
        <div><label>Router (owner:identity, blank = any)</label><input id="router_identity" placeholder="admin:1"></div>
        <div><label>Hotspot profile</label><input id="profile" placeholder="default"></div>
        <div><label>Server</label><input id="server" placeholder="all"></div>
        <div><label>Currency</label><select id="currency"><option value="KES">KES (Kenya - Paystack)</option><option value="TZS">TZS (Tanzania - HarakaPay/Abliner)</option></select></div>
        <div><label>Price (KES cents / TZS whole)</label><input id="price_cents" type="number" min="1" placeholder="1000"></div>
        <div><label>Duration minutes (0=unlimited)</label><input id="duration_minutes" type="number" min="0" value="60"></div>
        <div><label>Data limit MB (0=unlimited)</label><input id="data_limit_mb" type="number" min="0" value="0"></div>
        <div><label>Sort order</label><input id="sort_order" type="number" value="0"></div>
        <div><label>Active</label><select id="active"><option value="1">Yes</option><option value="0">No</option></select></div>
        <div><label>Auto-login after payment</label><select id="auto_login"><option value="1">Yes (direct pay)</option><option value="0">No</option></select></div>
        <div><label>Show code/voucher login</label><select id="code_login"><option value="1">Yes</option><option value="0">No</option></select></div>
      </div>
      <div class="row" style="margin-top:12px">
        <button class="btn" id="savePlanBtn">Save plan</button>
        <button class="btn btn2" id="resetPlanBtn" type="button">Reset</button>
        <div class="muted">For direct-pay packages set Auto-login Yes. User can still use code if enabled.</div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="head"><span>Plans</span><button class="btn btn2" id="refreshBtn" style="height:30px">Refresh</button></div>
    <div class="body" style="overflow:auto">
      <table id="plansTable"><thead><tr><th>Name</th><th>Router</th><th>Profile</th><th>Price</th><th>Duration</th><th>Data</th><th>Mode</th><th>Active</th><th></th></tr></thead><tbody></tbody></table>
    </div>
  </div>

  <div class="card">
    <div class="head"><span>Recent Orders</span></div>
    <div class="body" style="overflow:auto">
      <table id="ordersTable"><thead><tr><th>Ref</th><th>Plan</th><th>Phone</th><th>Amount</th><th>Status</th><th>User</th><th>Created</th><th></th></tr></thead><tbody></tbody></table>
      <div class="muted" style="margin-top:8px">Sandbox: confirm manually via <code>payment_sandbox_confirm.php?reference=...</code> or use webhook simulator.</div>
    </div>
  </div>
</div>
<script>
const token = localStorage.getItem('mt-token') || '';
function msg(t, ok){ const el=document.getElementById('msg'); el.className='msg '+(ok?'ok':'err'); el.textContent=t; el.style.display='block'; }
async function api(action, body={}) {
  const r = await fetch('admin_payment_api.php?action='+encodeURIComponent(action)+'&token='+encodeURIComponent(token), {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({...body, token})});
  return r.json();
}
function v(id){ return document.getElementById(id).value; }
function sv(id,val){ document.getElementById(id).value = val ?? ''; }
function money(p){ return p.currency==='KES' ? ('KES '+(p.price_cents/100).toFixed(0)) : ('TZS '+Number(p.price_cents).toLocaleString()); }
function dur(m){ m=+m; if(!m) return 'Unlimited'; return m>=60 ? (m/60)+' hr' : m+' min'; }
function mb(x){ x=+x; if(!x) return 'Unlimited'; return x>=1024 ? (x/1024)+' GB' : x+' MB'; }
function esc(s){ return String(s??'').replace(/[&<>"]/g,m=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' }[m])); }

async function load(){
  const d = await api('list');
  if(!d.success){ msg(d.message||'Failed to load (admin login required)', false); return; }
  const s=d.settings||{};
  ['sandbox_mode','active_tz_provider','portal_title','paystack_secret_key','paystack_public_key','paystack_base_url','harakapay_api_key','harakapay_base_url','harakapay_webhook_secret','abliner_api_key','abliner_base_url','abliner_webhook_secret'].forEach(k=>{ if(s[k]!==undefined) sv(k,s[k]); });
  const tb=document.querySelector('#plansTable tbody'); tb.innerHTML='';
  (d.plans||[]).forEach(p=>{
    const tr=document.createElement('tr');
    tr.innerHTML = `<td><b>${esc(p.name)}</b></td><td>${esc(p.router_identity||'any')}</td><td>${esc(p.profile)}</td><td>${money(p)}</td><td>${dur(p.duration_minutes)}</td><td>${mb(p.data_limit_mb)}</td><td>${p.auto_login==1?'Auto-login':''}${p.auto_login==1&&p.code_login==1?' + ':''}${p.code_login==1?'Code':''}</td><td>${p.active==1?'Yes':'No'}</td><td><button class="btn btn2" data-edit="${esc(p.id)}">Edit</button> <button class="btn btn-danger" data-del="${esc(p.id)}">Delete</button></td>`;
    tr.querySelector('[data-edit]').onclick=()=>fillPlan(p);
    tr.querySelector('[data-del]').onclick=()=>delPlan(p.id);
    tb.appendChild(tr);
  });
  loadOrders();
}
function fillPlan(p){
  sv('plan_id',p.id); sv('name',p.name); sv('router_identity',p.router_identity); sv('profile',p.profile); sv('server',p.server);
  sv('currency',p.currency); sv('price_cents',p.price_cents); sv('duration_minutes',p.duration_minutes); sv('data_limit_mb',p.data_limit_mb);
  sv('sort_order',p.sort_order); sv('active',p.active); sv('auto_login',p.auto_login); sv('code_login',p.code_login);
  window.scrollTo({top:0,behavior:'smooth'});
}
async function delPlan(id){ if(!confirm('Delete plan?')) return; const d=await api('delete_plan',{id}); msg(d.message||d.error, d.success); load(); }
async function loadOrders(){
  const d = await api('orders');
  const tb=document.querySelector('#ordersTable tbody'); tb.innerHTML='';
  (d.orders||[]).forEach(o=>{
    const tr=document.createElement('tr');
    const amt = o.currency==='KES' ? ('KES '+(o.amount_cents/100).toFixed(0)) : ('TZS '+Number(o.amount_cents).toLocaleString());
    tr.innerHTML = `<td>${esc(o.reference)}</td><td>${esc((JSON.parse(o.meta_json||'{}').plan_name)||o.plan_id)}</td><td>${esc(o.phone)}</td><td>${amt}</td><td>${esc(o.status)}</td><td>${esc(o.username||'')}</td><td>${esc(o.created_at||'')}</td><td>${(o.status==='paid'||o.status==='provision_failed')?'<button class="btn btn2" data-prov="'+esc(o.id)+'">Provision</button>':''}${o.status==='pending'?'<button class="btn btn2" data-sim="'+esc(o.reference)+'">Simulate paid</button>':''}</td>`;
    const p=tr.querySelector('[data-prov]'); if(p) p.onclick=async()=>{ p.disabled=true; const r=await api('provision_order',{id:o.id}); msg((r.result&&r.result.message)||r.message||r.error, !!(r.result&&r.result.ok)); loadOrders(); };
    const s=tr.querySelector('[data-sim]'); if(s) s.onclick=async()=>{ s.disabled=true; const r=await fetch('payment_sandbox_confirm.php?reference='+encodeURIComponent(o.reference)); const j=await r.json(); msg(j.message||j.error||(j.success?'Confirmed':'Failed'), !!j.success); loadOrders(); };
    tb.appendChild(tr);
  });
}

document.getElementById('saveSettingsBtn').onclick = async ()=>{
  const body={};
  ['sandbox_mode','active_tz_provider','portal_title','paystack_secret_key','paystack_public_key','paystack_base_url','harakapay_api_key','harakapay_base_url','harakapay_webhook_secret','abliner_api_key','abliner_base_url','abliner_webhook_secret'].forEach(k=>body[k]=v(k));
  const d = await api('save_settings', body); msg(d.message||d.error, d.success);
};
document.getElementById('savePlanBtn').onclick = async ()=>{
  const body={id:v('plan_id'),name:v('name'),router_identity:v('router_identity'),profile:v('profile')||'default',server:v('server')||'all',currency:v('currency'),price_cents:+v('price_cents'),duration_minutes:+v('duration_minutes'),data_limit_mb:+v('data_limit_mb'),sort_order:+v('sort_order'),active:+v('active'),auto_login:+v('auto_login'),code_login:+v('code_login')};
  const d = await api('save_plan', body); msg(d.message||d.error, d.success); if(d.success){ document.getElementById('resetPlanBtn').click(); load(); }
};
document.getElementById('resetPlanBtn').onclick = ()=>{ ['plan_id','name','router_identity'].forEach(k=>sv(k,'')); sv('profile','default'); sv('server','all'); sv('currency','KES'); sv('price_cents',''); sv('duration_minutes','60'); sv('data_limit_mb','0'); sv('sort_order','0'); sv('active','1'); sv('auto_login','1'); sv('code_login','1'); };
document.getElementById('refreshBtn').onclick = load;
load();
</script>
</body>
</html>