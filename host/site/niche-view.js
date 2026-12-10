/* Presentation-only grouping: the selected page, filters and source ranks stay intact. */
const catalogNiches=(()=>{
 let grouping='niche';
 let enabled=false,controller=null,pending='',failed='',cache=new Map(),allEnabled=true,allFilter='',allPage=1;
 try{grouping=localStorage.getItem('catalog-group-categories')==='1'?'category':'niche';enabled=localStorage.getItem('catalog-group-niches')==='1'||grouping==='category';allEnabled=localStorage.getItem('catalog-group-all')!=='0'}catch{}
 const keyOf=items=>grouping+':'+JSON.stringify(items.map(g=>g.package));
 function partition(items,groups){
  const byId=new Map(items.map((g,i)=>[g.package,{g,i}])),used=new Set(),result=[];
  for(const group of groups){
   const members=[];for(const id of group.packages||[])if(byId.has(id)&&!used.has(id)){used.add(id);members.push(byId.get(id))}
   members.sort((a,b)=>a.i-b.i);if(members.length)result.push({id:group.id,name:members.length===1?(members[0].g.title||members[0].g.package):group.name,reason:group.reason,members});
  }
  for(const [id,row] of byId)if(!used.has(id))result.push({id:'0000'+id,name:row.g.title||id,members:[row]});
  return result.sort((a,b)=>a.members[0].i-b.members[0].i);
 }
 function tile(g){
  const el=(tag,cls,text)=>{const n=document.createElement(tag);n.className=cls;if(text)n.textContent=text;return n};
  const t=el('div','tf-tile'+(g.platform==='windows'?' is-steam':'')),art=el('div','tf-art',g.title?.slice(0,1)||'?');
  // Reuse card CDN variants/fallbacks and the shared visibility scheduler.
  // Assigning src on detached tiles starts requests even before lazy is set.
  if(cardArtwork(g))art.insertAdjacentHTML('beforeend',`<img loading="lazy" ${iconAttributes(g,true)} alt="">`);
  t.append(art,el('span','tf-tile-platform',g.platform==='windows'?'Steam':'Mobile'),el('strong','tf-tile-name',g.title||g.package));
  if(g.rating_count!=null)t.append(el('small','tf-tile-metric',num(g.rating_count)+(g.platform==='windows'?' reviews':' ratings')));else if(g.installs!=null)t.append(el('small','tf-tile-metric',cardInstallValue(g)+' installs'));
  return t;
 }
 function card(group){
  const rows=group.members.map(r=>r.g),platforms=new Set(rows.map(g=>g.platform)),categories=new Set(rows.map(g=>categoryLabels(g)[0]).filter(Boolean));
  const data={...group,matching:rows.length,preview:rows.slice(0,6),scope:platforms.size>1?'Mobile + Steam':rows[0].platform==='windows'?'Steam':'Mobile',category_label:grouping==='category'?'':categories.size===1?[...categories][0]:'Across categories'};
  return window.catalogGroupCard(data,{tile,open:()=>window.developerStore.openCollection({
   id:'page-'+grouping+':'+JSON.stringify(rows.map(g=>g.package)),name:data.name,description:[data.scope,data.category_label,'Current page'].join(' · '),q:'',order:'flow',orders:[['flow','Current sort order']],
   async load({q,page}){const search=(q||'').trim().toLocaleLowerCase(),matches=rows.filter(g=>!search||[g.title,g.developer,g.package].some(v=>String(v||'').toLocaleLowerCase().includes(search)));return {developer:{name:data.name,platform:'mixed'},games:matches.slice((page-1)*100,page*100),total:matches.length,page,pages:Math.max(1,Math.ceil(matches.length/100))}}
  })});
 }

 const snapshots=new Map(),groupPages=new Map();let freshGroups=false;
 async function requestAll(payload,signal){
  const signature=JSON.stringify([payload.grouping,payload.filters]);
  payload={...payload,snapshot:payload.snapshot||snapshots.get(signature)||'',fresh:freshGroups&&!payload.group};
  const cacheKey=JSON.stringify(payload),saved=groupPages.get(cacheKey);
  if(!payload.fresh&&saved&&Date.now()-saved.at<120000)return saved.data;

  const endpoint=payload.grouping==='category'?'category-all-api.php':'niche-all-api.php';
  for(let attempt=0;attempt<180;attempt++){
   if(signal?.aborted)throw new DOMException('Cancelled','AbortError');
   const response=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(payload),signal});
   const data=await response.json();if(!response.ok)throw Error(data.error||'Grouping unavailable');
   if(data.expired)throw Error('This group view expired. Refresh the catalog to load current results.');
   if(!data.pending){if(data.snapshot){snapshots.set(signature,data.snapshot);if(snapshots.size>16)snapshots.delete(snapshots.keys().next().value)}if(payload.fresh)freshGroups=false;groupPages.set(cacheKey,{at:Date.now(),data});if(groupPages.size>24)groupPages.delete(groupPages.keys().next().value);return data;}
   payload.fresh=false;
   await new Promise(resolve=>setTimeout(resolve,1000));
  }
  throw Error('Grouping is still preparing. Toggle off and on to retry.');
 }
 function allCard(group,filters,snapshot){
  const kind=grouping;
  return window.catalogGroupCard(group,{tile,open:()=>window.developerStore.openCollection({
   id:'all-'+kind+':'+JSON.stringify([filters,group.id,snapshot]),name:group.name,description:[group.scope,group.category_label,'All filtered results'].filter(Boolean).join(' · '),q:'',order:'flow',orders:[['flow','Current sort order']],
   async load({q,page,signal}){const data=await requestAll({filters,group:group.id,page,q,grouping:kind,snapshot},signal);return {...data,developer:{name:group.name,platform:'mixed'}}}
  })});
 }
 function applyAll(out,status){
  const filters=catalogParams(1),filterKey=JSON.stringify(filters);
  if(allFilter!==filterKey){allFilter=filterKey;allPage=1;failed=''}
  const key='all:'+grouping+':'+filterKey+':'+allPage,data=cache.get(key);
  document.querySelector('.pagination')?.classList.add('hidden');document.getElementById('page-note')?.classList.add('hidden');
  if(!data){
   status.textContent=failed===key?'All-results grouping unavailable · toggle to retry':'Grouping all filtered results…';
   out.innerHTML='<div class="empty" role="status">'+(failed===key?'Could not load groups. Toggle All results off and on to retry.':'Loading groups across all matching games…')+'</div>';
   if(pending===key||failed===key)return;
   controller?.abort();controller=new AbortController();pending=key;
   requestAll({filters,page:allPage,grouping},controller.signal).then(data=>{
    if(!Array.isArray(data.groups))data={groups:[],total:0,games:0,page:1,pages:1};
    cache.set(key,data);if(cache.size>8)cache.delete(cache.keys().next().value);
    if(enabled&&allEnabled&&'all:'+grouping+':'+JSON.stringify(catalogParams(1))+':'+allPage===key)render();
   }).catch(error=>{if(error.name!=='AbortError'){failed=key;if(enabled&&allEnabled&&'all:'+grouping+':'+JSON.stringify(catalogParams(1))+':'+allPage===key)render()}}).finally(()=>{if(pending===key)pending=''});
   return;
  }
  status.textContent=`${num(data.total)} ${grouping} groups · all ${num(data.games)} matching games`;
  const list=document.createElement('div');list.className='tf-groups catalog-niche-groups';list.append(...data.groups.map(group=>allCard(group,filters,data.snapshot)));
  if(!data.groups.length){const empty=document.createElement('div');empty.className='empty';empty.textContent='No matching groups.';list.append(empty)}
  const controls=document.createElement('div');controls.className='catalog-niche-pages';
  const previous=document.createElement('button'),next=document.createElement('button'),label=document.createElement('span');previous.className=next.className='button';previous.textContent='← Previous groups';next.textContent='Next groups →';previous.disabled=data.page<=1;next.disabled=data.page>=data.pages;label.textContent=`Group page ${num(data.page)} of ${num(data.pages)}`;
  previous.onclick=()=>{allPage=data.page-1;render();out.scrollIntoView({block:'start'})};next.onclick=()=>{allPage=data.page+1;render();out.scrollIntoView({block:'start'})};controls.append(previous,label,next);out.replaceChildren(list,controls);
 }

 function syncViewControls(){
  for(const id of ['grid-view','table-view']){const control=document.getElementById(id);if(control){control.disabled=enabled;control.setAttribute('aria-disabled',String(enabled));control.title=enabled?'Turn off grouping to change view':'';}}
 }
 function apply(out,items,mode){
  syncViewControls();
  const toggle=document.getElementById('niche-view'),status=document.getElementById('niche-status');
  if(!toggle||!status)return;
  toggle.checked=enabled&&grouping==='niche';const categoryToggle=document.getElementById('category-view');if(categoryToggle)categoryToggle.checked=enabled&&grouping==='category';status.hidden=!enabled;
  const scope=document.getElementById('niche-all-control'),allToggle=document.getElementById('niche-all');if(scope)scope.hidden=!enabled;if(allToggle)allToggle.checked=allEnabled;
  const size=document.querySelector('.results-right>span');if(size)size.textContent=enabled&&allEnabled?'24 groups per page':'100 per page';
  if(enabled&&allEnabled){applyAll(out,status);return;}
  if(!enabled||!items.length){status.textContent=items.length?'':'No games to group';return}
  const key=keyOf(items),saved=grouping==='category'?categoryGroups(items):cache.get(key);
  if(!saved){
   status.textContent=failed===key?'Grouping unavailable · toggle to retry':'Finding related games on this page…';
   if(pending===key||failed===key)return;
   controller?.abort();controller=new AbortController();pending=key;
   fetch('niche-groups.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({packages:items.map(g=>g.package)}),signal:controller.signal})
    .then(async r=>{if(!r.ok)throw Error('Grouping unavailable');return r.json()})
    .then(data=>{if(!Array.isArray(data.groups))throw Error('Invalid groups');cache.set(key,data.groups);if(cache.size>8)cache.delete(cache.keys().next().value);if(enabled&&keyOf(games)===key)render()})
    .catch(e=>{if(e.name!=='AbortError'){failed=key;if(enabled&&keyOf(games)===key)status.textContent='Grouping unavailable · toggle to retry'}})
    .finally(()=>{if(pending===key)pending=''});
   return;
  }
  const groups=grouping==='category'?saved:partition(items,saved);
  status.textContent=`${groups.length} ${grouping} ${groups.length===1?'group':'groups'} · ${items.length} games · this page only`;
  const list=document.createElement('div');list.className='tf-groups catalog-niche-groups';list.append(...groups.map(card));out.replaceChildren(list);
 }

 function categoryGroups(items){
  const groups=new Map();
  items.forEach((g,i)=>{const id=String(g.category||'').trim().toLowerCase();if(!groups.has(id))groups.set(id,{id:'category:'+id,name:id?category(id).replace(/\b\w/g,c=>c.toUpperCase()):'Uncategorized',members:[]});groups.get(id).members.push({g,i})});
  return [...groups.values()];
 }
 function init(){
  document.getElementById('reload')?.addEventListener('click',()=>{controller?.abort();pending='';failed='';cache.clear();groupPages.clear();snapshots.clear();freshGroups=true;},{capture:true});
  for(const [id,kind] of [['niche-view','niche'],['category-view','category']]){
   const button=document.getElementById(id);if(!button)continue;
   button.checked=enabled&&grouping===kind;
   button.onchange=()=>{enabled=button.checked;grouping=kind;allPage=1;allFilter='';syncViewControls();failed='';controller?.abort();pending='';try{localStorage.setItem('catalog-group-niches',enabled&&kind==='niche'?'1':'0');localStorage.setItem('catalog-group-categories',enabled&&kind==='category'?'1':'0')}catch{}render()};
  }
  syncViewControls();
 }
 document.addEventListener('DOMContentLoaded',()=>{init();const all=document.getElementById('niche-all');if(all)all.onchange=()=>{allEnabled=all.checked;allPage=1;failed='';controller?.abort();pending='';try{localStorage.setItem('catalog-group-all',allEnabled?'1':'0')}catch{}render()}});
 return {apply,partition,categoryGroups};
})();
