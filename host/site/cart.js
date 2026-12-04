/* A server-backed saved-for-later collection, scoped to the signed-in license. */
(()=>{
 const icon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3h2l2.4 12.2a2 2 0 0 0 2 1.6H18a2 2 0 0 0 2-1.6L21 7H6"/><circle cx="10" cy="21" r="1"/><circle cx="18" cy="21" r="1"/></svg>';
 const removeIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/></svg>';
 const refreshIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 0 0-14-5L3 9M3 4v5h5M4 13a8 8 0 0 0 14 5l3-3M16 15h5v5"/></svg>';
 const openIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>';
 const platformIcons={android:'<svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><path d="m7 3 1.5 2.4a9 9 0 0 1 7 0L17 3l1 .6-1.4 2.3A7.3 7.3 0 0 1 20 12H4a7.3 7.3 0 0 1 3.4-6.1L6 3.6zM4 13h16v5a2 2 0 0 1-2 2h-1v2h-2v-2H9v2H7v-2H6a2 2 0 0 1-2-2z"/><circle cx="8.5" cy="9" r="1" fill="var(--panel)"/><circle cx="15.5" cy="9" r="1" fill="var(--panel)"/></svg>',steam:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8M12 17v4"/></svg>'};
 const trigger=document.createElement('button');trigger.id='cart-toggle';trigger.className='account-toggle cart-toggle';trigger.type='button';trigger.setAttribute('aria-haspopup','dialog');trigger.setAttribute('aria-controls','cart-dialog');trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-label','Saved games cart');trigger.title='Saved games';trigger.innerHTML=icon+'<span class="cart-badge" hidden></span>';
 const header=document.querySelector('.header-actions');header.insertBefore(trigger,document.getElementById('notifications-toggle')||header.firstChild);
 const box=document.createElement('dialog');box.id='cart-dialog';box.className='cart-dialog';box.setAttribute('aria-labelledby','cart-title');
 box.innerHTML=`<div class="cart-heading"><div><small>YOUR COLLECTION</small><h2 id="cart-title">Saved games <span data-cart-count>0</span></h2></div></div><p class="cart-description">Keep games here and return to them anytime.</p><input class="cart-search" type="search" aria-label="Search saved games" placeholder="Search by game, developer or ID…"><p class="cart-error" role="alert" hidden></p><div class="cart-content" aria-busy="true"></div><div class="cart-footer"><span role="status" data-cart-status>Loading your collection…</span><button type="button" data-cart-refresh>${refreshIcon}<span>Refresh</span></button></div>`;
 document.body.append(box);
 const list=box.querySelector('.cart-content'),search=box.querySelector('.cart-search'),error=box.querySelector('.cart-error'),status=box.querySelector('[data-cart-status]'),badge=trigger.querySelector('.cart-badge'),detail=document.getElementById('detail');
 let data=null,busy=false,sequence=0,loading=false,returnFocus=trigger;
 let channel;try{channel=new BroadcastChannel('syzoz-cart');channel.onmessage=()=>load();}catch{}
 function current(){return window.developerStore?.currentGame();}
 function message(text){error.textContent=text||'';error.hidden=!text;}
 function updateButton(){
  const button=document.querySelector('.cart-action');if(!button)return;
  const game=current(),saved=!!data?.items.some(x=>x.package===game?.package);
  const label=busy?'Saving…':saved?'Remove from cart':'Add to cart';button.disabled=busy||!game?.package;button.setAttribute('aria-pressed',String(saved));button.setAttribute('aria-label',label);button.title=saved?'Remove this game from your cart':'Save this game for later';
  button.classList.toggle('is-saved',saved);const text=button.querySelector('span');if(text&&text.textContent!==label)text.textContent=label;
 }
 function sync(){
  const count=data?.count||0;badge.textContent=count>99?'99+':String(count);badge.hidden=!count;
  trigger.setAttribute('aria-label',`Saved games cart${data?', '+count+' games':''}`);box.querySelector('[data-cart-count]').textContent=String(count);updateButton();
 }
 function picture(game){let url='';try{const u=new URL(game.icon);if(u.protocol==='https:')url=u.href;}catch{}return `<span class="cart-art"><span>${esc((game.title||'?').trim().slice(0,1))}</span>${url?`<img src="${esc(url)}" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">`:''}</span>`;}
 function render(){
  list.setAttribute('aria-busy',String(loading||busy));
  if(!data){list.innerHTML=`<div class="cart-empty">${icon}<h3>${error.hidden?'Loading your games…':'Could not load your cart'}</h3><p>${error.hidden?'Your saved collection will appear here.':'Use Refresh to try again.'}</p></div>`;return;}
  const query=search.value.trim().toLocaleLowerCase(),items=data.items.filter(g=>[g.title,g.developer,g.package].join(' ').toLocaleLowerCase().includes(query));
  list.innerHTML=items.length?items.map(g=>`<article class="cart-item"><button type="button" class="cart-game" data-cart-open="${esc(g.package)}" aria-label="Open ${esc(g.title)}" title="Open ${esc(g.title)}">${picture(g)}<span class="cart-game-copy"><small class="cart-platform ${g.platform==='windows'?'is-steam':'is-android'}">${g.platform==='windows'?platformIcons.steam:platformIcons.android}<span>${g.platform==='windows'?'Steam':'Android'}</span></small><strong>${esc(g.title)}</strong><span class="cart-developer">${esc(g.developer||'Unknown developer')}</span><code title="${esc(g.package)}">${esc(g.package)}</code></span><span class="cart-open-icon">${openIcon}</span></button><button type="button" class="cart-remove" data-cart-remove="${esc(g.package)}" aria-label="Remove ${esc(g.title)} from cart" title="Remove from saved games" ${busy?'disabled':''}>${removeIcon}</button></article>`).join(''):`<div class="cart-empty">${icon}<h3>${query?'No matching saved games':'Your cart is empty'}</h3><p>${query?'Try a different name or package ID.':'Open a game and select Add to cart to keep it here for later.'}</p></div>`;
  for(const img of list.querySelectorAll('img'))img.addEventListener('error',()=>img.remove(),{once:true});
 }
 async function request(input){
  const response=await fetch('cart.php',input?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(input)}:{cache:'no-store'});
  if(response.status===401)throw Error('Your session expired. Reload to sign in.');
  const result=await response.json();if(!response.ok)throw Error(result.error||'Could not update your cart.');return result;
 }
 async function load(){
  if(busy||loading)return;loading=true;const id=++sequence;
  try{const result=await request();if(id!==sequence)return;data=result;message('');status.textContent='Saved to your license · Available on your devices';sync();}
  catch(e){if(id===sequence){message(e.message);status.textContent='Could not refresh';}}
  finally{if(id===sequence){loading=false;if(box.open)render();}}
 }
 async function change(action,packageId){
  if(busy)return;busy=true;sequence++;loading=false;message('');sync();if(box.open)render();
  const dockStatus=document.querySelector('.game-action-dock [role=status]');
  try{data=await request({action,package:packageId});status.textContent=action==='add'?'Game saved to your license':'Game removed from your cart';if(dockStatus)dockStatus.textContent=status.textContent;channel?.postMessage('changed');}
  catch(e){message(e.message);if(dockStatus)dockStatus.textContent=e.message;open(document.querySelector('.cart-action')||trigger,false);}
  finally{busy=false;sync();if(box.open)render();}
 }
 function close(restoreFocus=false){
  if(!box.open)return;box.close();trigger.setAttribute('aria-expanded','false');
  if(restoreFocus)(returnFocus?.isConnected?returnFocus:trigger).focus({preventScroll:true});
 }
 function open(origin=trigger,refresh=true){
  returnFocus=origin;document.getElementById('account-menu')?.classList.add('hidden');document.getElementById('account-toggle')?.setAttribute('aria-expanded','false');
  document.getElementById('notifications-dialog')?.close();
  if(!box.open)box.show();trigger.setAttribute('aria-expanded','true');render();if(refresh)load();
 }
 trigger.onclick=()=>box.open?close(true):open();search.oninput=render;
 document.querySelector('.cart-action').onclick=()=>{const game=current();if(!game?.package)return;change(data?.items.some(x=>x.package===game.package)?'remove':'add',game.package);};
 // Close without moving focus away from the outside control being activated.
 const outside=e=>{if(box.open&&!box.contains(e.target)&&!trigger.contains(e.target))close();};
 document.addEventListener('pointerdown',outside,true);document.addEventListener('click',outside,true);
 document.addEventListener('keydown',e=>{if(box.open&&e.key==='Escape'){e.preventDefault();e.stopPropagation();close(true);}},true);
 box.addEventListener('click',async e=>{
  const button=e.target.closest('button');if(!button)return;
  if(button.hasAttribute('data-cart-refresh'))load();
  else if(button.dataset.cartRemove)await change('remove',button.dataset.cartRemove);
  else if(button.dataset.cartOpen){close();try{await showDetail(button.dataset.cartOpen,false,{game:data.items.find(g=>g.package===button.dataset.cartOpen)});}catch(e){message('Could not open this game: '+e.message);open(trigger,false);}}
 });
 box.addEventListener('close',()=>{if(!box.open)trigger.setAttribute('aria-expanded','false');});
 detail.addEventListener('popup-state-change',updateButton);detail.addEventListener('close',updateButton);
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)load();});window.addEventListener('focus',()=>load());
 updateButton();load();
})();
