/* In-app store follows: server-backed, isolated per signed-in account. */
(()=>{
 const bellIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4M12 2V1"/></svg>';
 const trashIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M9 6V4h6v2M5 6l1 14h12l1-14M10 10v6M14 10v6"/></svg>';
 const readIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>';
 const unreadIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m4 7 8 6 8-6"/></svg>';
 const trigger=document.createElement('button');trigger.id='notifications-toggle';trigger.className='account-toggle notifications-toggle';trigger.type='button';trigger.setAttribute('aria-label','New game notifications');trigger.setAttribute('aria-haspopup','dialog');trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-controls','notifications-dialog');trigger.innerHTML=bellIcon+'<span class="notifications-badge" hidden></span>';
 document.querySelector('.header-actions').insertBefore(trigger,document.querySelector('.account-wrap'));
 const dialog=document.createElement('dialog');dialog.id='notifications-dialog';dialog.className='notifications-dialog';dialog.setAttribute('aria-labelledby','notifications-title');
 dialog.innerHTML=`<div class="notifications-heading"><div><small>YOUR FOLLOWED STORES</small><h2 id="notifications-title">New games</h2></div></div><p class="notifications-description">New additions from the developers you follow.</p><div class="notifications-tabs" role="group" aria-label="Notification view"><button type="button" class="button active" data-notice-tab="all" aria-pressed="true">All</button><button type="button" class="button" data-notice-tab="unread" aria-pressed="false">Unread <span data-unread-count>0</span></button><button type="button" class="button" data-notice-tab="stores" aria-pressed="false">Following <span data-store-count>0</span></button></div><div class="notifications-tools"><span data-notice-status role="status">Checking your stores…</span><div class="notifications-tool-actions"><button type="button" data-read-all>${readIcon}<span>Mark all read</span></button><button type="button" data-clear-read title="Remove read notifications; unread items stay">${trashIcon}<span>Clear read</span><span data-read-count class="notice-count">0</span></button></div></div><p class="notifications-error" role="alert" hidden></p><div class="notifications-content"></div><div class="notifications-footer"><span>Saved to your account</span><button type="button" data-notice-refresh>Refresh</button></div>`;
 document.body.append(dialog);
 const content=dialog.querySelector('.notifications-content'),errorBox=dialog.querySelector('.notifications-error'),badge=trigger.querySelector('.notifications-badge');
 let data=null,tab='all',items=[],next=null,pending=false,mutating=false,opened=false,timer=0,requestId=0,navigationId=0,readFailure='';
 const storeKey=(platform,name)=>JSON.stringify([platform,name]);
 const followed=(platform,name)=>data?.stores.find(s=>storeKey(s.platform,s.developer)===storeKey(platform,name));
 const platformLabel=p=>p==='windows'?'Steam':'Google Play';
 function picture(icon,title){let url='';try{const parsed=new URL(icon);if(parsed.protocol==='https:')url=parsed.href;}catch{}return `<span class="notice-art" aria-hidden="true"><span>${esc((title||'?').trim().slice(0,1).toUpperCase())}</span>${url?`<img ${iconAttributes({icon:url},false,'table')} alt="" loading="lazy" referrerpolicy="no-referrer">`:''}</span>`;}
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
  const readCount=data.read_count??items.filter(n=>n.read_at).length;
  dialog.querySelector('[data-read-count]').textContent=num(readCount);
  dialog.querySelector('[data-clear-read]').disabled=!readCount||mutating;
  dialog.querySelector('.notifications-tools').hidden=tab==='stores';
  for(const button of content.querySelectorAll('[data-read-notice],[data-dismiss-notice]'))button.disabled=mutating;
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
   content.innerHTML=items.length?items.map(n=>`<article class="notice-item${n.read_at?'':' is-unread'}"><button type="button" class="notice-game" data-open-notice="${n.id}">${picture(n.icon,n.title)}<span><small class="notice-kicker">${platformLabel(n.platform)} · New in catalog</small><strong>${esc(n.title)}</strong><span class="notice-developer">${esc(n.developer)}</span><time datetime="${new Date(n.found_at*1000).toISOString()}">Found ${esc(dateLabel(n.found_at))}</time></span></button><div class="notice-actions"><button type="button" class="notice-read" data-read-notice="${n.id}" title="Mark ${n.read_at?'unread':'read'}" aria-label="Mark ${esc(n.title)} ${n.read_at?'unread':'read'}" ${mutating?'disabled':''}>${n.read_at?unreadIcon:readIcon}</button>${n.read_at?`<button type="button" class="notice-dismiss" data-dismiss-notice="${n.id}" title="Remove read notification" aria-label="Remove read notification for ${esc(n.title)}" ${mutating?'disabled':''}>${trashIcon}</button>`:''}</div></article>`).join('')+(next?'<button type="button" class="button notice-more" data-notice-more>Load more</button>':''):`<div class="notifications-empty">${bellIcon}<h3>${tab==='unread'?'You’re all caught up':data.stores.length?'Watching your stores':'Your next discovery starts here'}</h3><p>${data.stores.length?'New games added after you follow a store will appear here. Existing games and metadata updates won’t send alerts.':'Open a developer’s page and turn on notifications to follow their new games.'}</p></div>`;
  }
  // Shared image fallback handles CDN failures before removing exhausted artwork.
 }
 async function load(append=false){
  if(pending||mutating)return;pending=true;const token=++requestId,selected=tab;showError(readFailure);
  try{const result=await request(null,{filter:selected==='unread'?'unread':'all',...(append&&next?{before:next}:{})});if(token!==requestId)return;data=result;items=append?[...items,...result.items]:result.items;next=result.next_before;sync();if(dialog.open)render();}
  catch(e){if(token===requestId){if(dialog.open)showError(e.message);trigger.title=e.message;}}
  finally{if(token===requestId)pending=false;}
 }
 async function change(input){
  if(mutating)return false;mutating=true;requestId++;pending=false;sync();showError(readFailure);
  try{data=await request(input,{filter:tab==='unread'?'unread':'all'});items=data.items;next=data.next_before;if(input.action==='read'||input.action==='read_all'){readFailure='';showError('');}return true;}
  catch(e){showError(e.message);throw e;}
  finally{mutating=false;sync();if(dialog.open)render();}
 }
 function focusAfterRemoval(index){
  if(!dialog.open)return;
  const target=items[Math.min(index,items.length-1)];
  const button=target?content.querySelector(`[data-open-notice="${target.id}"]`):dialog.querySelector('[data-notice-tab="all"]');
  button?.focus({preventScroll:true});
 }
 function closeForNavigation(){closeDropdown();}
 function closeDropdown(restoreFocus=false){
  if(!dialog.open)return;opened=false;dialog.close();trigger.setAttribute('aria-expanded','false');
  if(restoreFocus)trigger.focus({preventScroll:true});
 }
 trigger.onclick=()=>{if(dialog.open){closeDropdown(true);return;}navigationId++;document.getElementById('account-menu')?.classList.add('hidden');document.getElementById('account-toggle')?.setAttribute('aria-expanded','false');document.getElementById('cart-dialog')?.close();dialog.show();trigger.setAttribute('aria-expanded','true');opened=true;render();load();};
 dialog.addEventListener('close',()=>{if(dialog.open)return;navigationId++;trigger.setAttribute('aria-expanded','false');opened=false;});
 // Like the account menu, this is a nonmodal header dropdown: outside
 // interactions dismiss it without consuming the user's click or moving focus.
 function outside(e){if(dialog.open&&!dialog.contains(e.target)&&!trigger.contains(e.target))closeForNavigation();}
 document.addEventListener('pointerdown',outside,true);
 document.addEventListener('click',outside,true);
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&dialog.open){e.preventDefault();e.stopPropagation();closeDropdown(true);}},true);
 dialog.addEventListener('click',async e=>{
  const button=e.target.closest('button');if(!button)return;
  try{
   if(button.hasAttribute('data-notice-tab')){if(mutating)return;tab=button.dataset.noticeTab;requestId++;pending=false;items=[];next=null;render();load();return;}
   if(button.hasAttribute('data-notice-refresh')){load();return;}
   if(button.hasAttribute('data-notice-more')){button.disabled=true;await load(true);button.disabled=false;return;}
   if(button.hasAttribute('data-read-all')){await change({action:'read_all',id:data.latest_id});return;}
   if(button.hasAttribute('data-clear-read')){if(mutating||!data?.latest_id)return;if(await change({action:'clear_read',id:data.latest_id}))focusAfterRemoval(0);return;}
   if(button.dataset.unfollow){await change({action:'unfollow',id:Number(button.dataset.unfollow)});return;}
   if(button.dataset.openStore){const s=data.stores.find(s=>s.id===Number(button.dataset.openStore));if(s){closeForNavigation();await window.developerStore.openStore({package:s.seed,platform:s.platform,developer:s.developer});}return;}
   const id=Number(button.dataset.openNotice||button.dataset.readNotice||button.dataset.dismissNotice),item=items.find(n=>n.id===id);if(!item)return;
   if(button.dataset.dismissNotice){if(!mutating&&item.read_at){const index=items.indexOf(item);if(await change({action:'dismiss',id}))focusAfterRemoval(index);}return;}
   if(button.dataset.readNotice){if(!mutating)await change({action:'read',id,read:!item.read_at});return;}
   // Opening a game must not depend on saving its read state. A notification
   // may refer to a game outside the currently loaded catalog/developer page.
   if(!mutating&&!item.read_at)void change({action:'read',id,read:true}).catch(e=>{
    readFailure='Could not mark the notification read: '+e.message;showError(readFailure);trigger.title=readFailure;
   });
   const game={package:item.package,title:item.title,platform:item.platform,icon:item.icon,developer:item.developer};
   closeForNavigation();await showDetail(item.package,false,{game});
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
