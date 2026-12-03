/* A small page-wide decoded-image pool, shared by retained popup panes.
   Exact source URLs are keys: replacement screenshots never reuse stale pixels. */
const screenshotImagePool=(()=>{
 const entries=new Map(),limit=6;
 function discard(entry){if(!entry.settled){entry.settled=true;entry.image.onload=entry.image.onerror=null;entry.image.removeAttribute('src');entry.resolve(null);}}
 return {load(url){
  if(!url)return Promise.resolve(null);
  if(entries.has(url)){const entry=entries.get(url);entries.delete(url);entries.set(url,entry);return entry.promise;}
  const image=new Image();image.decoding='async';
  const entry={image,settled:false,resolve:null,promise:null};
  entry.promise=new Promise(resolve=>{entry.resolve=resolve;});entries.set(url,entry);
  const finish=value=>{if(entry.settled)return;entry.settled=true;image.onload=image.onerror=null;if(!value&&entries.get(url)===entry)entries.delete(url);entry.resolve(value);};
  image.onload=async()=>{try{if(image.decode)await image.decode();}catch{}finish(image.naturalWidth>0?image:null);};
  image.onerror=()=>finish(null);image.src=url;
  while(entries.size>limit){const key=entries.keys().next().value,old=entries.get(key);entries.delete(key);discard(old);}
  return entry.promise;
 }};
})();
// One parent-close listener per retained game dialog, regardless of screenshot replacements.
const screenshotViewerOwners=new WeakMap();
/* One landscape screenshot, or two neighboring portraits, inside the site. */
function createScreenshotViewer(dialog,shots,title){
 const viewer=document.createElement('dialog');viewer.className='image-viewer';viewer.setAttribute('aria-label','Game screenshot viewer');
 const icon=path=>`<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="${path}"/></svg>`;
 viewer.innerHTML=`<div class="viewer-top-margin" aria-hidden="true"></div><div class="viewer-frame"><button class="viewer-close" aria-label="Close screenshot">${icon('M6 6l12 12M18 6L6 18')}</button><button class="viewer-prev" aria-label="Previous screenshot">${icon('M15 5l-7 7 7 7')}</button><figure><div class="viewer-images"></div><figcaption role="status"></figcaption></figure><button class="viewer-next" aria-label="Next screenshot">${icon('M9 5l7 7-7 7')}</button></div>`;dialog.appendChild(viewer);
 const images=viewer.querySelector('.viewer-images'),caption=viewer.querySelector('figcaption');let index=0,visibleCount=1,generation=0;
 function load(i){return screenshotImagePool.load(safeUrl(shots[i]));}
 function displayImage(source,number){const image=source.cloneNode(false);image.alt=(title||'Game')+' screenshot '+number;return image;}
 async function show(i){if(!shots.length||!viewer.isConnected)return;const token=++generation;index=((i%shots.length)+shots.length)%shots.length;visibleCount=1;caption.innerHTML=loadingDots('Loading screenshot');if(!viewer.open)viewer.showModal();const first=await load(index);if(token!==generation||!viewer.open||!viewer.isConnected)return;viewer.classList.remove('portrait-pair');if(!first){images.replaceChildren();caption.textContent='Screenshot unavailable';return;}images.replaceChildren(displayImage(first,index+1));caption.textContent=(index+1)+' / '+shots.length;
  if(first.naturalHeight>first.naturalWidth&&index+1<shots.length){const second=await load(index+1);if(token!==generation||!viewer.open||!viewer.isConnected)return;if(second&&second!==first&&second.naturalHeight>second.naturalWidth){images.appendChild(displayImage(second,index+2));viewer.classList.add('portrait-pair');visibleCount=2;caption.textContent=(index+1)+'–'+(index+2)+' / '+shots.length;}}
 }
 viewer.querySelector('.viewer-close').onclick=()=>viewer.close();viewer.querySelector('.viewer-prev').onclick=()=>show(index-visibleCount);viewer.querySelector('.viewer-next').onclick=()=>show(index+visibleCount);viewer.onkeydown=e=>{if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();e.stopPropagation();show(index+(e.key==='ArrowRight'?visibleCount:-visibleCount))}};viewer.onclick=e=>{if(!e.target.closest('.viewer-images img,button,figcaption'))viewer.close()};viewer.onclose=()=>{generation++;images.replaceChildren();};
 if(!screenshotViewerOwners.has(dialog))dialog.addEventListener('close',()=>screenshotViewerOwners.get(dialog)?.());
 screenshotViewerOwners.set(dialog,()=>{if(viewer.open)viewer.close();else{generation++;images.replaceChildren();}});
 return show;
}
