/* A small page-wide decoded-image pool, shared by retained popup panes.
   Exact source URLs are keys: replacement screenshots never reuse stale pixels. */
const screenshotImagePool=(()=>{
 const entries=new Map(),limit=6,maxDecodedPixels=16000000;
 function trim(){
  let pixels=0;for(const entry of entries.values())if(entry.settled)pixels+=entry.image.naturalWidth*entry.image.naturalHeight;
  // Retain at least the most recently requested image, even if it alone is huge.
  for(const [url,entry] of entries){if(entries.size<=1||pixels<=maxDecodedPixels)break;if(!entry.settled)continue;entries.delete(url);pixels-=entry.image.naturalWidth*entry.image.naturalHeight;}
 }
 function discard(entry){if(!entry.settled){entry.settled=true;entry.image.onload=entry.image.onerror=null;entry.image.removeAttribute('src');entry.resolve(null);}}
 return {load(url,priority='high',existing=null){
  if(!url)return Promise.resolve(null);
  if(entries.has(url)){const entry=entries.get(url);entries.delete(url);entries.set(url,entry);if(priority==='high')entry.image.fetchPriority='high';return entry.promise;}
  if(existing?.complete&&existing.naturalWidth>0&&(existing.currentSrc||existing.src)===url){
   const entry={image:existing,settled:true,promise:Promise.resolve(existing)};entries.set(url,entry);
   while(entries.size>limit){const key=entries.keys().next().value,old=entries.get(key);entries.delete(key);discard(old);}
   trim();return entry.promise;
  }
  const image=new Image();image.decoding='async';image.fetchPriority=priority;
  const entry={image,settled:false,resolve:null,promise:null};
  entry.promise=new Promise(resolve=>{entry.resolve=resolve;});entries.set(url,entry);
  const finish=value=>{if(entry.settled)return;entry.settled=true;image.onload=image.onerror=null;if(!value&&entries.get(url)===entry)entries.delete(url);entry.resolve(value);if(value)trim();};
  image.onload=async()=>{try{if(image.decode)await image.decode();}catch{}finish(image.naturalWidth>0?image:null);};
  image.onerror=()=>finish(null);image.src=url;
  while(entries.size>limit){const key=entries.keys().next().value,old=entries.get(key);entries.delete(key);discard(old);}
  return entry.promise;
 }};
})();
// One parent-close listener per retained game dialog, regardless of screenshot replacements.
const screenshotViewerOwners=new WeakMap();
/* One landscape screenshot, or two neighboring portraits, inside the site. */
function createScreenshotViewer(dialog,shots,title,thumbnailAt=()=>null){
 const viewer=document.createElement('dialog');viewer.className='image-viewer';viewer.setAttribute('aria-label','Game screenshot viewer');
 const icon=path=>`<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="${path}"/></svg>`;
 viewer.innerHTML=`<div class="viewer-top-margin" aria-hidden="true"></div><div class="viewer-frame"><button class="viewer-close" aria-label="Close screenshot">${icon('M6 6l12 12M18 6L6 18')}</button><button class="viewer-prev" aria-label="Previous screenshot">${icon('M15 5l-7 7 7 7')}</button><figure><div class="viewer-images"></div><figcaption role="status"></figcaption></figure><button class="viewer-next" aria-label="Next screenshot">${icon('M9 5l7 7-7 7')}</button></div>`;dialog.appendChild(viewer);
 const images=viewer.querySelector('.viewer-images'),caption=viewer.querySelector('figcaption');let index=0,visibleCount=1,generation=0;
 function load(i){return screenshotImagePool.load(safeUrl(shots[i]),'high',thumbnailAt(i));}
 function prefetchNext(){
  // A portrait pair can already display every shot. Do not reload its first
  // image if the decoded-pixel budget evicted it while loading the second.
  if(!viewer.open||!viewer.isConnected||document.hidden||shots.length<=visibleCount)return;
  const connection=typeof navigator==='undefined'?null:navigator.connection;
  if(connection?.saveData||/^(slow-)?2g$/.test(connection?.effectiveType||''))return;
  const next=(index+visibleCount)%shots.length;
  screenshotImagePool.load(safeUrl(shots[next]),'low',thumbnailAt(next));
 }
 function displayImage(source,number){const image=document.createElement('img');image.decoding='async';image.src=source.currentSrc||source.src;image.alt=(title||'Game')+' screenshot '+number;return image;}
 async function show(i){
  if(!shots.length||!viewer.isConnected)return;
  const token=++generation;index=((i%shots.length)+shots.length)%shots.length;
  const firstIndex=index,secondIndex=index+1;
  const loaded=image=>image?.complete&&image.naturalWidth>0;
  const portrait=image=>loaded(image)&&image.naturalHeight>image.naturalWidth;
  const preview=thumbnailAt(firstIndex),secondPreview=secondIndex<shots.length?thumbnailAt(secondIndex):null;
  const pairPreview=portrait(preview)&&portrait(secondPreview);
  visibleCount=pairPreview?2:1;viewer.classList.toggle('portrait-pair',pairPreview);
  images.replaceChildren(...(loaded(preview)?[displayImage(preview,firstIndex+1)]:[]),...(pairPreview?[displayImage(secondPreview,secondIndex+1)]:[]));
  const updateCaption=()=>{caption.textContent=visibleCount===2?(firstIndex+1)+'–'+(secondIndex+1)+' / '+shots.length:(firstIndex+1)+' / '+shots.length;};
  if(loaded(preview))updateCaption();else caption.innerHTML=loadingDots('Loading screenshot');
  if(!viewer.open)viewer.showModal();
  // Both loaded portrait previews are visible before either large image finishes.
  // Start their upgrades together; the URL pool deduplicates repeated opens.
  const firstRequest=load(firstIndex);
  let secondRequest=portrait(preview)&&secondIndex<shots.length?load(secondIndex):null;
  const current=()=>token===generation&&viewer.open&&viewer.isConnected;
  const first=await firstRequest;if(!current())return;
  if(!first){
   if(!loaded(preview)){images.replaceChildren();caption.textContent='Screenshot unavailable';return;}
  }else{
   const image=displayImage(first,firstIndex+1);
   if(images.firstChild)images.replaceChild(image,images.firstChild);else images.appendChild(image);
  }
  const main=first||preview;
  if(portrait(main)&&secondIndex<shots.length){
   if(!pairPreview&&portrait(secondPreview)){images.appendChild(displayImage(secondPreview,secondIndex+1));visibleCount=2;viewer.classList.add('portrait-pair');updateCaption();}
   secondRequest??=load(secondIndex);
   const second=await secondRequest;if(!current())return;
   if(second&&second!==first&&portrait(second)){
    const image=displayImage(second,secondIndex+1);
    if(images.children[1])images.replaceChild(image,images.children[1]);else images.appendChild(image);
    visibleCount=2;viewer.classList.add('portrait-pair');
   }else if(second){images.children[1]?.remove();visibleCount=1;viewer.classList.remove('portrait-pair');}
  }else{images.children[1]?.remove();visibleCount=1;viewer.classList.remove('portrait-pair');}
  updateCaption();prefetchNext();
 }
 viewer.querySelector('.viewer-close').onclick=()=>viewer.close();viewer.querySelector('.viewer-prev').onclick=()=>show(index-visibleCount);viewer.querySelector('.viewer-next').onclick=()=>show(index+visibleCount);viewer.onkeydown=e=>{if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();e.stopPropagation();show(index+(e.key==='ArrowRight'?visibleCount:-visibleCount))}};viewer.onclick=e=>{if(!e.target.closest('.viewer-images img,button,figcaption'))viewer.close()};viewer.onclose=()=>{generation++;images.replaceChildren();};
 if(!screenshotViewerOwners.has(dialog))dialog.addEventListener('close',()=>screenshotViewerOwners.get(dialog)?.());
 screenshotViewerOwners.set(dialog,()=>{if(viewer.open)viewer.close();else{generation++;images.replaceChildren();}});
 return show;
}
