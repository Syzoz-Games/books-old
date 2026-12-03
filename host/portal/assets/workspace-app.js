'use strict';
const $ = s => document.querySelector(s);
const esc = v => String(v ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const themeRoot = document.documentElement;
try {
    if (localStorage.getItem('syzoz-theme') === 'light') themeRoot.dataset.theme = 'light';
} catch { /* Keep the default when storage is unavailable. */ }

function themeButton() {
    const dark = themeRoot.dataset.theme === 'dark';
    return `<button class="btn small theme-switch" type="button" aria-pressed="${dark}">Dark mode</button>`;
}

document.addEventListener('click', event => {
    const button = event.target.closest('.theme-switch');
    if (!button) return;
    const theme = themeRoot.dataset.theme === 'dark' ? 'light' : 'dark';
    themeRoot.dataset.theme = theme;
    button.setAttribute('aria-pressed', String(theme === 'dark'));
    try { localStorage.setItem('syzoz-theme', theme); } catch { /* Session-only preference. */ }
});

const paths={grid:'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',key:'M14 3a7 7 0 1 1-5 12L3 21H1v-4l6-6a7 7 0 0 1 7-8z M16 7h.01',users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M22 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',monitor:'M3 3h18v13H3z M8 21h8 M12 16v5',activity:'M3 12h4l3-8 4 16 3-8h4',settings:'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8 M9 3h6l1 3 3 1 2 5-2 5-3 1-1 3H9l-1-3-3-1-2-5 2-5 3-1z',plus:'M12 5v14 M5 12h14',arrow:'M5 12h14 M14 7l5 5-5 5',down:'M12 3v12 M7 10l5 5 5-5 M4 17v4h16v-4',search:'M21 21l-5-5 M10 3a7 7 0 1 0 0 14 7 7 0 0 0 0-14',check:'M5 12l4 4L19 6',clock:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18 M12 7v5l3 2',shield:'M12 2l9 4v6c0 5-9 10-9 10S3 17 3 12V6z M8 12l3 3 5-5',logout:'M9 4H3v16h6 M10 12h11 M17 8l4 4-4 4',close:'M6 6l12 12 M18 6L6 18',left:'M14 6l-6 6 6 6',right:'M10 6l6 6-6 6',menu:'M4 6h16 M4 12h16 M4 18h16',copy:'M9 9h12v12H9z M15 9V3H3v12h6',edit:'M16 3l5 5-12 12H4v-5z M13 6l5 5',info:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18 M12 11v6 M12 7h.01'};
const icon=n=>`<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${paths[n]||paths.grid}"/></svg>`;
const brand=()=>`<div class="brand"><svg class="brandmark" viewBox="0 0 34 36" aria-hidden="true"><path d="M5 8L28 3 19 16 5 20 14 33 29 25" stroke-width="4"/></svg>syzoz<small>ADMIN</small></div>`;
const state={view:location.hash==='#games'?'games':location.hash==='#catalog'?'catalog':location.hash==='#sync'?'sync':'overview',data:null,csrf:'',query:'',filter:'all',page:1};
const labels={overview:'Overview',licenses:'Licenses',catalog:'Catalog access',sync:'Sync activity',games:'Games',users:'Accounts',devices:'Devices',activity:'Activity log',settings:'Settings'};
const icons={overview:'grid',licenses:'key',catalog:'key',sync:'activity',games:'grid',users:'users',devices:'monitor',activity:'activity',settings:'settings'};
const fmt=n=>Number(n||0).toLocaleString();
const date=s=>new Date(s).toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'});
const days=s=>Math.ceil((new Date(s)-new Date(state.data.serverTime))/86400000);
const initials=s=>s.split(' ').slice(0,2).map(x=>x[0]||'').join('').toUpperCase();
const planName=plan=>({1:'Monthly',2:'Yearly',3:'Unlimited'})[plan];
const expiryLabel=l=>l.plan===3?'No expiration':date(l.expires_at);
const status=l=>l.banned?'Banned':l.status===1&&l.plan!==3&&days(l.expires_at)<=0?'Expired':({1:'Active',2:'Suspended',3:'Blocked',4:'Paused',5:'Expired'}[l.status]||'Unknown');
const pill=s=>`<span class="pill ${s.toLowerCase()}">${esc(s)}</span>`;
function toast(message,error=false){const e=$('#toast');e.textContent=message;e.className='show'+(error?' error-toast':'');clearTimeout(toast.timer);toast.timer=setTimeout(()=>e.className='',4500);}
async function api(action,body){const r=await fetch('api.php?action='+encodeURIComponent(action),{method:body?'POST':'GET',headers:body?{'Content-Type':'application/json','X-CSRF-Token':state.csrf}:{},body:body?JSON.stringify(body):undefined,credentials:'same-origin'});let data;try{data=await r.json()}catch{throw new Error('Server unavailable. Check that the PHP preview is running.')}if(!r.ok)throw new Error(data.error||'Request failed.');if(data.csrf)state.csrf=data.csrf;return data;}
async function refresh(){state.data=await api('data');if(state.view==='catalog')await loadCatalogAccess();render();}
async function start(){try{const s=await api('session');state.csrf=s.csrf;if(s.authenticated){try{await refresh()}catch{renderLogin(s.demo)}}else renderLogin(s.demo)}catch(e){$('#app').innerHTML=`<div class="initial"><h2>Workspace unavailable</h2><p>${esc(e.message)}</p></div>`}}
function renderLogin(demo){$('#app').innerHTML=`<div class="login-page"><section class="login-art">${brand()}<div><div class="eyebrow">YOUR TOOLS. YOUR CONTROL.</div><h1>A clear view of<br>every license.</h1><p>Manage access, support your users, and keep your software in the right hands.</p></div><small>Syzoz management · Private workspace</small></section><section class="login-form"><div class="login-card">${themeButton()}<div class="eyebrow">SYZOZ MANAGEMENT</div><h2>Welcome back.</h2><p>Sign in to your license management workspace.</p><form id="login-form" class="formgrid"><label>Email address<input name="email" type="email" autocomplete="username" placeholder="you@yourcompany.com" required></label><label>Password<input name="password" type="password" autocomplete="current-password" required></label><div id="login-error" class="error" role="alert"></div><button class="btn primary" type="submit">Sign in ${icon('arrow')}</button></form>${demo?`<div class="demo-box"><strong>Local preview workspace</strong><br>Explore the interface with sample accounts. Changes are saved on this computer.<button class="btn" data-action="demo">Enter local preview ${icon('arrow')}</button></div>`:''}<p class="hint">Administrator access only. Contact the workspace owner if you need help signing in.</p></div></section></div>`;$('#login-form').onsubmit=async e=>{e.preventDefault();const f=e.currentTarget,b=f.querySelector('button');b.disabled=true;try{await api('login',Object.fromEntries(new FormData(f)));await refresh()}catch(x){$('#login-error').textContent=x.message;b.disabled=false}};}
function render(){const d=state.data;$('#app').innerHTML=`<div class="shell"><aside class="sidebar">${brand()}<button class="mobile-close btn icon" data-action="menu" aria-label="Close navigation">${icon('close')}</button><div class="workspace"><span class="badge-icon">${icon('shield')}</span><span>Syzoz workspace<small>License management</small></span></div><div class="nav-label">WORKSPACE</div><nav>${['overview','licenses','catalog','sync','games','users','devices','activity'].map(v=>`<button data-view="${v}" class="${state.view===v?'active':''}">${icon(icons[v])}${labels[v]}</button>`).join('')}</nav><div class="nav-bottom"><nav><button data-view="settings" class="${state.view==='settings'?'active':''}">${icon('settings')}Settings</button><button data-action="logout">${icon('logout')}Sign out</button></nav><div class="sidebar-note"><strong><span class="status-dot"></span> ${d.demo?'Local preview is running':'Workspace connected'}</strong>${d.demo?'Sample data · stored on this device':'License verification API ready'}<br>Version 1.0</div></div></aside><main class="main"><header class="topbar"><div class="breadcrumb"><button class="btn icon mobile-menu" aria-expanded="false" data-action="menu" aria-label="Toggle navigation">${icon('menu')}</button>Workspace <span>/</span> <b>${labels[state.view]}</b></div><div class="top-right">${themeButton()}<span class="env"><span class="status-dot"></span>${d.demo?'LOCAL PREVIEW':'LIVE WORKSPACE'}</span><span class="avatar" title="${esc(d.email)}">AD</span></div></header><div class="main-content">${page()}<footer class="footer"><span>Syzoz management © ${new Date(d.serverTime).getUTCFullYear()}</span><span>${d.demo?'Preview data is separate from production.':'All times shown in UTC.'}</span></footer></div></main></div>`;wireFilters();labelTableCells();}
function heading(title,description,button='license'){return `<div class="pagehead"><div><h1>${title}</h1><p class="subtitle">${description}</p></div><div class="buttons">${['overview','licenses','users'].includes(state.view)?`<button class="btn" data-action="export" aria-label="Export records">${icon('down')}<span class="export-label">Export</span></button>`:''}${button?`<button class="btn primary" data-action="${button==='user'?'new-user':'new-license'}">${icon('plus')}${button==='user'?'Add account':'Generate key'}</button>`:''}</div></div>`;}
function statusChart(licenses) {
    const groups = [
        ['Active', '#798cff'], ['Paused', '#9c91d7'], ['Suspended', '#e5b86c'],
        ['Blocked', '#df8c93'], ['Expired', '#8190a6'], ['Banned', '#d98ebc']
    ].map(([label, color]) => ({
        label, color, count: licenses.filter(license => status(license) === label).length
    }));
    const total = licenses.length;
    let offset = 0;
    const segments = groups.map(group => {
        const width = total ? 100 * group.count / total : 0;
        const segment = `<rect x="${offset}" y="0" width="${width}" height="12" fill="${group.color}"/>`;
        offset += width;
        return segment;
    }).join('');
    const legend = groups.map(group => `<div class="status-count">
        <span><i class="dot-${group.label.toLowerCase()}"></i>${group.label}</span>
        <strong>${fmt(group.count)}</strong></div>`).join('');
    return `<div class="health"><div class="health-rate"><strong>${total ? Math.round(groups[0].count / total * 100)+'%' : '—'}</strong> active</div>
        <svg class="status-track" viewBox="0 0 100 12" preserveAspectRatio="none" aria-hidden="true">${segments}</svg>
        <div class="status-counts">${legend}</div></div>`;
}
function page(){const d=state.data,l=d.licenses;switch(state.view){case 'overview':{
 const active=l.filter(x=>status(x)==='Active').length,expiring=l.filter(x=>status(x)==='Active'&&x.plan!==3&&days(x.expires_at)<=30).sort((a,b)=>a.expires_at.localeCompare(b.expires_at));
 const stats=[['Total licenses',l.length,'Across all subscription plans','key'],['Active licenses',active,'Verified access to Syzoz','check'],['Projects extracted',l.reduce((n,x)=>n+Number(x.projects),0),'Completed exports · '+fmt(l.reduce((n,x)=>n+Number(x.projects_this_month),0))+' monthly quota starts this month','monitor'],['Expiring soon',expiring.length,'Renewals in the next 30 days','clock']];
 return heading('Overview','License activity and upcoming expirations.')+`<div class="stats">${stats.map(([label,n,note,i])=>`<div class="stat"><div class="stat-label">${label}${icon(i)}</div><div class="stat-number">${fmt(n)}</div><div class="stat-note">${note}</div></div>`).join('')}</div><div class="two-col"><section class="panel"><div class="panel-head"><div><h2>License health</h2><small>Distribution by current status</small></div></div><div class="panel-body">${statusChart(l)}</div></section><section class="panel"><div class="panel-head"><div><h2>Upcoming renewals</h2><small>Active subscriptions expiring within 30 days</small></div><button class="textbutton" data-view="licenses">View all ${icon('arrow')}</button></div><div class="panel-body">${expiring.slice(0,3).map(x=>`<div class="renewal"><span class="initials">${esc(initials(x.name))}</span><div class="person"><strong>${esc(x.name)}</strong><small>${planName(x.plan)} subscription</small></div><div class="due">${days(x.expires_at)} days left<small>${date(x.expires_at)}</small></div><button class="btn small" data-action="edit-license" data-id="${x.id}">Manage</button></div>`).join('')||'<div class="empty">All caught up.<br>No renewals due in the next 30 days.</div>'}<div class="callout">${icon('clock')}Renew early to extend from the current expiry date.</div></div></section></div>`+licensePanel(true);
}case 'licenses':return heading('Licenses','Generate keys, manage subscriptions, and control access.')+licensePanel(false);
case 'catalog':return catalogAccessPage();
case 'games':return SyzozGames.render();
case 'sync':return heading('Sync activity','Manage Google Play, Steam and automatic catalog indexing.',null)+'<iframe class="sync-workspace" src="sync.php" title="Sync activity controls"></iframe>';
case 'users':return heading('Accounts','Manage customer access and assigned licenses.','user')+genericPanel('Customer accounts','Search by name or email…');
case 'devices':return heading('Devices','Review registered machines and control device access.',null)+genericPanel('Registered devices','Search by account or device ID…');
case 'activity':return heading('Activity log','A record of changes made across your workspace.',null)+`<section class="panel"><div class="panel-head"><h2>Recent workspace activity</h2><span class="env">LATEST 200 EVENTS</span></div><div class="activity">${d.audit.map(a=>`<div class="activity-row"><span class="activity-icon">${icon(a.action.startsWith('user')?'users':a.action.startsWith('device')?'monitor':'key')}</span><div><p>${esc(a.detail)}</p><small>${esc(a.action.replaceAll('.',' / '))} · ${esc(a.actor)}</small></div><time>${date(a.created_at)}<br>${new Date(a.created_at).toISOString().slice(11,16)} UTC</time></div>`).join('')||'<div class="empty">No activity yet.</div>'}</div></section>`;
case 'settings':return heading('Settings','Connection details and workspace security.',null)+`<div class="settings-grid"><section class="panel"><div class="panel-head"><h2>Verification API</h2>${icon('shield')}</div><div class="panel-body"><p class="setting-line">Use this endpoint when connecting the Syzoz client. Production requires HTTPS.</p><div class="codebox">${esc(new URL('verify.php',location.href).href)}</div><p class="hint">Protocol v1 · ECDSA P-256 / SHA-256<br>Offline verification window: 5 days<br>Physical device policy: required<br>The admin.me override remains local to the tool.</p></div></section><section class="panel"><div class="panel-head"><h2>Public verification key</h2><button class="textbutton" data-action="download-key">${icon('down')}Download PEM</button></div><div class="panel-body"><pre class="codebox">${esc(d.publicKey)}</pre><p class="hint">Safe to embed in the client. The private signing key is never exposed here.</p></div></section><section class="panel"><div class="panel-head"><h2>Administrator security</h2></div><div class="panel-body"><p class="setting-line">Signed in as <strong>${esc(d.email)}</strong>.<br>Sessions expire after 30 minutes of inactivity.</p><button class="btn" data-action="password">Change password</button>${d.demo?'<p class="hint">This local preview has a random administrator password. Set your own password during production setup.</p>':''}</div></section><section class="panel"><div class="panel-head"><h2>Workspace environment</h2></div><div class="panel-body"><p class="setting-line">${d.demo?'Local preview with sample data. Nothing has been deployed to your server.':'Production workspace. Licenses and audit records are stored on your server.'}</p><p class="hint">Upload the clean source package and run production setup before going live. Keep configuration, databases, and private keys outside the public document root.</p></div></section></div>`;
}}
function licensePanel(recent){return `<section class="panel"><div class="panel-head"><h2>${recent?'Recent licenses':'All licenses'} <span class="backlink">&nbsp; ${state.data.licenses.length}</span></h2>${recent?'<button class="textbutton" data-view="licenses">View all licenses '+icon('arrow')+'</button>':''}</div>${recent?'':filters('Search by account, email, or key…',true)}<div id="table-area">${licenseTable(recent)}</div></section>`;}
function filters(placeholder,statusFilter=false){return `<div class="table-toolbar"><div class="search">${icon('search')}<input id="search" aria-label="Search records" placeholder="${placeholder}" value="${esc(state.query)}"></div>${statusFilter?`<select id="status-filter" aria-label="Filter license status">${(state.view==='catalog'?['all','Active','Blocked']:['all','Active','Paused','Suspended','Blocked','Expired','Banned']).map(s=>`<option value="${s}" ${s===state.filter?'selected':''}>${s==='all'?'All statuses':s}</option>`).join('')}</select>`:''}</div>`;}
function genericPanel(title,placeholder){return `<section class="panel"><div class="panel-head"><h2>${title}</h2></div>${filters(placeholder)}<div id="table-area">${genericTable()}</div></section>`;}
function filtered(list){const q=state.query.toLowerCase();return list.filter(x=>[x.name,x.email,x.key_hint,x.device_id].some(v=>String(v||'').toLowerCase().includes(q)));}
function paginate(rows){state.page=Math.max(1,Math.min(state.page,Math.ceil(rows.length/10)||1));return rows.slice((state.page-1)*10,state.page*10);}
function foot(total){return `<div class="table-foot"><span>${total?'Showing '+((state.page-1)*10+1)+'–'+Math.min(state.page*10,total)+' of '+total+' records':'No matching records'}</span><div class="pagination"><button class="btn icon" data-action="prev" aria-label="Previous page" ${state.page<=1?'disabled':''}>${icon('left')}</button><span>${state.page} / ${Math.ceil(total/10)||1}</span><button class="btn icon" data-action="next" aria-label="Next page" ${state.page*10>=total?'disabled':''}>${icon('right')}</button></div></div>`;}
function licenseTable(recent=false){const all=recent?state.data.licenses.slice(0,5):filtered(state.data.licenses).filter(l=>state.filter==='all'||status(l)===state.filter);const rows=recent?all:paginate(all);return `<div class="table-scroll"><table><thead><tr><th>Account / license</th><th>Plan</th><th>Status</th><th>Expires</th><th>Projects extracted</th><th></th></tr></thead><tbody>${rows.map(l=>`<tr><td><div class="account-cell"><span class="initials">${esc(initials(l.name))}</span><div><strong>${esc(l.name)}</strong><small class="mono">${esc(l.key_hint)}</small></div></div></td><td>${planName(l.plan)}</td><td>${pill(status(l))}</td><td>${expiryLabel(l)}</td><td>${fmt(l.projects)}${l.plan===1 && l.project_limit!=null ? `<small>${fmt(l.projects_this_month)} / ${fmt(l.project_limit)} monthly starts</small>` : ''}</td><td><button class="btn small" data-action="edit-license" data-id="${l.id}" aria-label="Manage license for ${esc(l.name)}">Manage ${icon('right')}</button></td></tr>`).join('')}</tbody></table>${!rows.length?'<div class="empty">No licenses found. Generate a key to get started.</div>':''}</div>${recent?'':foot(all.length)}`;}
function genericTable(){const isUser=state.view==='users';const all=filtered(isUser?state.data.users:state.data.devices),rows=paginate(all);return `<div class="table-scroll"><table><thead><tr>${(isUser?['Account','Status','Licenses','Created','']:['Device / account','Environment','Status','Last seen','']).map(t=>`<th>${t}</th>`).join('')}</tr></thead><tbody>${rows.map(x=>isUser?`<tr><td><div class="account-cell"><span class="initials">${esc(initials(x.name))}</span><div><strong>${esc(x.name)}</strong><small>${esc(x.email)}</small></div></div></td><td>${pill(x.banned?'Banned':'Active')}</td><td>${x.license_count}</td><td>${date(x.created_at)}</td><td class="row-actions"><button class="btn small" data-action="account-email" data-id="${x.id}" ${x.license_count ? '' : 'disabled'}>Send license</button> <button class="btn small ${x.banned?'':'danger'}" data-action="ban-user" data-id="${x.id}">${x.banned?'Restore access':'Ban account'}</button> <button class="btn small danger" data-action="remove-user" data-id="${x.id}">Remove account</button></td></tr>`:`<tr><td><strong>${esc(x.name)}</strong><small class="mono" title="${esc(x.device_id)}">${esc(x.device_id.slice(0,22))}…</small></td><td>${['Unknown','Physical','Virtual','Sandbox','Cloud','VBS'][x.environment]}<small>${esc(x.key_hint)}</small></td><td>${pill(x.blocked?'Blocked':'Active')}</td><td>${date(x.last_seen)}<small>${new Date(x.last_seen).toISOString().slice(11,16)} UTC</small></td><td><button class="btn small ${x.blocked?'':'danger'}" data-action="block-device" data-id="${x.id}">${x.blocked?'Restore device':'Block device'}</button></td></tr>`).join('')}</tbody></table>${!rows.length?'<div class="empty">No matching records.</div>':''}</div>${foot(all.length)}`;}
function labelTableCells() {
    for (const table of document.querySelectorAll('.table-scroll table')) {
        const headings = Array.from(table.querySelectorAll('th'), cell => cell.textContent);
        for (const row of table.querySelectorAll('tbody tr')) {
            Array.from(row.cells).forEach((cell, index) => {
                if (index && headings[index]) cell.dataset.label = headings[index];
            });
        }
    }
}
function wireFilters(){if($('#search'))$('#search').oninput=e=>{state.query=e.target.value;state.page=1;renderTable()};if($('#status-filter'))$('#status-filter').onchange=e=>{state.filter=e.target.value;state.page=1;renderTable()};}
function renderTable(){if($('#table-area'))$('#table-area').innerHTML=state.view==='catalog'?catalogAccessTable():state.view==='licenses'?licenseTable():genericTable();labelTableCells();}
function dialog(title,subtitle,body){const m=$('#modal');m.innerHTML=`<div class="dialog-head"><div><h2 id="dialog-title">${title}</h2><p>${subtitle}</p></div><button class="btn icon" data-action="close" aria-label="Close dialog">${icon('close')}</button></div><div class="dialog-body">${body}</div>`;if(!m.open)m.showModal();}
const actions=(label='Save changes')=>`<div class="error" id="form-error" role="alert"></div><div class="dialog-actions"><button type="button" class="btn" data-action="close">Cancel</button><button type="submit" class="btn primary">${label}</button></div>`;
function submitForm(action,transform=x=>x){$('#action-form').onsubmit=async e=>{e.preventDefault();const f=e.currentTarget,b=f.querySelector('[type=submit]');b.disabled=true;try{const r=await api(action,transform(Object.fromEntries(new FormData(f))));$('#modal').close();if(r.key){if(action.startsWith('catalog_'))showCatalogKey(r);else showKey(r);}else toast(r.message);try{await refresh()}catch(x){toast('Saved. Dashboard refresh failed: '+x.message,true)}}catch(x){$('#form-error').textContent=x.message;b.disabled=false}};}
function newUser(){dialog('Add account','Create a customer account before assigning a license.',`<form id="action-form" class="formgrid"><label>Full name<input name="name" required maxlength="120" placeholder="Alex Morgan"></label><label>Email address<input name="email" type="email" required maxlength="200" placeholder="alex@studio.com"></label><label>Internal notes<textarea name="notes" maxlength="2000" placeholder="Optional account notes"></textarea></label>${actions('Create account')}</form>`);submitForm('create_user');}
function projectLimitField(value) {
    return `<label id="project-limit-field">Projects per UTC calendar month<input type="number" name="projectLimit" value="${value ?? ''}" min="0" max="1000000" step="1" required></label>`;
}
function wireProjectLimit() {
    const plan = document.querySelector('#action-form select[name="plan"]');
    const field = document.querySelector('#project-limit-field');
    const usage = document.querySelector('#modal .license-usage');
    function update() {
        const expiry = plan.form.elements.expiresAt;
        expiry.disabled = plan.value === '3';
        expiry.closest('label').hidden = expiry.disabled;
        const renew = document.querySelector('#modal [data-action="renew"]');
        if (renew) renew.hidden = expiry.disabled || renew.dataset.unlimited === 'true';
        field.hidden = plan.value !== '1';
        field.querySelector('input').disabled = field.hidden;
        if (usage) usage.hidden = field.hidden;
    }
    plan.addEventListener('change',update);
    update();
}
function newLicense(){if(!state.data.users.length){newUser();toast('Create your first account, then generate a license.');return}const expiry=new Date(),day=expiry.getUTCDate();expiry.setUTCDate(1);expiry.setUTCMonth(expiry.getUTCMonth()+1);expiry.setUTCDate(Math.min(day,new Date(Date.UTC(expiry.getUTCFullYear(),expiry.getUTCMonth()+1,0)).getUTCDate()));dialog('Generate a license','A unique key for the next project, and everything after.',`<form id="action-form" class="formgrid"><label>Account<select name="userId" required>${state.data.users.map(u=>`<option value="${u.id}">${esc(u.name)} — ${esc(u.email)}${u.banned?' (banned)':''}</option>`).join('')}</select></label><div class="formrow"><label>Subscription plan<select name="plan" id="new-plan"><option value="1">Monthly</option><option value="2">Yearly</option><option value="3">Unlimited</option></select></label><label>Expires on (end of day, UTC)<input type="date" name="expiresAt" id="new-expiry" value="${expiry.toISOString().slice(0,10)}" required></label></div>${projectLimitField(null)}<label>Device limit<input type="number" name="deviceLimit" min="1" max="100" value="1" required></label><label>Internal notes<textarea name="notes" maxlength="2000" placeholder="Optional license notes"></textarea></label>${actions('Generate key')}</form>`);$('#new-plan').onchange=e=>{const d=new Date(),day=d.getUTCDate();d.setUTCDate(1);d.setUTCMonth(d.getUTCMonth()+(e.target.value==='1'?1:12));const last=new Date(Date.UTC(d.getUTCFullYear(),d.getUTCMonth()+1,0)).getUTCDate();d.setUTCDate(Math.min(day,last));$('#new-expiry').value=d.toISOString().slice(0,10)};wireProjectLimit();submitForm('create_license',x=>({...x,projectLimit:+x.projectLimit,plan:+x.plan,deviceLimit:+x.deviceLimit}));}
function editLicense(id) {
 const l=state.data.licenses.find(x=>x.id===id);
 const monthlyUsage=l.plan===1 ? `<section class="license-usage">
   <div><strong>Monthly project usage</strong><small>Current UTC month</small></div>
   <div class="license-count">${fmt(l.projects_this_month)}${l.project_limit==null?'':` / ${fmt(l.project_limit)}`}</div>
   <button class="btn small" data-action="reset-usage" data-id="${id}">Reset usage</button>
 </section>` : '';
 dialog('Manage license',`${esc(l.name)} · ${esc(l.key_hint)}`,`
   ${monthlyUsage}
   <form id="action-form" class="formgrid license-editor">
     <input type="hidden" name="id" value="${id}">
     <div class="formrow"><label>Status<select name="status">${Object.entries({1:'Active',2:'Suspended',3:'Blocked',4:'Paused',5:'Expired'}).map(([v,t])=>`<option value="${v}" ${+v===l.status?'selected':''}>${t}</option>`).join('')}</select></label><label>Plan<select name="plan"><option value="1" ${l.plan===1?'selected':''}>Monthly</option><option value="2" ${l.plan===2?'selected':''}>Yearly</option><option value="3" ${l.plan===3?'selected':''}>Unlimited</option></select></label><label>Expires on (UTC)<input type="date" name="expiresAt" value="${l.expires_at?.slice(0,10)??''}" required></label>${projectLimitField(l.project_limit)}<label>Device limit (${l.device_count} in use)<input type="number" name="deviceLimit" min="1" max="100" value="${l.device_limit}" required></label></div><label>Internal notes<textarea name="notes" maxlength="2000">${esc(l.notes)}</textarea></label>
     <small class="license-timing">Changes apply at the next verification. Offline access can last up to five days.</small>
     ${actions()}
   </form>
   <details class="license-tools"><summary>More license actions and details</summary>
     <div class="license-buttons"><button class="btn small" data-action="renew" data-unlimited="${l.plan===3}" data-id="${id}">Extend subscription</button>
     <button class="btn small danger" data-action="rotate" data-id="${id}">Replace key</button>
     <button class="btn small danger" data-action="remove-license" data-id="${id}">Remove license</button></div>
     <p class="detail-id">License ID: ${id}<br>Reported unauthorized attempts: ${l.attempts}</p>
   </details>`);
 wireProjectLimit();
 submitForm('update_license',x=>({...x,projectLimit:+x.projectLimit,plan:+x.plan,status:+x.status,deviceLimit:+x.deviceLimit}));
}
function emailAccountLicense(id){
 const account=state.data.users.find(user=>user.id===id);
 const licenses=state.data.licenses.filter(license=>license.user_id===id);
 if(!licenses.length)return;
 const options=licenses.map(l=>`<option value="${esc(l.id)}">${esc(l.key_hint)} · ${planName(l.plan)} · ${esc(status(l))} · ${l.plan===3?expiryLabel(l):'expires '+expiryLabel(l)}</option>`).join('');
 dialog('Send license',`Recipient: ${esc(account.email)}`,
   `<form id="action-form" class="formgrid"><label>License<select name="id">${options}</select></label>
   <p id="email-contents" class="hint" role="status"></p>
   <label>Note to customer (optional)<textarea name="note" maxlength="2000" rows="3"></textarea></label>
   ${actions('Send license')}</form>`);
 const select=$('#action-form').elements.id;
 function describeEmail(){
   const license=licenses.find(l=>l.id===select.value);
   const ready=Boolean(Number(license.mail_ready));
   $('#email-contents').textContent=ready
     ? 'Includes the full activation key and plan details.'
     : 'This older key becomes available for resend after Syzoz verifies it online.';
 }
 select.onchange=describeEmail;
 describeEmail();
 submitForm('email_license');
}
function showKey(r){
 dialog('Your license key is ready','Copy the key or email it before closing this dialog.',`
   <div class="key-display" id="new-key">${esc(r.key)}</div>
   <p class="hint">Account email: ${esc(r.email)}</p>
   <div class="dialog-actions"><button class="btn" data-action="close">Done</button>
   <button class="btn" data-action="copy-key">${icon('copy')}Copy key</button>
   <button class="btn primary" id="email-license">Email license key</button></div>
   <p role="status" class="hint" id="mail-status"></p>`);
 const button=$('#email-license'), status=$('#mail-status');
 button.onclick=async ()=>{
   button.disabled=true;
   status.textContent='Sending…';
   try {
     const result=await api('email_license',{id:r.id,key:r.key});
     status.textContent=result.message;
   } catch(error) {
     status.textContent=error.message;
     button.disabled=false;
   }
 };
}
function confirmAction(title,description,action,body,label){dialog(title,description,`<form id="action-form">${actions(label)}</form>`);submitForm(action,()=>body);}
function download(name,content,type='text/plain'){const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([content],{type}));a.download=name;a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000);}
function exportData(){const users=state.view==='users';const rows=users?[['Name','Email','Status','Licenses'],...state.data.users.map(x=>[x.name,x.email,x.banned?'Banned':'Active',x.license_count])]:[['License ID','Account','Email','Key hint','Plan','Status','Expires UTC','Projects'],...state.data.licenses.map(x=>[x.id,x.name,x.email,x.key_hint,planName(x.plan),status(x),x.expires_at??'No expiration',x.projects])];download('syzoz-'+(users?'accounts':'licenses')+'.csv',rows.map(r=>r.map(v=>{let s=String(v);if(/^[=+@\-\t\r]/.test(s))s="'"+s;return '"'+s.replaceAll('"','""')+'"'}).join(',')).join('\r\n'),'text/csv');toast('Export downloaded. Full license keys are not included.');}
document.addEventListener('click',async e=>{const b=e.target.closest('button');if(!b)return;if(b.dataset.view){state.view=b.dataset.view;state.query='';state.filter='all';state.page=1;history.replaceState(null,'',location.pathname+location.search+(state.view==='catalog'?'#catalog':state.view==='sync'?'#sync':state.view==='games'?'#games':''));try{if(state.view==='catalog')await loadCatalogAccess();render()}catch(x){toast(x.message,true)}return}const a=b.dataset.action,id=b.dataset.id;try{switch(a){case 'demo':b.disabled=true;await api('demo_login',{});await refresh();break;case 'logout':await api('logout',{});state.data=null;await start();break;case 'menu':{const open=$('.sidebar').classList.toggle('open');$('.mobile-menu').setAttribute('aria-expanded',String(open));if(open)$('.mobile-close').focus();else $('.mobile-menu').focus();}break;case 'close':$('#modal').close();break;case 'account-email':emailAccountLicense(id);break;case 'new-user':newUser();break;case 'new-license':newLicense();break;case 'edit-license':editLicense(id);break;case 'prev':state.page--;renderTable();break;case 'next':state.page++;renderTable();break;case 'export':exportData();break;case 'copy-key':await navigator.clipboard.writeText($('#new-key').textContent);toast('License key copied.');break;case 'download-key':download('syzoz-verification-public.pem',state.data.publicKey);break;case 'remove-user': {
 const u=state.data.users.find(x=>x.id===id);
 dialog('Remove account?',`Permanently delete ${esc(u.name)} and all associated licenses, devices and usage records. Offline approvals can last up to five days.`,`<form id="action-form" class="formgrid"><label>Type ${esc(u.email)} to confirm<input name="confirmEmail" required autocomplete="off"></label>${actions('Remove account')}</form>`);
 submitForm('remove_user',x=>({...x,id})); break;
}case 'ban-user':{const u=state.data.users.find(x=>x.id===id);confirmAction(u.banned?'Restore this account?':'Ban this account?',u.banned?'Licenses will use their existing status and expiry.':'All licenses belonging to '+esc(u.name)+' will be denied at their next verification.','ban_user',{id,banned:u.banned?0:1},u.banned?'Restore access':'Ban account');break}case 'block-device':{const d=state.data.devices.find(x=>x.id===id);confirmAction(d.blocked?'Restore this device?':'Block this device?',d.blocked?'This device will use an available activation slot.':'The device will be denied at its next verification and its activation slot released.','block_device',{id,blocked:d.blocked?0:1},d.blocked?'Restore device':'Block device');break}case 'rotate':confirmAction('Replace this license key?','The old key will stop verifying online. Copy the replacement key and give it to your user.','rotate_key',{id},'Generate replacement');break;case 'remove-license':{
 const license=state.data.licenses.find(x=>x.id===id);
 confirmAction('Permanently remove this license?',esc(license.name)+' · '+esc(license.key_hint)+'. This deletes the key, its device registrations, and its usage records. Existing offline approvals can last up to five days.','remove_license',{id},'Remove license');
 break;
}case 'reset-usage':{
 const license=state.data.licenses.find(x=>x.id===id);
 confirmAction('Reset monthly usage?',esc(license.name)+' · '+esc(license.key_hint)+'. Set project starts for this UTC month to zero and restore the full monthly allowance.','reset_project_usage',{id},'Reset to zero');
 break;
}case 'renew':dialog('Extend subscription','Adds time after the current expiry, or from today if already expired.',`<form id="action-form" class="formgrid"><label>Extension<select name="months"><option value="1">1 month</option><option value="3">3 months</option><option value="6">6 months</option><option value="12">1 year</option><option value="24">2 years</option></select></label><p class="hint">This marks the license active. Account bans and device blocks stay in effect. The subscription plan is unchanged.</p>${actions('Extend subscription')}</form>`);submitForm('renew_license',x=>({id,months:+x.months}));break;case 'password':dialog('Change password','Use at least 14 characters. A password manager is recommended.',`<form id="action-form" class="formgrid"><label>Current password<input name="currentPassword" type="password" autocomplete="current-password" required maxlength="72"></label><label>New password<input name="newPassword" type="password" autocomplete="new-password" required minlength="14" maxlength="72"></label>${actions('Update password')}</form>`);submitForm('change_password');break;}}catch(x){toast(x.message,true);b.disabled=false}});
start();
