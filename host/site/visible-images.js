/* Keep URLs inert until an image intersects the viewport and its scroll containers. */
(() => {
 const selector='img[data-lazy-src]',pending=new Set();
 // A URL is not proof of a loaded image: keep card placeholders until load succeeds.
 document.addEventListener('load',e=>{if(e.target instanceof HTMLImageElement)e.target.classList.add('is-loaded');},true);
 document.addEventListener('error',e=>{if(e.target instanceof HTMLImageElement)e.target.classList.remove('is-loaded');},true);
 function visible(img){
  if(document.hidden)return false;
  const pane=img.closest('.popup-pane');
  if(pane&&!pane.classList.contains('is-active'))return false;
  const modal=document.querySelector('dialog[open]');
  if(modal&&!modal.contains(img))return false;
  return img.isConnected&&getComputedStyle(img).visibility==='visible';
 }
 const observer=new IntersectionObserver(entries=>{
  for(const entry of entries){
   const img=entry.target;
   if(!entry.isIntersecting||entry.intersectionRect.width<=0||entry.intersectionRect.height<=0||!visible(img))continue;
   observer.unobserve(img);pending.delete(img);
   img.decoding='async';img.loading='eager';
   // Set responsive sizes before exposing any fetchable URL.
   if(img.dataset.lazySizes){img.sizes=img.dataset.lazySizes;delete img.dataset.lazySizes;}
   if(img.dataset.lazySrcset){img.srcset=img.dataset.lazySrcset;delete img.dataset.lazySrcset;}
   img.src=img.dataset.lazySrc;delete img.dataset.lazySrc;
  }
 },{rootMargin:'0px',threshold:0});
 function register(root){
  if(root.nodeType!==1)return;
  const images=root.matches(selector)?[root]:root.querySelectorAll(selector);
  for(const img of images)if(!pending.has(img)){pending.add(img);observer.observe(img);}
 }
 let refreshFrame=0;
 function refresh(){
  if(document.hidden||refreshFrame)return;
  refreshFrame=requestAnimationFrame(()=>{refreshFrame=0;for(const img of pending){observer.unobserve(img);if(img.isConnected)observer.observe(img);else pending.delete(img);}});
 }
 new MutationObserver(records=>{
  let refreshNeeded=false;
  for(const record of records){
   if(record.type==='childList'){
    for(const node of record.addedNodes)register(node);
    // Tooltip/chart text changes are not image changes. Only release detached
    // images; moving a retained pane must not cancel its existing observations.
    for(const node of record.removedNodes){
     if(node.nodeType!==1)continue;
     const images=node.matches('img')?[node]:node.querySelectorAll('img');
     for(const img of images)if(!img.isConnected&&pending.delete(img))observer.unobserve(img);
    }
   }else if(record.attributeName==='open'||record.attributeName==='hidden'||record.target.matches('.popup-pane')&&record.target.classList.contains('is-active')!==String(record.oldValue||'').split(/\s+/).includes('is-active'))refreshNeeded=true;
  }
  if(refreshNeeded)refresh();
 }).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['class','open','hidden'],attributeOldValue:true});
 document.addEventListener('visibilitychange',()=>{if(document.hidden&&refreshFrame){cancelAnimationFrame(refreshFrame);refreshFrame=0;}else if(!document.hidden)refresh();});
 register(document.body);
})();
