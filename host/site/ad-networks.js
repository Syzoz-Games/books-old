'use strict';
const adNetworkRequests=new Map(),adNetworkPending=new Map();
const AD_NETWORK_CACHE_LIMIT=32;
const AD_NETWORK_SITES={"admob": "https://admob.google.com/home/", "unityads": "https://unity.com/products/unity-ads", "applovin": "https://www.applovin.com/", "ironsource": "https://www.is.com/", "fan": "https://www.facebook.com/audiencenetwork/", "mintegral": "https://www.mintegral.com/", "vungle": "https://www.liftoff.ai/monetize/", "pangleglobal": "https://www.pangleglobal.com/", "startio": "https://www.start.io/", "yandex": "https://yandex.com/adv/", "tappx": "https://www.tappx.com/", "wortise": "https://wortise.com/", "gameadzone": "https://gameadzone.com/", "greedygame": "https://greedygame.com/"};
const AD_NETWORK_CATALOG=[['admob','AdMob'],['unityads','Unity Ads'],['applovin','AppLovin'],['ironsource','ironSource'],['fan','Meta Audience Network'],['mintegral','Mintegral'],['vungle','Vungle'],['pangleglobal','Pangle'],['startio','Start.io'],['yandex','Yandex'],['tappx','Tappx'],['wortise','Wortise'],['gameadzone','GameAdZone'],['greedygame','GreedyGame']];
function adNetworkCards(data){
 const found=new Map((Array.isArray(data.networks)?data.networks:[]).map(n=>[n.key,n]));
 return AD_NETWORK_CATALOG.map(([key,name])=>({key,name,direct:0,reseller:0,...found.get(key),state:found.has(key)?'declared':data.status==='ok'?'absent':'unknown'})).sort((a,b)=>Number(b.state==='declared')-Number(a.state==='declared'));
}
function adNetworksMarkup(d){
 if(d.platform==='windows'||String(d.package).startsWith('steam:'))return '';
 return `<section class="ad-networks-panel" data-ad-package="${esc(d.package)}" aria-label="Ad networks"><div class="ad-networks-head"><div class="ad-networks-heading"><span class="ad-networks-symbol" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M4 10v5l10 3V7L4 10Z"/><path d="m14 7 5-3v17l-5-3M6 16l1 5h3l-1-4M2 11v3M22 9v6"/></svg></span><div><h3>Ad Networks</h3><p>Declared sellers · developer’s app-ads.txt</p></div></div><span class="ad-networks-status" role="status">Checking networks…</span></div><div class="ad-networks-content" aria-live="polite"><div class="ad-networks-skeleton" aria-hidden="true">${'<span></span>'.repeat(6)}</div></div><div class="ad-networks-footer" style="display:none"></div></section>`;
}
function loadAdNetworks(packageName){
 const now=Date.now();
 for(const [key,entry] of adNetworkRequests)if(entry.expires<=now)adNetworkRequests.delete(key);
 const saved=adNetworkRequests.get(packageName);
 if(saved){adNetworkRequests.delete(packageName);adNetworkRequests.set(packageName,saved);return saved.promise;}
 if(adNetworkPending.has(packageName))return adNetworkPending.get(packageName).promise;
 const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),40000);
 const entry={expires:0,promise:null};
 entry.promise=fetch('ad-networks.php?'+new URLSearchParams({package:packageName}),{signal:controller.signal,credentials:'same-origin'}).then(async r=>{
  const data=await r.json();if(!r.ok)throw new Error(r.status===401?'Sign in again to check ad networks.':data.error||'Check temporarily unavailable.');
  entry.expires=Date.now()+(data.status==='ok'?300000:data.status==='pending'?5000:30000);
  adNetworkRequests.set(packageName,entry);
  while(adNetworkRequests.size>AD_NETWORK_CACHE_LIMIT)adNetworkRequests.delete(adNetworkRequests.keys().next().value);
  return data;
 }).finally(()=>{clearTimeout(timer);if(adNetworkPending.get(packageName)===entry)adNetworkPending.delete(packageName);});
 // Keep only unresolved requests here: cache eviction must not abort shared loads.
 adNetworkPending.set(packageName,entry);return entry.promise;
}
function mountAdNetworks(root){
 if(!root||root.dataset.mounted)return;root.dataset.mounted='1';
 const status=root.querySelector('.ad-networks-status'),content=root.querySelector('.ad-networks-content'),footer=root.querySelector('.ad-networks-footer');
 const render=data=>{
  if(!root.isConnected)return;
  const networks=Array.isArray(data.networks)?data.networks:[];
  root.dataset.state=data.status;status.textContent=data.status==='ok'?(networks.length?`${networks.length} network${networks.length===1?'':'s'} declared`:'No supported declarations'):data.status==='pending'?'Check in progress':data.status==='unknown'?'Check unavailable':'No declaration available';
  content.replaceChildren();
  {
   const grid=document.createElement('div');grid.className='ad-networks-grid';grid.tabIndex=0;grid.setAttribute('role','region');grid.setAttribute('aria-label','All ad networks. Scroll horizontally to view more.');
   for(const n of adNetworkCards(data)){
    const card=document.createElement('a');card.className='ad-network-card';card.href=AD_NETWORK_SITES[n.key];card.target='_blank';card.rel='noopener noreferrer';card.title='Open '+n.name+' website in a new tab';card.dataset.state=n.state;
    const heading=document.createElement('div');heading.className='ad-network-name';
    if(/^[a-z0-9]+$/.test(n.key)){const img=document.createElement('img');img.src='ad-network-icons/'+n.key+'.webp';img.alt='';img.width=30;img.height=30;img.onerror=()=>{const mark=document.createElement('span');mark.className='ad-network-monogram';mark.textContent=n.key==='ironsource'?'is':String(n.name).slice(0,2);mark.setAttribute('aria-hidden','true');img.replaceWith(mark);};heading.append(img);}
    const title=document.createElement('strong');title.textContent=n.name;heading.append(title);const arrow=document.createElement('span');arrow.className='ad-network-link-arrow';arrow.textContent='↗';arrow.setAttribute('aria-hidden','true');heading.append(arrow);
    const declared=document.createElement('span');declared.className='ad-network-declared';declared.textContent=n.state==='declared'?'Declared':n.state==='absent'?'Not declared':data.status==='pending'?'Checking…':'Unknown';
    const counts=document.createElement('div');counts.className='ad-network-counts';
    for(const [key,label] of [['direct','direct'],['reseller','reseller']])if(n[key]>0){const badge=document.createElement('span');badge.textContent=`${n[key]} ${label} ID${n[key]===1?'':'s'}`;counts.append(badge);}
    if(!counts.childElementCount){const badge=document.createElement('span');badge.textContent=n.state==='absent'?'No matching IDs':'Not verified';counts.append(badge);}
    card.append(heading,declared,counts);grid.append(card);
   }content.append(grid);
   const scrollbar=document.createElement('input');scrollbar.type='range';scrollbar.min='0';scrollbar.max='1000';scrollbar.value='0';scrollbar.className='ad-networks-scroll';scrollbar.setAttribute('aria-label','Scroll ad networks');
   scrollbar.oninput=()=>{grid.scrollLeft=(grid.scrollWidth-grid.clientWidth)*Number(scrollbar.value)/1000;};
   grid.onscroll=()=>{const max=grid.scrollWidth-grid.clientWidth;scrollbar.value=max>0?String(Math.round(grid.scrollLeft/max*1000)):'0';};content.append(scrollbar);
  }
  footer.replaceChildren();
  if(data.source_url){try{const url=new URL(data.source_url);if(['https:','http:'].includes(url.protocol)){const link=document.createElement('a');link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';link.textContent='View app-ads.txt ↗';footer.append(link);}}catch{}}
  if(['unknown','pending'].includes(data.status)){const button=document.createElement('button');button.className='button small';button.textContent='Retry check';button.onclick=()=>{root.dataset.mounted='';adNetworkRequests.delete(root.dataset.adPackage);mountAdNetworks(root);};footer.append(button);}
  footer.style.display=footer.childElementCount?'':'none';
 };
 render({status:'pending',networks:[]});
 status.textContent='Checking networks…';
 loadAdNetworks(root.dataset.adPackage).then(render).catch(e=>render({status:'unknown',message:e.name==='AbortError'?'The check timed out. Try again shortly.':e.message,networks:[]}));
}

// One observer handles visibility; no per-frame JS or persistent polling.
const popupGlassObserver=new IntersectionObserver(entries=>{
 for(const entry of entries){
  if(!entry.target.isConnected){popupGlassObserver.unobserve(entry.target);continue;}
  entry.target.querySelector(':scope > .glass-motion')?.classList.toggle('is-visible',entry.isIntersecting);
 }
},{threshold:.05});
function mountPopupGlass(pane){
 for(const panel of pane.querySelectorAll('.game-stats,.revenue-demo-chart,.ad-networks-panel')){
  if(panel.querySelector(':scope > .glass-motion'))continue;
  const light=document.createElement('i');light.className='glass-motion';light.setAttribute('aria-hidden','true');panel.append(light);popupGlassObserver.observe(panel);
 }
}
function pausePopupGlass(){document.documentElement.classList.toggle('glass-motion-paused',document.hidden);}
document.addEventListener('visibilitychange',pausePopupGlass);pausePopupGlass();
