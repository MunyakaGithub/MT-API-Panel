<?php
/**
 * Captive portal (public). Reuse Bongowifi-style captive pattern:
 * plans -> pay -> poll status -> auto-login (direct pay) or show voucher code.
 * No admin login. No router credentials exposed.
 */
require_once __DIR__ . '/lib/common.php';
$router = htmlspecialchars((string)($_GET['router'] ?? $_GET['identity'] ?? ''), ENT_QUOTES, 'UTF-8');
$owner = htmlspecialchars((string)($_GET['owner'] ?? ''), ENT_QUOTES, 'UTF-8');
$mac = htmlspecialchars((string)($_GET['mac'] ?? $_GET['client-mac'] ?? ''), ENT_QUOTES, 'UTF-8');
$ip = htmlspecialchars((string)($_GET['ip'] ?? $_GET['client-ip'] ?? ''), ENT_QUOTES, 'UTF-8');
$linkLogin = htmlspecialchars((string)($_GET['link-login'] ?? $_GET['link-login-only'] ?? ''), ENT_QUOTES, 'UTF-8');
$linkOrig = htmlspecialchars((string)($_GET['link-orig'] ?? $_GET['dst'] ?? ''), ENT_QUOTES, 'UTF-8');
$error = htmlspecialchars((string)($_GET['error'] ?? ''), ENT_QUOTES, 'UTF-8');
$base = htmlspecialchars(pay_base_url(), ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>WiFi Portal</title>
<style>
:root{--bg:#0f172a;--card:#111827;--muted:#94a3b8;--line:#243042;--accent:#06b6d4;--accent2:#6366f1;--ok:#22c55e;--bad:#ef4444}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,Arial,sans-serif;background:linear-gradient(135deg,#0f172a,#1e1b4b 50%,#0c4a6e);color:#e5e7eb;min-height:100vh;padding:16px}
.wrap{max-width:980px;margin:0 auto}.brand{display:flex;align-items:center;gap:12px;margin-bottom:16px}
.brand img{width:56px;height:56px;object-fit:contain;background:#fff;border-radius:12px;padding:6px}
.card{background:rgba(17,24,39,.92);border:1px solid var(--line);border-radius:16px;padding:16px;margin-bottom:14px;box-shadow:0 10px 30px rgba(0,0,0,.25)}
h1{margin:0;font-size:22px} h2{margin:0 0 10px;font-size:16px} .muted{color:var(--muted);font-size:13px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
.plan{border:1px solid #334155;border-radius:14px;padding:14px;background:#0b1220;cursor:pointer}
.plan.active{border-color:var(--accent);box-shadow:0 0 0 2px rgba(6,182,212,.25)}
.plan .name{font-weight:700;font-size:16px}.plan .price{font-size:22px;font-weight:800;margin:6px 0;color:#67e8f9}
.plan .meta{font-size:12px;color:var(--muted)}
label{display:block;font-size:13px;color:#cbd5e1;margin:10px 0 6px}
input,select{width:100%;padding:12px;border-radius:10px;border:1px solid #334155;background:#020617;color:#e5e7eb;font:inherit}
.row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.btn{display:inline-block;padding:12px 16px;border:0;border-radius:10px;background:linear-gradient(135deg,var(--accent2),var(--accent));color:#fff;font-weight:700;cursor:pointer;font:inherit}
.btn:disabled{opacity:.6;cursor:not-allowed}.btn2{background:#1f2937;border:1px solid #334155}
.msg{padding:10px 12px;border-radius:10px;margin-top:10px;font-size:14px}.msg.ok{background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.35)}.msg.err{background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.35)}.msg.info{background:rgba(6,182,212,.1);border:1px solid rgba(6,182,212,.3)}
.codebox{font-size:20px;font-weight:800;letter-spacing:1px;background:#020617;padding:12px;border-radius:10px;border:1px dashed #334155;word-break:break-all}
.small{font-size:12px;color:var(--muted)}
@media(max-width:640px){.row{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="wrap">
  <div class="brand">
    <img src="logo.png" alt="Logo" onerror="this.style.display='none'">
    <div><h1 id="portalTitle">Internet Access</h1><div class="muted" id="portalSub">Select a package, pay, and get connected.</div></div>
  </div>

  <div class="card">
    <h2>1. Choose a package</h2>
    <div id="plans" class="grid"><div class="muted">Loading plans...</div></div>
  </div>

  <div class="card">
    <h2>2. Pay with Mobile Money</h2>
    <div class="row">
      <div><label>Phone number</label><input id="phone" placeholder="07XXXXXXXX or 01XXXXXXXX"></div>
      <div><label>Payment method</label>
        <select id="provider">
          <option value="">Auto (recommended)</option>
          <option value="paystack">Paystack (Kenya / M-Pesa)</option>
          <option value="harakapay">HarakaPay (Tanzania)</option>
          <option value="abliner">Abliner (Tanzania)</option>
        </select>
      </div>
    </div>
    <label>Email (optional, for receipt)</label><input id="email" placeholder="you@example.com">
    <div style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn" id="payBtn">Pay now</button>
      <span class="small" id="payHint">You will receive a prompt on your phone.</span>
    </div>
    <div id="payMsg"></div>
  </div>

  <div class="card" id="statusCard" style="display:none">
    <h2>3. Payment status</h2>
    <div id="statusMsg" class="msg info">Waiting...</div>
    <div id="credBox" style="display:none;margin-top:12px">
      <div class="muted" style="margin-bottom:6px">Your access code (also your password)</div>
      <div class="codebox" id="credUser">-</div>
      <div class="small" style="margin-top:8px">Username: <b id="credUser2"></b> &nbsp; Password: <b id="credPass"></b></div>
      <div style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn" id="loginBtn">Connect now</button>
        <button class="btn btn2" id="copyBtn">Copy code</button>
      </div>
      <div id="loginMsg"></div>
    </div>
  </div>

  <div class="card">
    <h2>Already have a voucher/code?</h2>
    <div class="row">
      <div><label>Username / Code</label><input id="vUser" placeholder="Enter code"></div>
      <div><label>Password</label><input id="vPass" placeholder="Enter password (same as code for vouchers)"></div>
    </div>
    <div style="margin-top:12px"><button class="btn btn2" id="voucherLoginBtn">Login with code</button></div>
    <div id="voucherMsg"></div>
  </div>

  <div class="muted">Powered by MT-API. <?php echo $error ? 'Login error: ' . $error : ''; ?></div>
</div>

<form id="mkLoginForm" method="post" action="<?php echo $linkLogin; ?>" style="display:none">
  <input type="hidden" name="username" id="mkUser">
  <input type="hidden" name="password" id="mkPass">
  <input type="hidden" name="dst" value="<?php echo $linkOrig; ?>">
  <input type="hidden" name="popup" value="true">
</form>

<script>
const CFG = { router: <?php echo json_encode($router); ?>, owner: <?php echo json_encode($owner); ?>, mac: <?php echo json_encode($mac); ?>, ip: <?php echo json_encode($ip); ?>, linkLogin: <?php echo json_encode($linkLogin); ?>, linkOrig: <?php echo json_encode($linkOrig); ?>, base: <?php echo json_encode($base); ?> };
let selectedPlan = null;
let currentOrder = null;
let pollTimer = null;

function msg(el, text, kind='info'){ el.innerHTML = '<div class="msg '+kind+'">'+escapeHtml(text)+'</div>'; }
function escapeHtml(s){ return String(s).replace(/[&<>"']/g, m=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[m])); }
function qs(id){ return document.getElementById(id); }

async function loadPlans(){
  const url = CFG.base + '/portal_plans.php?router=' + encodeURIComponent(CFG.router) + '&owner=' + encodeURIComponent(CFG.owner);
  const r = await fetch(url); const d = await r.json();
  const box = qs('plans'); box.innerHTML = '';
  if (!d.success || !d.plans || !d.plans.length){ box.innerHTML = '<div class="muted">No plans available for this router yet. Please contact admin.</div>'; return; }
  qs('portalTitle').textContent = (d.router && d.router.name ? d.router.name : 'WiFi Access');
  d.plans.forEach(p => {
    const el = document.createElement('div'); el.className = 'plan';
    const price = p.currency === 'KES' ? ('KES ' + (p.price_cents/100).toFixed(0)) : ('TZS ' + Number(p.price_cents).toLocaleString());
    const dur = p.duration_minutes ? (p.duration_minutes >= 60 ? (p.duration_minutes/60)+' hr' : p.duration_minutes+' min') : 'Unlimited';
    const data = p.data_limit_mb ? (p.data_limit_mb >= 1024 ? (p.data_limit_mb/1024)+' GB' : p.data_limit_mb+' MB') : 'Unlimited';
    el.innerHTML = '<div class="name">'+escapeHtml(p.name)+'</div><div class="price">'+escapeHtml(price)+'</div><div class="meta">'+escapeHtml(dur)+' • '+escapeHtml(data)+'</div><div class="meta">'+(p.auto_login?'Auto-login after payment':'Voucher/code login')+'</div>';
    el.onclick = ()=>{ document.querySelectorAll('.plan').forEach(x=>x.classList.remove('active')); el.classList.add('active'); selectedPlan = p; };
    box.appendChild(el);
  });
}

async function createPayment(){
  if (!selectedPlan){ msg(qs('payMsg'), 'Select a package first.', 'err'); return; }
  const phone = qs('phone').value.trim();
  if (!phone){ msg(qs('payMsg'), 'Enter your phone number.', 'err'); return; }
  qs('payBtn').disabled = true; msg(qs('payMsg'), 'Sending payment request...', 'info');
  try {
    const r = await fetch(CFG.base + '/payment_create.php', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({
      plan_id: selectedPlan.id, router: CFG.router, owner: CFG.owner, phone, mac: CFG.mac, ip: CFG.ip,
      email: qs('email').value.trim(), provider: qs('provider').value
    })});
    const d = await r.json();
    if (!d.success){ msg(qs('payMsg'), d.error || d.message || 'Payment failed to start.', 'err'); return; }
    currentOrder = d.order;
    msg(qs('payMsg'), d.message || 'Confirm the payment on your phone.', 'ok');
    qs('statusCard').style.display = 'block';
    qs('statusMsg').className = 'msg info';
    qs('statusMsg').textContent = 'Waiting for payment confirmation...';
    startPolling();
  } catch(e){ msg(qs('payMsg'), 'Network error. Try again.', 'err'); }
  finally { qs('payBtn').disabled = false; }
}

function startPolling(){
  if (pollTimer) clearInterval(pollTimer);
  const tick = async ()=>{
    if (!currentOrder) return;
    try {
      const r = await fetch(CFG.base + '/payment_status.php?id=' + encodeURIComponent(currentOrder.id));
      const d = await r.json();
      if (!d.success) return;
      const o = d.order;
      if (o.status === 'pending'){ qs('statusMsg').className='msg info'; qs('statusMsg').textContent='Waiting for payment confirmation on your phone...'; }
      if (o.status === 'paid'){ qs('statusMsg').className='msg info'; qs('statusMsg').textContent='Payment received. Activating your internet access...'; }
      if (o.status === 'failed' || o.status === 'expired'){ qs('statusMsg').className='msg err'; qs('statusMsg').textContent='Payment '+o.status+'. Please try again.'; clearInterval(pollTimer); }
      if (o.status === 'provisioned' && d.credentials){
        clearInterval(pollTimer);
        qs('statusMsg').className='msg ok'; qs('statusMsg').textContent='Payment confirmed. Your access is ready.';
        qs('credBox').style.display='block';
        qs('credUser').textContent = d.credentials.username;
        qs('credUser2').textContent = d.credentials.username;
        qs('credPass').textContent = d.credentials.password;
        // auto-login only for direct-pay auto_login plans
        if (o.auto_login && CFG.linkLogin) {
          qs('loginMsg').innerHTML = '<div class="msg info">Connecting you automatically...</div>';
          setTimeout(()=> doLogin(d.credentials.username, d.credentials.password), 1200);
        }
      }
    } catch(e) {}
  };
  tick(); pollTimer = setInterval(tick, 4000);
}

function doLogin(username, password){
  if (!CFG.linkLogin) { msg(qs('loginMsg')||qs('voucherMsg'), 'Login link missing. Enter code on the WiFi login page.', 'err'); return; }
  qs('mkUser').value = username; qs('mkPass').value = password; qs('mkLoginForm').submit();
}

qs('payBtn').onclick = createPayment;
qs('loginBtn').onclick = ()=>{ if (currentOrder) { doLogin(qs('credUser2').textContent, qs('credPass').textContent); } };
qs('copyBtn').onclick = async ()=>{ try { await navigator.clipboard.writeText(qs('credUser2').textContent); msg(qs('loginMsg'),'Code copied.','ok'); } catch(e){} };
qs('voucherLoginBtn').onclick = ()=>{
  const u = qs('vUser').value.trim(), p = qs('vPass').value.trim() || u;
  if (!u){ msg(qs('voucherMsg'),'Enter your voucher/code.','err'); return; }
  doLogin(u,p);
};

loadPlans().catch(()=>{ qs('plans').innerHTML='<div class="muted">Could not load plans.</div>'; });
</script>
</body>
</html>