/* Scroll handling performs one visibility check; no animation loop or background timer. */
(()=>{const button=document.getElementById('back-to-top');if(!button)return;let shown=false;function update(){const next=window.scrollY>450&&!document.documentElement.classList.contains('detail-open');if(next!==shown){shown=next;button.hidden=!next;}}button.onclick=()=>window.scrollTo({top:0,behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});addEventListener('scroll',update,{passive:true});addEventListener('pageshow',update);new MutationObserver(update).observe(document.documentElement,{attributes:true,attributeFilter:['class']});update();})();
/* Keep the existing gradient unchanged while visible. Offscreen/hidden filters
   keep their animation position and resume it when they return. */
(()=>{
 const filters=document.getElementById('filters');
 if(!filters)return;
 const original=filters.style.animationPlayState;
 let visible=true,pageActive=true,paused=false;
 function sync(){
  const next=!visible||document.hidden||!pageActive;
  if(next===paused)return;
  paused=next;filters.style.animationPlayState=paused?'paused':original;
 }
 const observer=typeof IntersectionObserver==='undefined'?null:new IntersectionObserver(entries=>{for(const entry of entries)if(entry.target===filters){visible=entry.isIntersecting;sync();}},{threshold:0});
 observer?.observe(filters);
 document.addEventListener('visibilitychange',sync);
 window.addEventListener('pagehide',()=>{pageActive=false;observer?.disconnect();sync();});
 window.addEventListener('pageshow',()=>{if(pageActive)return;pageActive=true;observer?.observe(filters);sync();});
 sync();
})();
