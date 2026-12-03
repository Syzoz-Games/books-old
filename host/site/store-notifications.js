/* In-app store follows: server-backed, isolated per signed-in account. */
(()=>{
 const bellIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4M12 2V1"/></svg>';
 const trigger=document.createElement('button');trigger.id='notifications-toggle';trigger.className='account-toggle notifications-toggle';trigger.type='button';trigger.setAttribute('aria-label','New game notifications');trigger.setAttribute('aria-haspopup','dialog');trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-controls','notifications-dialog');trigger.innerHTML=bellIcon+'<span class="notifications-badge" hidden></span>';
 document.querySelector('.header-actions').insertBefore(trigger,document.querySelector('.account-wrap'));
 const dialog=document.createElement('dialog');dialog.id='notifications-dialog';dialog.className='notifications-dialog';dialog.setAttribute('aria-labelledby','notifications-title');
 dialog.innerHTML=`<div class="notifications-heading"><div><small>YOUR FOLLOWED STORES</small><h2 id="notifications-title">New games</h2></div><button class="settings-close" type="button" data-notice-close aria-label="Close notifications"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button></div><p class="notifications-description">New additions from the developers you follow.</p><div class="notifications-tabs" role="group" aria-label="Notification view"><button type="button" class="button active" data-notice-tab="all" aria-pressed="true">All</button><button type="button" class="button" data-notice-tab="unread" aria-pressed="false">Unread <span data-unread-count>0</span></button><button type="button" class="button" data-notice-tab="stores" aria-pressed="false">Following <span data-store-count>0</span></button></div><div class="notifications-tools"><span data-notice-status role="status">Checking your stores…</span><button type="button" data-read-all>Mark all read</button></div><p class="notifications-error" role="alert" hidden></p><div class="notifications-content"></div><div class="notifications-footer"><span>Saved to your account</span><button type="button" data-notice-refresh>Refresh</button></div>`;
 document.body.append(dialog);
 const content=dialog.querySelector('.notifications-content'),errorBox=dialog.querySelector('.notifications-error'),badge=trigger.querySelector('.notifications-badge');
 let data=null,tab='all',items=[],next=null,pending=false,mutating=false,opened=false,timer=0,requestId=0,navigationId=0;
 const storeKey=(platform,name)=>JSON.stringify([platform,name]);
 const followed=(platform,name)=>data?.stores.find(s=>storeKey(s.platform,s.developer)===storeKey(platform,name));
 const platformLabel=p=>p==='windows'?'Steam':'Google Play';
 function picture(icon,title){let url='';try{const parsed=new URL(icon);if(parsed.protocol==='https:')url=parsed.href;}catch{}return `<span class="notice-art" aria-hidden="true"><span>${esc((title||'?').trim().slice(0,1).toUpperCase())}</span>${url?`<img src="${esc(url)}" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">`:''}</span>`;}
 function dateLabel(ts){return new Date(ts*1000).toLocaleString(undefined,{month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'});}
 function showError(message){errorBox.textContent=message||'';errorBox.hidden=!message;}
 async function request(input=null,params={}){
  const response=await fetch('notifications.php?'+new URLSearchParams(params),input?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(input)}:{cache:'no-store'});
  if(response.status===401)throw Error('Your session expired. Reload to sign in.');
  const result=await response.json();if(!response.ok)throw Error(result.error||'Could not load notifications.');return result;
 }
 function sync(){
  if(!data)return;const count=data.unread;badge.hidden=!count;badge.textContent=count>99?'99+':String(count);
  trigger.setAttribute('aria-label',count?`New game notifications, ${count} unread`:'New game notifications');trigger.title=count?`${count} unread new games`:'New game notifications';
  dialog.querySelector('[data-unread-count]').textContent=num(count);dialog.querySelector('[data-store-count]').textContent=num(data.stores.length);
  dialog.querySelector('[data-read-all]').disabled=!count||mutating;
  dialog.querySelector('[data-notice-status]').textContent=data.checked_at?'Checked '+dateLabel(data.checked_at):'Ready for new games';
  for(const button of document.querySelectorAll('[data-store-follow]'))updateFollowButton(button);
 }
 function updateFollowButton(button){
  const active=followed(button.dataset.platform,button.dataset.developer);button.disabled=!data||mutating;
  button.setAttribute('aria-pressed',String(!!active));button.innerHTML=bellIcon+`<span>${!data?'Loading notifications…':active?'Notifications on':'Notify me'}</span>`;
  button.title=active?'Turn off new-game notifications for this store':'Notify me when new games from this store appear in the catalog';
 }
 function render(){
  for(const button of dialog.querySelectorAll('[data-notice-tab]')){const active=button.dataset.noticeTab===tab;button.classList.toggle('active',active);button.setAttribute('aria-pressed',String(active));}
  if(!data){content.innerHTML='<div class="notifications-empty">'+bellIcon+'<h3>Your game inbox</h3><p>Loading your followed stores…</p></div>';return;}
  if(tab==='stores'){
   content.innerHTML=data.stores.length?data.stores.map(s=>`<div class="notice-store"><button type="button" class="notice-store-open" data-open-store="${s.id}">${picture(null,s.developer)}<span><strong>${esc(s.developer)}</strong><small>${platformLabel(s.platform)} · Following since ${esc(new Date(s.followed_at*1000).toLocaleDateString())}</small></span></button><button type="button" class="button notice-unfollow" data-unfollow="${s.id}" aria-label="Unfollow ${esc(s.developer)}">Following ✓</button></div>`).join(''):`<div class="notifications-empty">${bellIcon}<h3>Follow your favorite stores</h3><p>Open a developer’s page and select <strong>Notify me</strong>. New games will appear here when they reach the catalog.</p></div>`;
  }else{
   content.innerHTML=items.length?items.map(n=>`<article class="notice-item${n.read_at?'':' is-unread'}"><button type="button" class="notice-game" data-open-notice="${n.id}">${picture(n.icon,n.title)}<span><small class="notice-kicker">${platformLabel(n.platform)} · New in catalog</small><strong>${esc(n.title)}</strong><span class="notice-developer">${esc(n.developer)}</span><time datetime="${new Date(n.found_at*1000).toISOString()}">Found ${esc(dateLabel(n.found_at))}</time></span></button><button type="button" class="notice-read" data-read-notice="${n.id}" title="Mark ${n.read_at?'unread':'read'}" aria-label="Mark ${esc(n.title)} ${n.read_at?'unread':'read'}"><span></span></button></article>`).join('')+(next?'<button type="button" class="button notice-more" data-notice-more>Load more</button>':''):`<div class="notifications-empty">${bellIcon}<h3>${tab==='unread'?'You’re all caught up':data.stores.length?'Watching your stores':'Your next discovery starts here'}</h3><p>${data.stores.length?'New games added after you follow a store will appear here. Existing games and metadata updates won’t send alerts.':'Open a developer’s page and turn on notifications to follow their new games.'}</p></div>`;
  }
  for(const img of content.querySelectorAll('img'))img.addEventListener('error',()=>img.remove(),{once:true});
 }
 async function load(append=false){
  if(pending||mutating)return;pending=true;const token=++requestId,selected=tab;showError('');
  try{const result=await request(null,{filter:selected==='unread'?'unread':'all',...(append&&next?{before:next}:{})});if(token!==requestId)return;data=result;items=append?[...items,...result.items]:result.items;next=result.next_before;sync();if(dialog.open)render();}
  catch(e){if(token===requestId){if(dialog.open)showError(e.message);trigger.title=e.message;}}
  finally{if(token===requestId)pending=false;}
 }
 async function change(input){
  if(mutating)return false;mutating=true;requestId++;pending=false;sync();showError('');
  try{data=await request(input,{filter:tab==='unread'?'unread':'all'});items=data.items;next=data.next_before;return true;}
  catch(e){showError(e.message);throw e;}
  finally{mutating=false;sync();if(dialog.open)render();}
 }
 function closeForNavigation(){opened=false;dialog.close();}
 trigger.onclick=()=>{if(dialog.open){dialog.close();return;}navigationId++;document.getElementById('account-menu')?.classList.add('hidden');document.getElementById('account-toggle')?.setAttribute('aria-expanded','false');dialog.showModal();trigger.setAttribute('aria-expanded','true');opened=true;render();load();};
 dialog.addEventListener('close',()=>{navigationId++;trigger.setAttribute('aria-expanded','false');if(opened)trigger.focus({preventScroll:true});opened=false;});
 dialog.addEventListener('click',async e=>{
  const button=e.target.closest('button');if(!button){if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)dialog.close();}return;}
  try{
   if(button.hasAttribute('data-notice-close')){dialog.close();return;}
   if(button.hasAttribute('data-notice-tab')){if(mutating)return;tab=button.dataset.noticeTab;requestId++;pending=false;items=[];next=null;render();load();return;}
   if(button.hasAttribute('data-notice-refresh')){load();return;}
   if(button.hasAttribute('data-notice-more')){button.disabled=true;await load(true);button.disabled=false;return;}
   if(button.hasAttribute('data-read-all')){await change({action:'read_all',id:data.latest_id});return;}
   if(button.dataset.unfollow){await change({action:'unfollow',id:Number(button.dataset.unfollow)});return;}
   if(button.dataset.openStore){const s=data.stores.find(s=>s.id===Number(button.dataset.openStore));if(s){closeForNavigation();await window.developerStore.openStore({package:s.seed,platform:s.platform,developer:s.developer});}return;}
   const id=Number(button.dataset.openNotice||button.dataset.readNotice),item=items.find(n=>n.id===id);if(!item)return;
   if(mutating)return;
   if(button.dataset.readNotice){await change({action:'read',id,read:!item.read_at});return;}
   const navigation=++navigationId;
   if(!await change({action:'read',id,read:true})||!dialog.open||navigation!==navigationId)return;
   closeForNavigation();await showDetail(item.package);
  }catch(e){showError(e.message);}
 });
 window.storeNotifications={mount(container,game,developer){
  let button=container.querySelector('[data-store-follow]');if(!button){button=document.createElement('button');button.type='button';button.className='button store-follow';button.dataset.storeFollow='';container.append(button);}
  button.dataset.platform=developer?.platform||game.platform;button.dataset.developer=developer?.name||game.developer;button.dataset.package=game.package;updateFollowButton(button);
  button.onclick=async()=>{if(mutating||!data)return;const active=followed(button.dataset.platform,button.dataset.developer),status=container.querySelector('.store-follow-status')||document.createElement('span');status.className='store-follow-status';status.setAttribute('role','status');container.append(status);status.textContent='';try{await change(active?{action:'unfollow',id:active.id}:{action:'follow',package:button.dataset.package});status.textContent=active?'Notifications off':'You’ll see new games in your inbox';}catch(e){status.textContent=e.message;}};
 }};
 let pageActive=true;
 function schedule(){
  clearTimeout(timer);timer=0;
  if(!pageActive||document.hidden)return;
  timer=setTimeout(async()=>{timer=0;if(pageActive&&!document.hidden)await load();schedule();},60000);
 }
 document.addEventListener('visibilitychange',()=>{if(pageActive&&!document.hidden)load();schedule();});
 window.addEventListener('pagehide',()=>{pageActive=false;schedule();});
 window.addEventListener('pageshow',()=>{if(pageActive)return;pageActive=true;if(!document.hidden)load();schedule();});
 if(!document.hidden)load();schedule();
})();
