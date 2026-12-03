/* Decorative artwork follows the displayed icon, including cached popup navigation. */
(() => {
 const dialog=document.getElementById('detail'),viewport=document.getElementById('detail-body');
 if(!dialog||!viewport)return;
 const backdrop=document.createElement('div');
 backdrop.className='popup-icon-backdrop';backdrop.setAttribute('aria-hidden','true');
 dialog.prepend(backdrop);
 let frame=0,lastUrl='';
 function sync(){
  frame=0;
  const pane=viewport.querySelector('.popup-pane.is-active')||viewport;
  const icon=dialog.open&&!dialog.classList.contains('developer-detail')?pane.querySelector('.game-icon'):null;
  const url=icon?.complete&&icon.naturalWidth>0?(icon.currentSrc||icon.src):'';
  if(url!==lastUrl){
   lastUrl=url;
   if(url){const image='url('+JSON.stringify(url)+')';backdrop.style.setProperty('--popup-icon-image',image);dialog.style.setProperty('--popup-icon-image',image);}
   else{backdrop.style.removeProperty('--popup-icon-image');dialog.style.removeProperty('--popup-icon-image');}
  }
  dialog.classList.toggle('has-icon-backdrop',!!url);
  if(url){
   const r=backdrop.getBoundingClientRect(),pad=innerWidth<=650?32:48;
   const scale=Math.max((r.width+pad*2)/icon.naturalWidth,(r.height+pad*2)/icon.naturalHeight);
   const w=icon.naturalWidth*scale,h=icon.naturalHeight*scale;
   const panels=Array.from(pane.querySelectorAll('.game-stats,.revenue-demo-chart,.ad-networks-panel'),panel=>({panel,pr:panel.getBoundingClientRect()}));
   for(const {panel,pr} of panels){
    const size=w+'px '+h+'px';
    if(panel.style.getPropertyValue('--glass-art-size')!==size)panel.style.setProperty('--glass-art-size',size);
    if(!panel.querySelector(':scope > .glass-aura')){const aura=document.createElement('i');aura.className='glass-aura';aura.setAttribute('aria-hidden','true');const mask=document.createElement('i');mask.className='glass-aura-mask';aura.append(mask);panel.append(aura);}
   }
  }

 }
 function schedule(){if(!frame)frame=requestAnimationFrame(sync);}
 // Reflection textures no longer depend on scroll position.
 window.addEventListener('resize',schedule,{passive:true});
 viewport.addEventListener('load',schedule,true);
 viewport.addEventListener('error',schedule,true);
 dialog.addEventListener('popup-state-change',schedule);
 dialog.addEventListener('close',sync);
 new MutationObserver(schedule).observe(viewport,{childList:true,subtree:true,attributes:true,attributeFilter:['class','src','srcset']});
 new MutationObserver(schedule).observe(dialog,{attributes:true,attributeFilter:['open']});
 schedule();
})();
