function initialCatalogView(){try{return localStorage.getItem('catalog-view')==='table'?'table':'grid'}catch{return 'grid'}}
let catalogFormatCache=null;
function catalogFormats(){return catalogFormatCache??=( {number:new Intl.NumberFormat(),compact:new Intl.NumberFormat(undefined,{notation:'compact',maximumFractionDigits:2}),date:new Intl.DateTimeFormat(undefined,{year:'numeric',month:'short',day:'numeric'})} );}
// Recreate formatters after browser locale/time-zone changes while the page was away.
window.addEventListener('languagechange',()=>{catalogFormatCache=null});
window.addEventListener('focus',()=>{catalogFormatCache=null});
const $=id=>(id==='detail-body'&&window.popupActivePane)||document.getElementById(id),num=n=>catalogFormats().number.format(Number(n||0));let games=[],page=1,pages=1,busy=false,generation=0,detailGeneration=0,view=initialCatalogView(),searchTimer,csrf=document.querySelector('meta[name="catalog-csrf"]')?.content||'';
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const safeUrl=s=>{try{const u=new URL(s);return u.protocol==='https:'?u.href:''}catch{return ''}};
const date=s=>{if(!s)return 'Not indexed';const d=new Date(s);return isNaN(d)?'Not provided':catalogFormats().date.format(d)};
// Elapsed time uses 24-hour days, 30-day months and 365-day years.
function createdAge(value,now=Date.now()){if(!value)return null;const timestamp=Date.parse(value);if(!Number.isFinite(timestamp))return null;const future=timestamp>now,days=Math.floor(Math.abs(now-timestamp)/86400000);const count=days>=365?Math.floor(days/365):days>=30?Math.floor(days/30):days;const unit=days>=365?'Y':days>=30?'M':'D';const word=unit==='Y'?'year':unit==='M'?'month':'day';return {short:(future?'In ':'')+(days===0?'<1':count)+unit,title:days===0?(future?'Created less than a day from now':'Created less than a day ago'):(future?'Created in ':'Created ')+count+' '+word+(count===1?'':'s')+(future?'':' ago')}}
const ageBadge=(value,label='Created')=>{const age=createdAge(value);if(age)age.title=age.title.replaceAll('Created',label);return age?`<em class="age-badge" title="${esc(age.title)}" aria-label="${esc(age.title)}">${esc(age.short)}</em>`:''};
function loadingDots(label='Loading'){return `<span class="loading-dots" role="status" aria-label="${esc(label)}"><i></i><i></i><i></i></span>`;}
const size=n=>n==null||!Number.isFinite(Number(n))||Number(n)<0?'—':Number(n)>=1073741824?`${(Number(n)/1073741824).toFixed(1)} GB`:`${(Number(n)/1048576).toFixed(1)} MB`;
const category=s=>s?s.replace(/^game_/,'').replaceAll('_',' '):'Game';
function categoryLabels(g){let tags=g.tags;if(typeof tags==='string'){try{tags=JSON.parse(tags)}catch{tags=null}}const labels=Array.isArray(tags)?[...new Set(tags.filter(v=>typeof v==='string'&&v.trim()).map(v=>v.trim()))]:[];return labels.length?labels:[category(g.category)];}
function categoryOptionMarkup(items){const groups=new Map();for(const item of items){const name=item.group||'';if(!groups.has(name))groups.set(name,[]);groups.get(name).push(item);}return Array.from(groups,([group,rows])=>{const options=rows.map(c=>`<option value="${esc(c.id)}">${esc(c.title)}</option>`).join('');return group?`<optgroup label="${esc(group)}">${options}</optgroup>`:options}).join('');}
function cardCategoryBadges(g){const labels=categoryLabels(g);return `<div class="card-icon-tags" title="${esc(labels.join(' · '))}">${labels.slice(0,2).map(label=>`<span class="card-icon-category">${esc(label)}</span>`).join('')}</div>`;}
function cardArtwork(game){return game.platform==='windows'?safeUrl(game.card_image)||safeUrl(game.artwork_fallback):safeUrl(game.icon);}
// Use responsive CDN display derivatives without changing saved or full-size URLs.
function catalogIconVariants(source,widths){
 try{
  const url=new URL(source);
  if(url.protocol!=='https:'||url.hostname!=='play-lh.googleusercontent.com'||url.search||url.hash)return '';
  // Preserve unknown provider options rather than changing their meaning.
  if(url.pathname.includes('=')&&!/=(?:[whs]\d+|rw|rj|c)(?:-(?:[whs]\d+|rw|rj|c))*$/.test(url.pathname))return '';
  const base=url.origin+url.pathname.replace(/=.*$/,'');
  return widths.map(width=>base+'=w'+width+'-rw '+width+'w').join(', ');
 }catch{return '';}
}
// APK image proxies can include their original Google artwork URL in /p/<base64>.
// Prefer that original source so an unresponsive proxy cannot hold the image pending.
function embeddedIconFallback(source){
 try{
  const proxy=new URL(source);
  if(proxy.protocol!=='https:'||proxy.hostname!=='image.winudf.com'||proxy.username||proxy.password||proxy.port)return '';
  const match=proxy.pathname.match(/^\/p\/([A-Za-z0-9_+\/-]{1,4096}={0,2})$/);
  if(!match)return '';
  const encoded=match[1].replace(/-/g,'+').replace(/_/g,'/');
  const original=new URL(atob(encoded.padEnd(Math.ceil(encoded.length/4)*4,'=')));
  if(original.protocol!=='https:'||original.hostname!=='play-lh.googleusercontent.com'||original.username||original.password||original.port)return '';
  return original.href;
 }catch{return '';}
}
function iconAttributes(game,card=false,display='original'){
 const saved=card?cardArtwork(game):safeUrl(game.icon),original=embeddedIconFallback(saved);
 const src=original||saved,fallback=safeUrl(game.artwork_fallback)||(original?saved:'');
 const thumbnail=game.platform!=='windows'&&(card||display==='table'||display==='popup');
 const variants=thumbnail?catalogIconVariants(src,display==='table'?[64,128]:[128,256,384,512]):'';
 const sizes=display==='table'?'48px':display==='popup'?'(max-width: 650px) 104px, 152px':'(max-width: 650px) calc((100vw - 66px) / 2), 220px';
 return 'data-lazy-src="'+esc(src)+'" decoding="async"'+
  (variants?' data-lazy-srcset="'+esc(variants)+'" data-lazy-sizes="'+esc(sizes)+'" data-icon-original="'+esc(src)+'"':'')+
  (fallback&&fallback!==src?' data-artwork-fallback="'+esc(fallback)+'"':'');
}
// The strip uses small derivatives; the viewer requests a large display derivative.
// Keep saved/export URLs untouched. Google unsized URLs can default to only 512px.
function screenshotViewerUrl(source){
 const url=safeUrl(source),variants=catalogIconVariants(url,[1920]);
 return variants?variants.split(' ')[0]:url;
}
function screenshotAttributes(source){
 const src=safeUrl(source),variants=catalogIconVariants(src,[540,1080,1620]);
 return 'data-lazy-src="'+esc(src)+'" decoding="async"'+
  (variants?' data-lazy-srcset="'+esc(variants)+'" data-lazy-sizes="(max-width: 650px) calc(100vw - 80px), 540px" data-icon-original="'+esc(src)+'"':'');
}
const art=(g,index)=>`<div class="art"><span>${esc((g.title||'?').slice(0,1).toUpperCase())}</span>${cardArtwork(g)?`<img loading="${index===0?'eager':'lazy'}"${index===0?' fetchpriority="high"':''} ${iconAttributes(g,true)} alt="">`:''}</div>`;
function catalogRetryPause(milliseconds,signal){
 return new Promise((resolve,reject)=>{
  const abort=()=>{clearTimeout(timer);signal?.removeEventListener('abort',abort);reject(new DOMException('Request cancelled','AbortError'));};
  const timer=setTimeout(()=>{signal?.removeEventListener('abort',abort);resolve();},milliseconds);
  if(signal?.aborted)abort();else signal?.addEventListener('abort',abort,{once:true});
 });
}
const backgroundCooldowns=new Map();let metricsResumeTimer=0;
function backgroundRequestLane(route,params={}){
 if(route==='card-metrics')return String(params.refresh)==='1'?'card-refresh':'card-read';
 if(route==='detail'&&String(params.preview)==='1')return String(params.refresh)==='1'?'preview-refresh':'preview-read';
 return '';
}
// Bound both connection and body reads, and forward caller cancellation without leaking listeners.
async function readCatalogResponse(url,init,timeoutMs){
 const controller=new AbortController(),signal=init.signal;let timedOut=false;
 const abort=()=>controller.abort(signal?.reason);
 if(signal?.aborted)abort();else signal?.addEventListener('abort',abort,{once:true});
 const timer=setTimeout(()=>{timedOut=true;controller.abort();},timeoutMs);
 try{
  const response=await fetch(url,{...init,signal:controller.signal});
  if(response.status===401){location.replace('login.php');throw Error('Sign-in required.');}
  let data;try{data=await response.json();}catch(error){if(controller.signal.aborted)throw error;throw Error('The server returned an unreadable response.');}
  return {response,data};
 }catch(error){if(timedOut)throw Error('The request took too long. Please try again.');throw error;}
 finally{clearTimeout(timer);signal?.removeEventListener('abort',abort);}
}
async function api(route,params={},method='GET',options={}){
 const lane=backgroundRequestLane(route,params),pausedUntil=backgroundCooldowns.get(lane)||0;
 if(lane&&Date.now()<pausedUntil){const error=new Error('Background updates are paused briefly.');error.status=429;error.retryAfter=Math.ceil((pausedUntil-Date.now())/1000);throw error;}
 const epoch=catalogCacheEpoch,q=new URLSearchParams({route,...params});
 const endpoint=['bootstrap','games','developer','similar-games','card-metrics','detail','versions','ratings','categories','generation'].includes(route)?'catalog-api.php?':'api.php?';
 for(let attempt=0;attempt<3;attempt++){
  const {response:r,data:d}=await readCatalogResponse(endpoint+q,{method,signal:options.signal,headers:method==='POST'?{'X-CSRF-Token':csrf}:{}},String(params.refresh)==='1'?65000:20000);
  // Only a coalesced catalog computation is retryable here; ordinary errors remain visible.
  if(r.status===503&&d.code==='catalog_preparing'&&method==='GET'&&attempt<2){
   await catalogRetryPause(1000,options.signal);
   if(epoch!==catalogCacheEpoch)throw new DOMException('Catalog changed','AbortError');
   continue;
  }
  if(!r.ok){
   const error=new Error(d.error||'Server request failed.');error.status=r.status;
   error.retryAfter=Math.max(1,Number(d.retry_after)||Number(r.headers.get('Retry-After'))||1);
   if(lane&&r.status===429)backgroundCooldowns.set(lane,Math.max(backgroundCooldowns.get(lane)||0,Date.now()+error.retryAfter*1000));
   throw error;
  }
  if(epoch!==catalogCacheEpoch)throw new DOMException('Catalog changed','AbortError');
  if(observeCatalogGeneration(d?.catalog_generation))throw new DOMException('Catalog changed','AbortError');
  if(catalogGenerationToken(d?.catalog_generation)!==null)generationCheckedAt=Date.now();
  return d;
 }
}

function cardFlags(g){return [['ADS',g.ads_supported,'ads-badge'],['IAP',g.iap,'iap-badge']].map(([label,value,style])=>`<span class="app-badge ${style} ${Number(value)===1?'badge-active':'badge-inactive'}" title="${label}: ${value==null?'not checked':Number(value)===1?'present':'not reported'}">${label}</span>`).join('');}
function installCountTitle(g){if(g.installs==null)return 'Install count not available';if(g.installs_estimated===true||Number(g.installs_estimated)===1)return 'Estimated owners: '+num(g.installs)+(g.installs_max==null?'':'–'+num(g.installs_max))+(g.installs_source?' · '+g.installs_source:'')+'; not measured downloads';return num(g.installs)+' installs';}
function compactCount(value){return catalogFormats().compact.format(Number(value));}
function gameReleaseAge(g){return g.status==='upcoming'?{tint:'age-upcoming',label:'Coming soon'}:cardReleaseAge(g.release_ts);}
function gameAvailability(g){return `<div class="game-availability"${g.platform==='windows'||(g.availability!==undefined?g.availability!=='removed':g.play_listing_status!=='not_found')?' hidden':''} title="Google Play returned not found for this listing in the US"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg><span>Removed</span></div>`;}
function cardReleaseAge(ts){if(!ts)return {label:'Unavailable',tint:'age-unknown'};const days=Math.floor((Date.now()/1000-Number(ts))/86400);if(!Number.isFinite(days))return {label:'Unavailable',tint:'age-unknown'};if(days<0)return {label:'In '+Math.abs(days)+' days',tint:'age-upcoming'};return {label:days<1?'Today':days===1?'1 day ago':days<30?days+' days ago':days<365?Math.floor(days/30)+'mo ago':Math.floor(days/365)+'y ago',tint:days<1?'age-today':days<30?'age-day':days<365?'age-month':'age-year'};}
const revenueCoin='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="6.2"/><path d="M12 8v8m-2-7h4m-4 6h4"/></svg>';
function cardUpdated(g){const valid=g.updated_date&&Number.isFinite(Date.parse(g.updated_date)),label='Updated',origin={steam_public_build:'Public build update',steam_public_branch:'Public branch update'}[g.updated_source];return `<div class="card-updated"><span>${label}</span>${valid?`<time datetime="${esc(g.updated_date)}" title="${esc(label+' '+date(g.updated_date)+(origin?' · '+origin+' · '+g.updated_date:''))}">${esc(date(g.updated_date))}</time>`:'<span class="update-unknown">—</span>'}</div>`;}
function cardInstallValue(g){return g.installs==null?'—':g.installs_estimated&&Number(g.installs)===0&&Number(g.installs_max)>0?'0–'+compactCount(g.installs_max):compactCount(g.installs);}
function catalogPosition(g,i,currentPage){const rank=Number(g.steam_rank);return Number.isInteger(rank)&&rank>0?rank:(currentPage-1)*100+i+1;}
function growthEvidence(g){
 if(g.growth_per_day==null||!Number.isFinite(Number(g.growth_per_day)))return '';
 const days=Number(g.growth_days),coverage=days<1?(days*24).toLocaleString(undefined,{maximumFractionDigits:1})+' hours':days.toLocaleString(undefined,{maximumFractionDigits:1})+(days===1?' day':' days');
 const at=new Date(Number(g.growth_checked_at)*1000),start=new Date(Number(g.growth_started_at)*1000),short=at.toLocaleDateString(undefined,{month:'short',day:'numeric'});
 const title='Estimated net installs per day. '+start.toLocaleString()+' → '+at.toLocaleString()+'. '+g.growth_window_days+'-day window; actual observed coverage shown.';
 return `<div class="growth-evidence" title="${esc(title)}"><strong>+${esc(compactCount(g.growth_per_day))}<small> / day</small></strong><span>${esc(coverage)} of data · <time datetime="${at.toISOString()}">${esc(short)}</time></span></div>`;
}
function cardTitleMarkup(g){const title=g.title||g.package;return `<div class="card-title" data-card-title-scroll tabindex="0" role="button" aria-label="${esc(title)}" aria-description="Scroll horizontally to read the full title. Press Enter to open the game." title="${esc(title)}">${esc(title)}</div>`;}
const cardTitleScrollTimes=new WeakMap();
function markCardTitleScroll(title){cardTitleScrollTimes.set(title,Date.now());title.classList.toggle('is-title-scrolled',Math.abs(title.scrollLeft)>1);}
function moveCardTitle(title,key){
 const max=Math.max(0,title.scrollWidth-title.clientWidth);if(max<=1)return false;
 const step=Math.max(32,title.clientWidth*.65),left=title.scrollLeft;
 const next=key==='Home'?0:key==='End'?max:key==='ArrowLeft'?left-step:key==='ArrowRight'?left+step:null;
 if(next===null)return false;
 title.scrollLeft=Math.max(0,Math.min(max,next));markCardTitleScroll(title);return true;
}
function cardTitleWheel(e){
 const title=e.target.closest?.('[data-card-title-scroll]');if(!title||e.ctrlKey||e.shiftKey||Math.abs(e.deltaX)>Math.abs(e.deltaY)||!e.deltaY)return;
 const max=Math.max(0,title.scrollWidth-title.clientWidth);if(max<=1)return;
 const step=e.deltaY*(e.deltaMode===1?16:e.deltaMode===2?title.clientWidth:1),left=title.scrollLeft,next=Math.max(0,Math.min(max,left+step));
 if(Math.abs(next-left)<.5)return; // At either end, let the page keep scrolling.
 e.preventDefault();title.scrollLeft=next;markCardTitleScroll(title);
}
function cardTitleKeydown(e){
 const title=e.target.closest?.('[data-card-title-scroll]');if(!title)return;
 if(moveCardTitle(title,e.key)){e.preventDefault();e.stopPropagation();return;}
 if(e.key==='Enter'||e.key===' '){e.preventDefault();e.stopPropagation();title.click();}
}
function cardTitleClickSuppressed(e){
 const title=e.target.closest?.('[data-card-title-scroll]'),at=title&&cardTitleScrollTimes.get(title);
 return !!title&&e.detail!==0&&at!==undefined&&Date.now()-at<300;
}
function gameCard(g,i,cardPage){cardPage=Number.isInteger(cardPage)?cardPage:page;const age=gameReleaseAge(g);return `<article class="card game-card ${g.platform==='windows'?'windows-card':'mobile-card'} ${age.tint==='age-today'?'released-today':''}" tabindex="0" data-package="${esc(g.package)}" aria-label="View ${esc(g.title)}"><div class="card-art-wrap" data-preview-package="${esc(g.package)}">${art(g,i)}${cardCategoryBadges(g)}${g.is_free===0||g.is_free==='0'?'<span class="card-paid-badge">PAID</span>':''}</div><div class="card-content">${cardTitleMarkup(g)}${publisherLink(g)}${growthEvidence(g)}<div class="card-data-region"><div class="card-metrics"><div title="${esc(installCountTitle(g))}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3v12m-4-4 4 4 4-4M5 16v5h14v-5"/></svg><strong>${esc(cardInstallValue(g))}</strong><small>installs</small></div><div class="card-rating">${marketRatingMarkup(g)}</div><div class="card-revenue" role="img" aria-label="Revenue: 0, placeholder" title="Revenue placeholder — not connected yet">${revenueCoin}<strong>0</strong></div></div><div class="card-foot"><div class="card-version-flags"><span title="${esc(g.version)}">${esc(g.version?(g.platform==='windows'?'':'v')+g.version:'—')}</span>${cardFlags(g)}${architectureTags(g)}</div><span class="card-size" title="Download size">${size(g.size)}</span></div>${cardUpdated(g)}${gameAvailability(g)}</div></div><div class="card-release ${age.tint}" title="${g.status==='upcoming'?'Coming soon':g.release_ts?(g.release_basis==='recorded'?'Earliest saved chart observation (release estimate) ':g.release_basis==='update'?'Update date used as release fallback ':Number(g.catalog_date)?'Catalog record created ':Number(g.first_build_date)?'Earliest listed build ':'Released ')+esc(new Date(g.release_ts*1000).toLocaleDateString()):'Original release date unavailable'}"><span>${age.tint==='age-upcoming'?'Upcoming':g.release_basis==='recorded'?'First recorded':g.release_basis==='update'?'Updated':Number(g.catalog_date)?'Catalog date':Number(g.first_build_date)?'First build':'Released'}</span><strong>${esc(age.label)}</strong></div></article>`;}
function publisherLink(g){if(!g.developer)return '<span class="developer">Unknown publisher</span>';return `<button type="button" class="developer publisher-link" data-developer-package="${esc(g.package)}" aria-haspopup="dialog" aria-controls="detail" title="View games by ${esc(g.developer)}">${esc(g.developer)}<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg></button>`;}
function architectureTags(g){let values=g.architectures;try{if(typeof values==='string')values=JSON.parse(values)}catch{values=[]}if(!Array.isArray(values))return '';return values.filter(a=>typeof a==='string'&&(g.platform==='windows'||['arm64-v8a','armeabi-v7a'].includes(a))).slice(0,3).map(a=>`<span class="arch-chip ${a==='arm64-v8a'?'arch-v8':a==='armeabi-v7a'?'arch-v7':'arch-tech'}" title="${esc(g.platform==='windows'?'Technology: '+a:a)}">${esc(a==='arm64-v8a'?'v8':a==='armeabi-v7a'?'v7':a.replace(/ Engine$/,''))}</span>`).join('');}
const copyIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="3"/><path d="M15 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h3"/></svg>';
function tableRow(g,i){const age=gameReleaseAge(g);return `<tr><td class="row-rank">${catalogPosition(g,i,page)}</td><td><div class="table-identity"><button class="table-icon-button" data-package="${esc(g.package)}" data-preview-package="${esc(g.package)}" aria-label="View ${esc(g.title)}">${safeUrl(g.icon)?`<img class="table-icon" loading="lazy" ${iconAttributes(g,false,'table')} alt="">`:'<span>?</span>'}</button><div class="table-names"><button class="table-title" data-package="${esc(g.package)}">${esc(g.title||g.package)}</button>${publisherLink(g)}${growthEvidence(g)}</div></div></td><td><div class="table-categories">${categoryLabels(g).slice(0,5).map(label=>`<span class="category">${esc(label)}</span>`).join('')}</div></td><td class="table-metrics" title="${esc(installCountTitle(g))}"><strong>${esc(cardInstallValue(g))}</strong><small>installs</small></td><td>${marketRatingMarkup(g)}</td><td>${gameAvailability(g)}<span class="table-age ${age.tint}" title="${g.release_ts?(g.release_basis==='recorded'?'Earliest saved chart observation (release estimate): ':g.release_basis==='update'?'Update date used as release fallback: ':Number(g.catalog_date)?'Catalog record created: ':Number(g.first_build_date)?'Earliest listed build: ':'')+esc(date(new Date(g.release_ts*1000).toISOString())):'Release date unavailable'}">${esc(age.label)}</span></td><td><div class="table-build"><strong>${esc(g.version||'—')}</strong>${architectureTags(g)}</div><div class="table-flags">${cardFlags(g)}</div></td><td class="table-size" title="Download size">${size(g.size)}</td><td><div class="table-row-actions">${g.platform!=='windows'?`<button class="table-download-button" type="button" data-download-package="${esc(g.package)}" aria-label="Download ${esc(g.title)}" aria-expanded="false" aria-haspopup="dialog" aria-controls="table-download-menu"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3v12m-4-4 4 4 4-4M5 16v5h14v-5"/></svg><span>Download</span><span aria-hidden="true">⌄</span></button>`:''}<button class="copy-package-button" data-copy-package="${esc(g.package)}" aria-label="Copy package ID for ${esc(g.title)}" title="Copy package ID">${copyIcon}<span>Copy ID</span></button></div></td></tr>`;}
function render(){const out=$('results');if(!games.length){out.innerHTML='<div class="empty">No results found.</div>' }else if(view==='grid'){out.innerHTML=games.map(gameCard).join('')}else{out.innerHTML=`<div class="table-wrap"><table class="catalog-table"><thead><tr><th>#</th><th>Game / publisher</th><th>Category</th><th>Installs</th><th>Rating</th><th>Released</th><th>Version</th><th>Size</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>${games.map(tableRow).join('')}</tbody></table></div>`}
document.querySelector('.pagination').classList.toggle('hidden',!games.length);$('page-note').classList.toggle('hidden',!games.length);$('page-number').value=page;$('page-number').max=pages;$('page-total').textContent='of '+num(pages);$('prev').disabled=page<=1;$('next').disabled=page>=pages;$('page-note').textContent=games.length?`Showing ${num((page-1)*100+1)}–${num((page-1)*100+games.length)}`:'';out.setAttribute('aria-busy','false');catalogNiches.apply(out,games,view);observeCardMetrics(out)}
// Saved data reads never queue behind external refreshes. At most two refreshes run per page.
const enrichmentQueue=[],enrichmentPending=new Map(),enrichmentGroups=new Set();let enrichmentActive=0;
function queueEnrichment(key,task,valid=()=>true,group=key,priority=0){
 if(enrichmentPending.has(key)){
  const queued=enrichmentQueue.find(work=>work.key===key);
  if(queued&&priority>queued.priority){queued.priority=priority;queued.task=task;queued.valid=valid;}
  return enrichmentPending.get(key);
 }
 const promise=new Promise((resolve,reject)=>{enrichmentQueue.push({key,task,valid,group,priority,resolve,reject});});
 enrichmentPending.set(key,promise);
 promise.finally(()=>{if(enrichmentPending.get(key)===promise)enrichmentPending.delete(key);}).catch(()=>{});
 pumpEnrichment();return promise;
}
function pumpEnrichment(){
 while(enrichmentActive<2&&enrichmentQueue.length){
  const index=enrichmentQueue.reduce((best,work,i)=>!enrichmentGroups.has(work.group)&&(best<0||work.priority>enrichmentQueue[best].priority)?i:best,-1);
  if(index<0)return;
  const [work]=enrichmentQueue.splice(index,1);
  if(!work.valid()){work.resolve(null);continue;}
  enrichmentActive++;enrichmentGroups.add(work.group);
  Promise.resolve().then(work.task).then(work.resolve,work.reject).finally(()=>{enrichmentActive--;enrichmentGroups.delete(work.group);pumpEnrichment();});
 }
}
const visibleMetrics=new Set(),checkedMetrics=new Map(),metricsTargets=new Map();
let metricsRunning=false;
const metricsObserver=new IntersectionObserver(entries=>{
 for(const {target,isIntersecting} of entries){
  if(isIntersecting&&target.isConnected)visibleMetrics.add(target);else visibleMetrics.delete(target);
 }
 updateCardMetrics();
});
function observeCardMetrics(out,items=games){
 for(const [node] of metricsTargets){
  if(!node.isConnected||out.contains(node)){metricsObserver.unobserve(node);metricsTargets.delete(node);visibleMetrics.delete(node);}
 }
 const nodes=out.querySelectorAll('.game-card,tbody tr');
 items.forEach((g,i)=>{
  const checked=checkedMetrics.get(g.package);
  if(g.platform==='mobile'&&(g.rating==null||g.release_ts==null)&&nodes[i]&&!(checked&&Date.now()-checked.time<300000)){
   nodes[i].dataset.metricsPackage=g.package;metricsTargets.set(nodes[i],{game:g,index:i});metricsObserver.observe(nodes[i]);
  }
 });
}
function paintCardMetrics(node,g,index,metrics){
 Object.assign(g,metrics);
 const grid=node.matches('.game-card');
 const template=document.createElement('template');
 template.innerHTML=grid?gameCard(g,index):'<table><tbody>'+tableRow(g,index)+'</tbody></table>';
 for(const selector of grid?['.card-rating','.game-availability','.card-release','.card-metrics > div:first-child']:['.market-rating','.game-availability','.table-age','.table-metrics']){
  const old=node.querySelector(selector),fresh=template.content.querySelector(selector);
  if(old&&fresh)old.replaceWith(fresh);
 }
 if(grid)node.classList.toggle('released-today',template.content.firstElementChild.classList.contains('released-today'));
}

function applyCardMetrics(row){
 checkedMetrics.set(row.package,{time:Date.now(),row});
 for(const [node,target] of metricsTargets){
  if(!node.isConnected){metricsObserver.unobserve(node);metricsTargets.delete(node);visibleMetrics.delete(node);continue;}
  if(target.game.package===row.package)paintCardMetrics(node,target.game,target.index,row);
 }
 while(checkedMetrics.size>500)checkedMetrics.delete(checkedMetrics.keys().next().value);
}
function resumeCardMetricsAfterLimit(){
 clearTimeout(metricsResumeTimer);
 metricsResumeTimer=setTimeout(()=>{metricsResumeTimer=0;updateCardMetrics();},Math.max(100,(backgroundCooldowns.get('card-read')||0)-Date.now()+50));
}
async function updateCardMetrics(){
 if(metricsRunning)return;metricsRunning=true;
 try{
  while(visibleMetrics.size){
   if(Date.now()<(backgroundCooldowns.get('card-read')||0)){resumeCardMetricsAfterLimit();break;}
   const todo=[],epoch=catalogCacheEpoch;
   for(const node of Array.from(visibleMetrics).slice(0,3)){
    visibleMetrics.delete(node);const target=metricsTargets.get(node);if(!node.isConnected||!target)continue;
    const pkg=target.game.package,saved=checkedMetrics.get(pkg);
    if(saved&&Date.now()-saved.time<300000)paintCardMetrics(node,target.game,target.index,saved.row);
    else if(!todo.includes(pkg))todo.push(pkg);
   }
   if(!todo.length)continue;
   try{
    const data=await api('card-metrics',{packages:todo.join(',')});
    if(epoch!==catalogCacheEpoch)continue;
    for(const row of data.items)applyCardMetrics(row);
    // Viewing cards reads saved metrics only; provider refresh belongs to explicit details or workers.
   }catch(error){
    if(error.status===429){
     for(const [node,target] of metricsTargets){if(!node.isConnected||!todo.includes(target.game.package))continue;const rect=node.getBoundingClientRect();if(rect.bottom>0&&rect.top<innerHeight)visibleMetrics.add(node);}
     resumeCardMetricsAfterLimit();break;
    }
    // Keep saved cards usable if enrichment is temporarily unavailable.
   }
  }
 }finally{metricsRunning=false;}
}
document.addEventListener('catalog-cache-reset',()=>{clearTimeout(metricsResumeTimer);metricsResumeTimer=0;metricsObserver.disconnect();visibleMetrics.clear();metricsTargets.clear();checkedMetrics.clear();for(const work of enrichmentQueue.splice(0))work.resolve(null);});
const catalogMemory=new Map(),catalogPending=new Map();let catalogController=null,activeCatalogKey='',catalogGeneration=null,catalogCacheEpoch=0,generationPending=null,generationCheckedAt=0;
const catalogGenerationStorageKey='syzoz-catalog-generation:v1';
function platformSelection(value){
 const legacy={android:'mobile',ios:'mobile',macos:'windows',linux:'windows',steam:'windows'};
 if(Object.hasOwn(legacy,value))return legacy[value];
 return Array.from($('platform').options).some(option=>option.value===value)?value:null;
}
function catalogParams(target){return {...($('platform').value==='mobile'&&window.catalogCountries?.value()?{countries:window.catalogCountries.value()}:{}),...($('availability').value!=='all'?{availability:$('availability').value}:{}),platform:$('platform').value,...($('platform').value==='windows'&&$('engine').value?{engine:$('engine').value}:{}),category:$('category').value,order:$('order').value,q:$('search').value.trim(),from:$('from').value,to:$('to').value,page:target};}
function catalogCacheKey(params,revision=catalogGeneration){return detailCacheScope+':'+catalogCacheEpoch+':'+new URLSearchParams(params);}
function rememberCatalogPlatform(platform){
 try{localStorage.setItem('catalog-platform',platform);}catch{}
 document.cookie='catalog-platform='+encodeURIComponent(platform)+'; Path=/chart/; Max-Age=31536000; SameSite=Lax; Secure';
}
function readInitialCatalog(params){
 const node=document.getElementById('catalog-initial-data');if(!node)return null;
 const text=node.textContent;node.remove();
 try{
  const saved=JSON.parse(text);
  if(!saved?.data||!Array.isArray(saved.data.games)||String(saved.data.user?.id)!==document.body.dataset.viewerId)return null;
  for(const key of ['availability','platform','category','order','q','from','to','page','engine'])if(String(saved.params?.[key]??'')!==String(params[key]??''))return null;
  if(catalogGenerationToken(saved.data.catalog_generation)===null)return null;
  if(observeCatalogGeneration(saved.data.catalog_generation))return null;
  generationCheckedAt=Date.now();return saved.data;
 }catch{return null;}
}
function catalogInitializationFailed(error){if(error.name==='AbortError')return;document.body.classList.remove('catalog-loading');$('count').textContent='Connection unavailable';$('results').innerHTML=`<div class="empty error-text">${esc(error.message)} · Refresh to retry.</div>`;}
function catalogGenerationToken(value){return typeof value==='number'&&Number.isSafeInteger(value)&&value>=0?String(value):typeof value==='string'&&/^[A-Za-z0-9._:-]{1,128}$/.test(value)?value:null;}
function observeCatalogGeneration(value,source='response'){
 const next=catalogGenerationToken(value);
 if(next===null||next===catalogGeneration)return false;
 // Database revisions describe ordinary row updates, not catalog replacement.
 // Keep the visible page and pending requests alive; versioned cache keys make
 // subsequent reads use current data. Late responses cannot move us backwards.
 if(source!=='reset'&&/^v2:[0-9]+$/.test(catalogGeneration??'')){
  if(!/^v2:[0-9]+$/.test(next))return false;
  if(BigInt(next.slice(3))<=BigInt(catalogGeneration.slice(3)))return false;
  catalogGeneration=next;
  detailMemory.clear();
  if(source!=='storage')try{localStorage.setItem(catalogGenerationStorageKey,next)}catch{}
  return false;
 }
 const first=catalogGeneration===null;let stored=null;try{stored=localStorage.getItem(catalogGenerationStorageKey)}catch{}
 catalogGeneration=next;
 if(!first||stored!==next||source!=='response')clearDetailCache();
 if(source!=='storage')try{localStorage.setItem(catalogGenerationStorageKey,next)}catch{}
 if(!first||source==='storage'||source==='reset'){
  generation++;detailGeneration++;busy=false;games=[];page=pages=1;
  if($('detail').open)$('detail').close();cleanupDetailCharts($('detail-body'));$('detail-body').replaceChildren();render();$('count').innerHTML=loadingDots('Refreshing catalog');
  queueMicrotask(()=>initialize().catch(catalogInitializationFailed));return true;
 }
 return false;
}
function ensureCatalogGeneration(){if(catalogGeneration!==null&&Date.now()-generationCheckedAt<5000)return Promise.resolve({catalog_generation:catalogGeneration});if(generationPending)return generationPending;const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),7000);const request=api('generation',{},'GET',{signal:controller.signal}).then(data=>{if(catalogGenerationToken(data?.catalog_generation)===null)throw new Error('Catalog cache verification is unavailable. Try again.');return data;}).finally(()=>{clearTimeout(timeout);if(generationPending===request)generationPending=null});generationPending=request;return request;}
window.catalogGenerationChanged=observeCatalogGeneration;
addEventListener('storage',event=>{if(event.key===catalogGenerationStorageKey&&event.newValue)observeCatalogGeneration(event.newValue,'storage')});
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&catalogGeneration!==null)ensureCatalogGeneration().catch(()=>{})});
function applyCatalog(d){games=d.games;for(const game of games)checkedMetrics.set(game.package,{time:Date.now(),row:{...game}});while(checkedMetrics.size>500)checkedMetrics.delete(checkedMetrics.keys().next().value);page=d.page;pages=d.pages;$('count').textContent=num(d.total)+(d.total===1?' game':' games');const note=$('collection-note');if(note){note.classList.toggle('hidden',!d.collection);note.textContent=d.collection?.ranked_by==='install_growth'?d.collection.label:d.collection?.label?(d.collection.pending?'Rankings have not been published yet':d.collection.label+' · '+new Date(d.collection.snapshot*1000).toLocaleDateString()):d.collection?.window_days?'By installs · Last '+d.collection.window_days+' days':'By installs';}render();}
async function cachedCatalog(params,force=false){
 const epoch=catalogCacheEpoch;let key=catalogCacheKey(params);
 if(catalogController&&activeCatalogKey!==key)catalogController.abort();
 if(force)catalogMemory.clear();
 const hit=catalogMemory.get(key);
 if(!force&&hit&&Date.now()-hit.saved<30000){
  return hit.data;
 }
 const existing=catalogPending.get(key);if(existing&&!existing.controller.signal.aborted)return existing.promise;
 const controller=new AbortController();catalogController=controller;activeCatalogKey=key;
 const pending=api('games',params,'GET',{signal:controller.signal}).then(data=>{
  if(epoch!==catalogCacheEpoch)throw new DOMException('Catalog changed','AbortError');
  // api() can advance the revision while reading this response. Cache against
  // that response's revision, never the revision captured before the request.
  const revision=catalogGenerationToken(data?.catalog_generation);
  if(revision!==null&&revision===catalogGeneration){
   catalogMemory.set(catalogCacheKey(params,revision),{saved:Date.now(),data});
   if(catalogMemory.size>10)catalogMemory.delete(catalogMemory.keys().next().value);
  }
  return data;
 }).finally(()=>{if(catalogPending.get(key)?.controller===controller)catalogPending.delete(key);if(catalogController===controller)catalogController=null});
 catalogPending.set(key,{promise:pending,controller});return pending;
}
async function load(target=1,force=false){clearTimeout(searchTimer);searchTimer=null;const token=++generation;busy=true;document.body.classList.add('catalog-loading');$('count').innerHTML=loadingDots($('search').value.trim()?'Searching the catalog':'Loading games');$('results').setAttribute('aria-busy','true');try{const d=await cachedCatalog(catalogParams(target),force);if(token!==generation)return;applyCatalog(d)}catch(e){if(token!==generation||e.name==='AbortError')return;$('results').innerHTML=`<div class="empty error-text">${esc(e.message)}</div>`;$('count').textContent='Unable to load games'}finally{if(token===generation){busy=false;document.body.classList.remove('catalog-loading');$('results').setAttribute('aria-busy','false')}}}
// Paging keeps the current result set attached until the replacement is ready.
// load() owns loading state and shared request cancellation/cache behavior.
function navigateCatalogPage(target){
 if(busy)return;
 const requested=Number(target);
 target=Math.max(1,Math.min(pages,Number.isFinite(requested)?Math.trunc(requested):1));
 clearTimeout(searchTimer);
 window.scrollTo({top:0,left:0,behavior:'instant'});
 return load(target);
}
let detailCacheScope='',detailRefreshController=null;const detailMemory=new Map(),DETAIL_TTL=5*60*1000,detailPending=new Map();
function clearDetailCache(){detailRefreshController?.abort();detailRefreshController=null;generationCheckedAt=0;catalogCacheEpoch++;catalogController?.abort();catalogController=null;catalogPending.clear();catalogMemory.clear();detailMemory.clear();detailPending.clear();generationPending=null;try{for(const key of Object.keys(sessionStorage))if(key.startsWith('syzoz-detail:')||key.startsWith('syzoz-catalog:')||key.startsWith('syzoz-ratings:'))sessionStorage.removeItem(key)}catch{}document.dispatchEvent(new Event('catalog-cache-reset'));}
function detailCatalogRevision(pkg){const g=games.find(x=>x.package===pkg);return g?JSON.stringify([g.icon,g.version,g.size,g.updated_date,g.rating,g.rating_count,g.rating_checked_at,g.release_ts,g.release_basis,g.first_build_date,g.catalog_date,g.installs,g.installs_max,g.installs_checked_at,g.is_free,g.iap,g.architectures,g.tags]):'';}
function withKnownCardMetrics(data){
 const row=checkedMetrics.get(data.package)?.row||games.find(g=>g.package===data.package);
 if(!row)return data;
 const out={...data};
 if(!Object.hasOwn(out,'release_ts')&&row.release_ts!=null){out.release_ts=row.release_ts;out.release_basis=row.release_basis;out.first_build_date=row.first_build_date;out.catalog_date=row.catalog_date;}
 if(!Object.hasOwn(out,'rating')&&row.rating!=null)for(const key of ['rating','rating_source','rating_scope','rating_count'])if(!Object.hasOwn(out,key)&&row[key]!=null)out[key]=row[key];
 if(!Object.hasOwn(out,'installs')&&row.installs!=null)out.installs=row.installs;
 return out;
}
function syncDetailCatalogRow(data){
 // Details may refresh a provider on demand. Keep the existing page consistent
 // without reloading its result set, changing its order, or importing provider blobs.
 const keys=['title','developer','icon','card_image','artwork_fallback','version','size','updated_date','rating','rating_source','rating_scope','rating_count','rating_checked_at','release_ts','release_basis','first_build_date','catalog_date','installs','installs_max','installs_source','installs_estimated','installs_checked_at','is_free','iap','ads_supported','architectures','tags','category','status','availability'];
 const patch={};for(const key of keys)if(Object.hasOwn(data,key)&&data[key]!=null)patch[key]=data[key];
 // A verified zero-review observation intentionally clears an old score.
 if((data.rating_count===0||data.rating_count==='0')&&Object.hasOwn(data,'rating')&&data.rating===null)for(const key of ['rating','rating_source','rating_scope'])if(Object.hasOwn(data,key))patch[key]=data[key];
 const index=games.findIndex(game=>game.package===data.package),game=games[index];
 let changed=false;if(game)for(const [key,value] of Object.entries(patch))if(JSON.stringify(game[key])!==JSON.stringify(value)){game[key]=value;changed=true;}
 for(const entry of catalogMemory.values())for(const row of entry.data?.games||[])if(row.package===data.package)Object.assign(row,patch);
 const known=checkedMetrics.get(data.package)?.row||game;
 if(known)checkedMetrics.set(data.package,{time:Date.now(),row:{...known,...patch}});
 if(!changed)return;
 const out=$('results');
 for(const node of out.querySelectorAll('.game-card,tbody tr')){
  if((node.dataset.package||node.querySelector('.table-title')?.dataset.package)!==data.package)continue;
  const grid=node.matches('.game-card'),template=document.createElement('template');
  template.innerHTML=grid?gameCard(game,index):'<table><tbody>'+tableRow(game,index)+'</tbody></table>';
  const replacement=template.content.querySelector(grid?'.game-card':'tr');
  // A detail refresh can repaint this card behind an open modal. Preserve its
  // decoded artwork: lazy loading correctly pauses new background requests.
  const imageSelector=grid?'.art img':'.table-icon';
  const saved=node.querySelector(imageSelector),fresh=replacement.querySelector(imageSelector);
  if(saved&&fresh&&saved.complete&&saved.naturalWidth>0&&
     (saved.dataset.lazySrc||saved.getAttribute('src'))===(fresh.dataset.lazySrc||fresh.getAttribute('src'))&&
     (saved.dataset.lazySrcset||saved.getAttribute('srcset')||'')===(fresh.dataset.lazySrcset||fresh.getAttribute('srcset')||'')){
   saved.alt=fresh.alt;fresh.replaceWith(saved);
  }
  node.replaceWith(replacement);
 }
 observeCardMetrics(out);
}
function saveGameDetailCache(key,revision,data){
 const responseGeneration=catalogGenerationToken(data?.catalog_generation);
 if(responseGeneration!==null){if(responseGeneration!==catalogGeneration)return;key='syzoz-detail:v8:'+detailCacheScope+':'+responseGeneration+':'+data.package;}
 const incomplete=!!(data.play_error||data.apk_error||data.version_history_error||data._refresh_parts?.length);
 const item={saved:Date.now(),revision,data,ttl:incomplete?60000:DETAIL_TTL};detailMemory.set(key,item);
 while(detailMemory.size>20)detailMemory.delete(detailMemory.keys().next().value);
 try{sessionStorage.setItem(key,JSON.stringify(item));const keys=Object.keys(sessionStorage).filter(k=>k.startsWith('syzoz-detail:'));while(keys.length>20)sessionStorage.removeItem(keys.shift());}catch{}
}
async function cachedGameDetails(pkg,force=false,onRefresh=null,preview=false,onRefreshError=null,options={}){
 const epoch=catalogCacheEpoch,revision=detailCatalogRevision(pkg),key='syzoz-detail:v8:'+detailCacheScope+':'+catalogGeneration+':'+pkg;
 let entry=detailMemory.get(key);if(!force&&!entry)try{entry=JSON.parse(sessionStorage.getItem(key)||'null');}catch{}
 let data;
 if(!force&&entry&&entry.revision===revision&&Date.now()-entry.saved<(entry.ttl||DETAIL_TTL)){
  await ensureCatalogGeneration();
  if(epoch!==catalogCacheEpoch)throw new DOMException('Catalog changed','AbortError');
  if(key!=='syzoz-detail:v8:'+detailCacheScope+':'+catalogGeneration+':'+pkg)return cachedGameDetails(pkg,force,onRefresh,preview,onRefreshError,options);
  detailMemory.set(key,entry);data=withKnownCardMetrics(entry.data);if(!preview)syncDetailCatalogRow(data);
 }
 else{
  let pending=detailPending.get(key);
  if(!pending){pending=api('detail',{package:pkg,...(preview?{preview:1}:{})}).then(value=>{if(epoch!==catalogCacheEpoch)throw new DOMException('Catalog changed','AbortError');value=withKnownCardMetrics(value);if(!preview)syncDetailCatalogRow(value);saveGameDetailCache(key,detailCatalogRevision(pkg),value);return value;}).finally(()=>{if(detailPending.get(key)===pending)detailPending.delete(key);});pending.preview=preview;detailPending.set(key,pending);}
  try{data=await pending;}catch(error){
   // A click may have joined an in-flight hover preview. Retry that denied preview as an interactive read once.
   if(!preview&&pending.preview&&error.status===429){if(detailPending.get(key)===pending)detailPending.delete(key);return cachedGameDetails(pkg,force,onRefresh,false,onRefreshError,options);}
   throw error;
  }
 }
 if(data._refresh_parts?.length&&!options.signal?.aborted){
  const refreshStarted=Date.now(),refreshKey='detail:'+epoch+':'+pkg+(options.refreshKey===undefined?'':':view:'+options.refreshKey),refreshValid=()=>epoch===catalogCacheEpoch&&!options.signal?.aborted;
  const refresh=(attempt=0)=>queueEnrichment(refreshKey,()=>api('detail',{package:pkg,refresh:1,...(preview?{preview:1}:{})},'GET',{signal:options.signal}),refreshValid,'package:'+epoch+':'+pkg,preview?1:2)
  .then(fresh=>{
   if(!fresh||!refreshValid())return;
   fresh=withKnownCardMetrics(fresh);if(!preview)syncDetailCatalogRow(fresh);saveGameDetailCache(key,detailCatalogRevision(pkg),fresh);onRefresh?.(fresh);
   // Another browser may own the server lock. Retry only that condition, with a bound.
   if(fresh._refresh_after){if(attempt<3)setTimeout(()=>{if(refreshValid())refresh(attempt+1);},[1000,3000,8000][attempt]);else onRefreshError?.(new Error('Details are still being refreshed. Please retry.'));}
  }).catch(error=>{
   if(!refreshValid()||error.name==='AbortError')return;
   const delay=error.status===429?Math.max(1000,Number(error.retryAfter||1)*1000):1500;
   if(!preview&&attempt===0&&Date.now()-refreshStarted+delay<60000){setTimeout(()=>{if(refreshValid())refresh(attempt+1);},delay);return;}
   onRefreshError?.(error);
  });
  refresh();
 }
 return data;
}
function detailIdentity(d,model){
 const id=model.copyId,store=model.isSteam?'Steam':'Google Play';
 const url=model.isSteam?(/^[1-9]\d*$/.test(id)?'https://store.steampowered.com/app/'+id+'/':''):(id?'https://play.google.com/store/apps/details?id='+encodeURIComponent(id):'');
 const apk=model.apk;
 return `<div class="game-identity">
   ${safeUrl(d.icon)?`<div class="app-icon-wrap"><img class="game-icon" ${iconAttributes(d,false,'popup')} alt="">${typeof apk.is_free==='boolean'?`<span class="price-badge ${apk.is_free?'is-free':'is-paid'}">${apk.is_free?'FREE':'PAID'}</span>`:''}</div>`:''}
   <div class="identity-actions">
     <button class="button small copy-id" id="copy-package" title="${esc(id)}">Copy ID</button>
     ${url ? `<a class="detail-store-link ${model.isSteam ? 'store-steam' : 'store-play'}" href="${esc(url)}" target="_blank" rel="noopener noreferrer" aria-label="View on ${store} (opens in a new tab)">${store}<span aria-hidden="true">↗</span></a>` : ''}
   </div>
 </div>`;
}
function detailPlaceholder(g){return `<div class="detail-pending"><div class="game-heading"><div class="game-identity"><div class="app-icon-wrap"><img class="game-icon" ${iconAttributes(g,false,'popup')} alt=""></div></div><div><div class="game-eyebrow">${g.platform==='windows'?'PC GAME':'ANDROID GAME'} ${detailTagMarkup(g)}</div><h2>${esc(g.title||g.package)}</h2><div class="app-badges">${cardFlags(g)}</div>${publisherLink(g)}</div></div><div class="game-stats"><div title="${esc(installCountTitle(g))}"><small>INSTALLS</small><strong>${g.installs==null?'—':num(g.installs)}</strong></div><div><small>RATING</small>${marketRatingMarkup(g,true)}</div><div><small>${esc(detailReleaseInfo(g).label)}</small><strong class="release-value">${esc(cardReleaseAge(g.release_ts).label)}</strong></div></div><div class="detail-pending-status">${loadingDots('Loading screenshots and details')}</div><div class="skeleton-shots" aria-hidden="true">${'<div class="skeleton"></div>'.repeat(6)}</div><div class="skeleton pending-description" aria-hidden="true"></div><div class="skeleton pending-description" aria-hidden="true"></div></div>`;}
function detailScreenshotEmpty(d){
 const pending=d._refresh_parts?.some(part=>part==='play'||part==='apk');
 if(pending)return `<p class="detail-screenshot-state" role="status">${loadingDots('Loading screenshots')} Loading screenshots…</p>`;
 if(d.play_error||d.apk_error)return '<p class="detail-screenshot-state muted" role="status">Screenshots could not be loaded. <button type="button" class="button small" data-retry-details>Retry details</button></p>';
 return '<p class="detail-screenshot-state muted">No screenshots available for this listing.</p>';
}
let activePopupCharts=new Set();
function syncPopupCharts(){
 const dialog=$('detail'),pane=$('detail-body'),charts=dialog.querySelectorAll('.interactive-install-chart'),visible=new Set();
 if(dialog.open&&document.visibilityState!=='hidden')for(const chart of charts)if(pane.contains(chart)&&!chart.closest('[hidden],.hidden'))visible.add(chart);
 for(const chart of activePopupCharts)if(!visible.has(chart))chart.chartSuspend?.();
 // Retained panes can remain connected but hidden; disconnect their observers too.
 for(const chart of charts)if(!visible.has(chart)&&!activePopupCharts.has(chart))chart.chartSuspend?.();
 for(const chart of visible)chart.chartResume?.();
 activePopupCharts=visible;
}
function cleanupDetailCharts(root){
 root?.chartCleanup?.();
 activePopupCharts.delete(root);
 for(const chart of root?.querySelectorAll?.('.interactive-install-chart')||[]){chart.chartCleanup?.();activePopupCharts.delete(chart);}
}
async function copyDetailPackage(button,id){
 clearTimeout(button.copyFeedbackTimer);
 const attempt=(button.copyAttempt||0)+1;button.copyAttempt=attempt;
 try{
  await navigator.clipboard.writeText(id);if(!button.isConnected||button.copyAttempt!==attempt)return;
  button.textContent='Copied!';button.classList.add('copied');button.setAttribute('aria-label','Package name copied');
  button.copyFeedbackTimer=setTimeout(()=>{if(button.isConnected){button.textContent='Copy ID';button.classList.remove('copied');button.removeAttribute('aria-label');}},1800);
 }catch{if(button.isConnected&&button.copyAttempt===attempt){button.textContent='Copy unavailable';button.classList.remove('copied');button.removeAttribute('aria-label');}}
}
// Compare generated section markup, not the live DOM (charts, lazy images and
// expanded controls modify it). Unchanged sections stay attached during refresh.
function reconcileDetailSections(pane,html,previous,descriptionKey){
 const template=document.createElement('template');template.innerHTML=html;
 const next=new Map(),occurrences=new Map();
 for(const fresh of Array.from(template.content.children)){
  const kind=fresh.tagName+':'+fresh.className,index=occurrences.get(kind)||0;occurrences.set(kind,index+1);
  const key=kind+':'+index,signature=fresh.outerHTML+(fresh.querySelector('#game-description')?descriptionKey:'');
  const old=previous.get(key);let node=fresh;
  if(old?.signature===signature&&old.node.parentNode===pane)node=old.node;
  else if(old?.node.parentNode===pane){
   // A changed heading must not reset an already loaded icon or chart.
   const images=Array.from(old.node.querySelectorAll('img'));
   for(const image of fresh.querySelectorAll('img')){
    const url=image.dataset.lazySrc||image.getAttribute('src');
    const at=images.findIndex(saved=>(saved.dataset.lazySrc||saved.getAttribute('src'))===url&&(saved.dataset.lazySrcset||saved.getAttribute('srcset')||'')===(image.dataset.lazySrcset||image.getAttribute('srcset')||''));
    if(at>=0){const saved=images.splice(at,1)[0];saved.alt=image.alt;image.replaceWith(saved);}
   }
   for(const selector of ['.interactive-install-chart','.revenue-demo-chart']){
    const saved=old.node.matches(selector)?old.node:old.node.querySelector(selector),target=fresh.querySelector(selector);
    if(saved&&target)target.replaceWith(saved);
   }
  }
  next.set(key,{node,signature});
 }
 if(!previous.size){cleanupDetailCharts(pane);pane.replaceChildren();}
 for(const [key,old] of previous)if(next.get(key)?.node!==old.node){cleanupDetailCharts(old.node);old.node.remove();}
 let cursor=pane.firstChild;
 // The Back control belongs to the pane, not to the generated game sections.
 if(cursor?.nodeType===1&&cursor.classList.contains('popup-navigation'))cursor=cursor.nextSibling;
 for(const {node} of next.values()){
  if(node!==cursor)pane.insertBefore(node,cursor);
  cursor=node.nextSibling;
 }
 previous.clear();for(const [key,value] of next)previous.set(key,value);
}
async function showDetail(pkg,force=false,navigation={}){
 const g=games.find(x=>x.package===pkg)||navigation.game||window.developerStore?.findGame(pkg);if(!g)return;
 detailRefreshController?.abort();detailRefreshController=null;
 const token=++detailGeneration;const restored=await window.developerStore?.gameOpening(g,navigation);if(token!==detailGeneration)return;if(restored){syncPopupCharts();return;}const dialog=$('detail');dialog.querySelector('.image-viewer')?.remove();dialog.classList.add('game-detail');cleanupDetailCharts($('detail-body'));$('detail-body').innerHTML=detailPlaceholder(g);$('detail-body').scrollTop=0;openGameDialog(dialog);window.developerStore?.entered();
 // A provider refresh belongs to this visible view. Leave shared saved-detail
 // reads/cache intact, but release obsolete long-running refresh connections.
 const refreshController=new AbortController();detailRefreshController=refreshController;
 const stopRefresh=()=>{if(token!==detailGeneration||!dialog.open)refreshController.abort();};
 dialog.addEventListener('detail-view-change',stopRefresh);dialog.addEventListener('close',stopRefresh);
 refreshController.signal.addEventListener('abort',()=>{dialog.removeEventListener('detail-view-change',stopRefresh);dialog.removeEventListener('close',stopRefresh);if(detailRefreshController===refreshController)detailRefreshController=null;},{once:true});
 let deferredRefresh=null,refreshObserver=null,descriptionNode=null,trailerNode=null,viewerKey=null,showShot=null;
 const sections=new Map(),mountedCharts=new WeakSet();
 const mediaBusy=()=>!!dialog.querySelector('.image-viewer[open]')||!!$('detail-body').querySelector('.is-playing');
 const stopDeferredRefresh=()=>{
  refreshObserver?.disconnect();refreshObserver=null;deferredRefresh=null;
  dialog.removeEventListener('detail-view-change',stopDeferredRefresh);
  dialog.removeEventListener('close',stopDeferredRefresh);
 };
 const draw=(d,background=false)=>{
 if(token!==detailGeneration||!dialog.open){stopDeferredRefresh();return;}
 // A closed viewer is always present. Only active media should defer a redraw.
 if(background&&mediaBusy()){
  deferredRefresh=d;
  if(!refreshObserver){
   refreshObserver=new MutationObserver(()=>{
    if(token!==detailGeneration||!dialog.open){stopDeferredRefresh();return;}
    if(mediaBusy())return;
    const latest=deferredRefresh;stopDeferredRefresh();if(latest)draw(latest,true);
   });
   refreshObserver.observe(dialog,{subtree:true,childList:true,attributes:true,attributeFilter:['open','class']});
   dialog.addEventListener('detail-view-change',stopDeferredRefresh);
   dialog.addEventListener('close',stopDeferredRefresh);
  }
  return;
 }
 stopDeferredRefresh();
 const pane=$('detail-body'),scroll=pane.scrollTop,focused=background&&pane.contains(document.activeElement)?document.activeElement:null;
 const descriptionExpanded=background&&$('description-toggle')?.getAttribute('aria-expanded')==='true';
 const versionsExpanded=background&&$('versions-toggle')?.getAttribute('aria-expanded')==='true';
 const screenshotScroll=background?pane.querySelector('.screenshot-strip')?.scrollLeft||0:0;
const model=gameDetailView(d),p=model.fields,apk=model.apk;const shots=p.screenshots||[],trailer=trailerInfo(p.video);const category=model.category;const versions=d.version_history?.versions||[];const initialVersions=new Set();for(const arch of ['arm64-v8a','armeabi-v7a']){const i=versions.findIndex(v=>(v.architectures||[]).includes(arch));if(i>=0)initialVersions.add(i)}if(!initialVersions.size&&versions.length)initialVersions.add(0);
 const markup=`<div class="game-heading">${detailIdentity(d,model)}<div><div class="game-eyebrow">${model.platformLabel} ${detailTagMarkup(d,model)}</div><h2>${esc(d.title||d.package)}</h2>${detailBadges(d,model)}<p class="publisher">${publisherLink(d)}</p></div>${detailHeaderAside(d,model)}</div>${detailStats(d,model)}${demoRevenueChart(revenueCoin)}${adNetworksMarkup(d)}${d.play_error?`<p class="detail-warning">${esc(d.play_error)} <button class="button small" id="retry-play">Retry</button></p>`:''}${p.warning?`<p class="detail-warning">${esc(p.warning)}</p>`:''}<section class="game-section"><h3>${trailer?'Screenshots &amp; trailer':'Screenshots'} <span>${shots.length?shots.length+' images':''}${trailer?' · trailer':''}</span></h3>${shots.length||trailer?`<div class="screenshot-strip">${trailer?trailerTile(trailer,d.title):''}${shots.map((u,i)=>`<button class="screenshot-open" data-shot="${i}" aria-label="Expand screenshot ${i+1}"><img ${screenshotAttributes(u)} loading="lazy" alt="${esc(d.title)} screenshot ${i+1}"></button>`).join('')}</div><input class="screenshot-scroll" id="screenshot-scroll" type="range" min="0" max="1000" value="0" aria-label="Scroll screenshots">`:detailScreenshotEmpty(d)}</section><section class="game-section"><h3>About this game</h3><div class="game-description collapsed" id="game-description"></div><button hidden class="button small description-toggle" id="description-toggle" aria-expanded="false" aria-controls="game-description">Show more</button></section>${detailPlatformContent(d,model,versions,initialVersions)}${detailRecord(d,model)}`;
 pane.querySelector('.detail-refresh-error')?.remove();
 const description=p.description || d.description || 'Description unavailable.';
 reconcileDetailSections(pane,markup,sections,JSON.stringify([description,model.isSteam?model.copyId:null]));
 for(const chart of pane.querySelectorAll('.interactive-install-chart,.revenue-demo-chart')){
  if(mountedCharts.has(chart)){chart.chartContextUpdate?.(d);continue;}
  if(chart.matches('.interactive-install-chart'))mountInstallChart(chart,d.review_history||d.install_history||{points:[]},d);else mountRevenueDemo(chart);
  mountedCharts.add(chart);
 }
 mountAdNetworks(pane.querySelector('.ad-networks-panel'));
 mountPopupGlass(pane);
 if(!background&&!model.isSteam)loadMarketRatings(pkg).catch(()=>{});
 const nextTrailer=$('trailer-tile');
 if(nextTrailer!==trailerNode){
  if(trailerNode)dialog.dispatchEvent(new Event('detail-view-change'));
  trailerNode=nextTrailer;if(trailer&&trailerNode)mountTrailer(dialog,trailer,d.title);
 }
 if($('retry-play'))$('retry-play').onclick=()=>showDetail(pkg,true,{mode:'refresh',game:g});
 for(const button of pane.querySelectorAll('[data-retry-details]'))button.onclick=()=>showDetail(pkg,true,{mode:'refresh',game:g});
 for(const b of $('detail-body').querySelectorAll('[data-notes]'))b.onclick=()=>{const expanded=b.getAttribute('aria-expanded')!=='true';b.setAttribute('aria-expanded',String(expanded));b.textContent=expanded?'Less':'More';$('version-note-'+b.dataset.notes).classList.toggle('note-preview',!expanded);};
 if($('versions-toggle'))$('versions-toggle').onclick=()=>{const b=$('versions-toggle'),expanded=b.getAttribute('aria-expanded')!=='true';b.setAttribute('aria-expanded',String(expanded));b.textContent=expanded?'Show fewer versions':'Show more versions ('+(versions.length-initialVersions.size)+')';for(const row of $('detail-body').querySelectorAll('[data-version-row]'))row.classList.toggle('hidden',!expanded&&!initialVersions.has(Number(row.dataset.versionRow)));};
 if($('screenshot-scroll')){const bar=$('screenshot-scroll'),strip=$('detail-body').querySelector('.screenshot-strip');bar.oninput=()=>{strip.scrollLeft=(strip.scrollWidth-strip.clientWidth)*Number(bar.value)/1000;};strip.onscroll=()=>{const max=strip.scrollWidth-strip.clientWidth;bar.value=max>0?String(Math.round(strip.scrollLeft/max*1000)):'0';};}
 if($('copy-package'))$('copy-package').onclick=e=>copyDetailPackage(e.currentTarget,model.copyId);
 const nextViewerKey=JSON.stringify([shots,d.title]);
 if(nextViewerKey!==viewerKey){dialog.querySelector('.image-viewer')?.remove();showShot=createScreenshotViewer(dialog,shots.map(screenshotViewerUrl),d.title,i=>pane.querySelector(`[data-shot="${i}"] img`));viewerKey=nextViewerKey;}
 for(const button of $('detail-body').querySelectorAll('[data-shot]'))button.onclick=()=>showShot(Number(button.dataset.shot));
 if(descriptionNode!==$('game-description')){descriptionNode=$('game-description');mountGameDescription(descriptionNode,$('description-toggle'),description,model.isSteam?model.copyId:null);}
 window.developerStore?.gameReady(d);

 if(background){
  if(descriptionExpanded&&$('description-toggle')?.getAttribute('aria-expanded')!=='true')$('description-toggle')?.click();
  if(versionsExpanded&&$('versions-toggle')?.getAttribute('aria-expanded')!=='true')$('versions-toggle')?.click();
  const strip=pane.querySelector('.screenshot-strip');if(strip)strip.scrollLeft=screenshotScroll;
  if(focused?.isConnected)focused.focus({preventScroll:true});
  pane.scrollTop=scroll;
  requestAnimationFrame(()=>{if(token===detailGeneration&&pane.isConnected&&dialog.open)pane.scrollTop=scroll;});
 }
 };
 const refreshFailed=()=>{
  if(token!==detailGeneration||!dialog.open)return;
  const pane=$('detail-body');
  let notice=pane.querySelector('.detail-refresh-error');
  if(!notice){notice=document.createElement('p');notice.className='detail-warning detail-refresh-error';notice.setAttribute('role','status');pane.prepend(notice);}
  notice.innerHTML='Some details could not be loaded. <button type="button" class="button small">Retry details</button>';
  notice.querySelector('button').onclick=()=>showDetail(pkg,true,{mode:'refresh',game:g});
  const state=pane.querySelector('.detail-screenshot-state');if(state)state.textContent='Screenshots are temporarily unavailable. Retry details above.';
 };
 try{let refreshed=false;const d=await cachedGameDetails(pkg,force,fresh=>{refreshed=true;draw(fresh,true);},false,refreshFailed,{signal:refreshController.signal,refreshKey:token});if(!refreshed)draw(d);
 }catch(e){if(token!==detailGeneration||!dialog.open||e.name==='AbortError')return;cleanupDetailCharts($('detail-body'));$('detail-body').innerHTML=`<div class="detail-loading"><h2>Couldn’t load this game</h2><p class="error-text">${esc(e.message)}</p><button class="button" id="retry-play">Try again</button></div>`;if($('retry-play'))$('retry-play').onclick=()=>showDetail(pkg,true,{mode:'refresh',game:g});}
}

function setCatalogView(next){
 if(!['grid','table'].includes(next)||view===next)return false;
 view=next;try{localStorage.setItem('catalog-view',next)}catch{}
 for(const kind of ['grid','table']){$(kind+'-view').classList.toggle('active',next===kind);$(kind+'-view').setAttribute('aria-pressed',String(next===kind))}
 render();return true;
}
document.addEventListener('catalog-country-change',()=>load(1));
$('filters').onsubmit=e=>{e.preventDefault();load(1)};for(const id of ['availability','category','engine','order','from','to'])$(id).onchange=()=>load(1);$('search').oninput=()=>{clearTimeout(searchTimer);generation++;catalogController?.abort();searchTimer=setTimeout(()=>load(1),220)};$('clear').onclick=()=>{window.catalogCountries?.reset();$('availability').value='all';$('engine').value='';document.dispatchEvent(new Event('catalog-select-sync'));$('from').value=$('to').value=$('search').value='';load(1)};$('reload').onclick=()=>load(page,true);$('prev').onclick=()=>navigateCatalogPage(page-1);$('next').onclick=()=>navigateCatalogPage(page+1);$('go').onclick=()=>navigateCatalogPage(Number($('page-number').value)||1);$('page-number').onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();navigateCatalogPage(Number(e.target.value)||1)}};for(const v of ['grid','table'])$(v+'-view').onclick=()=>setCatalogView(v);$('results').onclick=async e=>{if(cardTitleClickSuppressed(e)){e.preventDefault();return;}const download=e.target.closest('[data-download-package]');if(download){e.preventDefault();openTableDownloads(download,download.dataset.downloadPackage);return;}const copy=e.target.closest('[data-copy-package]');if(copy){try{await navigator.clipboard.writeText(copy.dataset.copyPackage);copy.classList.add('copied');copy.querySelector('span').textContent='Copied';setTimeout(()=>{if(copy.isConnected){copy.classList.remove('copied');copy.querySelector('span').textContent='Copy ID'}},1600)}catch{copy.title='Clipboard unavailable';}return;}if(e.target.closest('a'))return;const c=e.target.closest('[data-package]');if(c)showDetail(c.dataset.package)};$('results').addEventListener('keydown',e=>{if(e.target.matches('article[data-package]')&&['Enter',' '].includes(e.key)){e.preventDefault();showDetail(e.target.dataset.package)}});$('results').addEventListener('wheel',cardTitleWheel,{passive:false});$('results').addEventListener('keydown',cardTitleKeydown);$('results').addEventListener('scroll',e=>{if(e.target.matches?.('[data-card-title-scroll]'))markCardTitleScroll(e.target);},{capture:true,passive:true});$('detail').querySelector('.close').onclick=()=>$('detail').close();const popupBar=$('popup-scrollbar');let popupScrollFrame=0,popupScrollLayoutDirty=true,popupScrollTrackHeight=0;
// Scroll events can arrive faster than display frames. Only resize/open needs
// dialog/dock geometry; ordinary scrolling updates the thumb once per frame.
function renderPopupScrollbar(){
 popupScrollFrame=0;syncPopupCharts();const dialog=$('detail');
 if(!dialog.open){popupBar.style.display='none';popupScrollLayoutDirty=true;return;}
 const box=$('detail-body'),max=box.scrollHeight-box.clientHeight;
 if(popupScrollLayoutDirty){
  popupScrollLayoutDirty=false;
  const r=dialog.getBoundingClientRect(),top=r.top+16,decompile=dialog.querySelector('.decompile-dock:popover-open:not(.is-below)');
  const bottom=decompile?Math.min(r.bottom-16,decompile.getBoundingClientRect().top-12):r.bottom-16;
  popupScrollTrackHeight=Math.max(0,bottom-top);
  popupBar.style.left=Math.min(window.innerWidth-15,r.right+8)+'px';
  popupBar.style.top=top+'px';popupBar.style.height=popupScrollTrackHeight+'px';
 }
 const display=max>1&&popupScrollTrackHeight>=48?'block':'none';
 if(popupBar.style.display!==display)popupBar.style.display=display;
 const value=max>0?String(Math.round(box.scrollTop/max*1000)):'0';
 if(popupBar.value!==value)popupBar.value=value;
}
function schedulePopupScrollPosition(){if(!popupScrollFrame)popupScrollFrame=requestAnimationFrame(renderPopupScrollbar);}
function updatePopupScrollbar(){popupScrollLayoutDirty=true;schedulePopupScrollPosition();}
popupBar.oninput=()=>{const box=$('detail-body');box.scrollTop=(box.scrollHeight-box.clientHeight)*Number(popupBar.value)/1000;};
$('detail-body').addEventListener('scroll',schedulePopupScrollPosition,{capture:true,passive:true});
window.addEventListener('resize',updatePopupScrollbar,{passive:true});
const popupSizeObserver=new ResizeObserver(updatePopupScrollbar);popupSizeObserver.observe($('detail-body'));popupSizeObserver.observe($('detail'));
new MutationObserver(updatePopupScrollbar).observe($('detail'),{attributes:true,attributeFilter:['open']});
// A fixed-height pane can gain/lose scrollable content without either observed
// border box resizing (details loading, expanded versions, image decoding).
// Keep its thumb current without invalidating the cached dialog geometry.
function popupContentChanged(){if($('detail').open)schedulePopupScrollPosition();}
new MutationObserver(popupContentChanged).observe($('detail'),{subtree:true,childList:true,characterData:true,attributes:true,attributeFilter:['class','hidden']});
$('detail').addEventListener('load',popupContentChanged,true);
$('detail').addEventListener('detail-view-change',updatePopupScrollbar);
document.addEventListener('visibilitychange',syncPopupCharts);
let lockedPagePosition=null;
function lockDetailScroll(){
 if(lockedPagePosition)return;
 lockedPagePosition={left:window.scrollX,top:window.scrollY,behavior:'instant'};
 document.documentElement.classList.add('detail-open');
}
function openGameDialog(dialog){
 if(dialog.open)return;
 lockDetailScroll();
 dialog.showModal();
 syncPopupCharts();
}
function unlockDetailScroll(){
 if(!lockedPagePosition||document.querySelector('dialog:modal'))return;
 document.documentElement.classList.remove('detail-open');
 window.scrollTo(lockedPagePosition);
 lockedPagePosition=null;
}
$('detail').onclose=()=>{syncPopupCharts();for(const video of $('detail').querySelectorAll('.description-media'))if(video.tagName==='VIDEO')video.pause();detailGeneration++;unlockDetailScroll();};function platformPanels(){
 const countryField=document.querySelector('.country-field');if(countryField)countryField.hidden=$('platform').value!=='mobile';if($('platform').value!=='mobile')window.catalogCountries?.reset();
 const steam=$('platform').value==='windows',group=$('steam-ranking-options');
 if(group){group.hidden=!steam;for(const option of group.children)option.hidden=!steam;}
 for(const option of $('order').querySelectorAll('option[value="growth"],option[value="new_growth"]')){option.hidden=steam;option.disabled=steam;}
 if(steam&&['growth','new_growth'].includes($('order').value))$('order').value='created';
 if(!steam&&$('order').value.startsWith('steam_'))$('order').value='created';
 document.dispatchEvent(new Event('catalog-select-sync'));
 $('engine-field').hidden=$('platform').value!=='windows';
 $('engine').replaceChildren(new Option('All engines',''));
}
function populateEngines(names){
 if($('platform').value!=='windows')return;
 const select=$('engine'),selected=select.value;
 select.replaceChildren(new Option('All engines',''),...(names||[]).map(name=>new Option(name,name)));
 select.value=(names||[]).includes(selected)?selected:'';
 document.dispatchEvent(new Event('catalog-select-sync'));
}
let platformGeneration=0;
$('platform').onchange=async()=>{const token=++platformGeneration,p=$('platform').value;generation++;catalogController?.abort();platformPanels();$('category').innerHTML='<option value="game">All games</option>';$('category').value='game';rememberCatalogPlatform(p);const listing=load(1);try{const d=await api('categories',{platform:p});if(token!==platformGeneration||$('platform').value!==p)return;populateEngines(d.engines);const selected=$('category').value;$('category').innerHTML=categoryOptionMarkup(d.categories);$('category').value=d.categories.some(c=>c.id===selected)?selected:'game';}catch{}await listing;};
const catalogUiReady=new Promise(resolve=>{if(document.readyState==='complete')resolve();else document.addEventListener('DOMContentLoaded',resolve,{once:true});});
async function initialize(){await catalogUiReady;for(const k of ['grid','table']){$(k+'-view').classList.toggle('active',view===k);$(k+'-view').setAttribute('aria-pressed',String(view===k))}const requested=new URLSearchParams(location.search).get('platform');let saved='all';try{saved=localStorage.getItem('catalog-platform')||'all'}catch{};$('platform').value=platformSelection(requested)??platformSelection(saved)??'all';platformPanels();rememberCatalogPlatform($('platform').value);detailCacheScope=document.body.dataset.viewerId||'';document.body.classList.add('catalog-loading');const bootstrapParams=catalogParams(1),bootstrapGeneration=generation;const data=readInitialCatalog(bootstrapParams)??await api('bootstrap',bootstrapParams);csrf=data.csrf;window.catalogCountries?.setOptions(data.countries||[]);$('account-label').textContent=data.user.label||'Your account';$('account-role').textContent=data.user.role==='admin'?'Administrator':'Member';detailCacheScope=String(data.user.id);if($('platform').value===bootstrapParams.platform){populateEngines(data.engines);const selected=$('category').value;$('category').innerHTML=categoryOptionMarkup(data.categories);if(data.categories.some(c=>c.id===selected))$('category').value=selected;}catalogMemory.set(catalogCacheKey(bootstrapParams),{saved:Date.now(),data});if(bootstrapGeneration===generation)applyCatalog(data);if(!busy)document.body.classList.remove('catalog-loading');}


async function signOut(){const button=$('logout'),message=$('account-error');button.disabled=true;if(message)message.hidden=true;try{if(!csrf){const session=await fetch('auth.php?action=me');if(session.status===401){clearDetailCache();location.replace('login.php');return;}if(!session.ok)throw Error('Could not check your session. Try again.');csrf=(await session.json()).csrf;}const response=await fetch('auth.php?action=logout',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:'{}'});if(!response.ok&&response.status!==401)throw Error('Could not sign out. Check your connection and try again.');clearDetailCache();location.replace('login.php');}catch(e){if(message){message.textContent=e.message;message.hidden=false;}}finally{button.disabled=false;}}
$('logout').onclick=signOut;initialize().catch(catalogInitializationFailed);
document.addEventListener('error',e=>{const img=e.target;if(!(img instanceof HTMLImageElement))return;
 const original=img.dataset.iconOriginal;
 if(original){delete img.dataset.iconOriginal;img.removeAttribute('srcset');img.removeAttribute('sizes');img.src=original;return;}
 const fallback=img.dataset.artworkFallback;
 if(fallback){delete img.dataset.artworkFallback;img.src=fallback;return}
 if(img.closest('.art,.tf-art,.notice-art'))img.remove();},true);
