/* Decorative artwork follows the displayed icon, including cached popup navigation. */
(() => {
 const dialog=document.getElementById('detail'),viewport=document.getElementById('detail-body');
 if(!dialog||!viewport)return;
 const backdrop=document.createElement('div');
 backdrop.className='popup-icon-backdrop';backdrop.setAttribute('aria-hidden','true');
 dialog.prepend(backdrop);
 // A separate composited texture sits above the stationary modal blur. Cut
 // holes for the dialog/action docks so the pattern never crosses their UI.
 const pattern=document.createElement('div');pattern.className='popup-page-pattern';
 pattern.setAttribute('popover','manual');pattern.setAttribute('aria-hidden','true');
 document.body.append(pattern);
 function syncPattern(){
  if(typeof pattern.showPopover!=='function')return;
  const visible=dialog.open&&!document.hidden&&!Array.from(document.querySelectorAll('dialog[open]')).some(other=>other!==dialog);
  if(!visible){if(pattern.matches(':popover-open'))pattern.hidePopover();return;}
  const holes=[dialog,...document.querySelectorAll('.game-action-dock:popover-open')].map(node=>node.getBoundingClientRect()).filter(r=>r.width>0&&r.height>0);
  const points=['0 0','100% 0','100% 100%','0 100%','0 0'];
  for(const r of holes)points.push(`${r.left}px ${r.top}px`,`${r.left}px ${r.bottom}px`,`${r.right}px ${r.bottom}px`,`${r.right}px ${r.top}px`,`${r.left}px ${r.top}px`,'0 0');
  const clip='polygon(evenodd, '+points.join(', ')+')';if(pattern.style.clipPath!==clip)pattern.style.clipPath=clip;
  if(!pattern.matches(':popover-open'))pattern.showPopover();
 }
 let frame=0,lastUrl='';
 function sync(){
  frame=0;
  syncPattern();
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
 new MutationObserver(schedule).observe(document.body,{subtree:true,attributes:true,attributeFilter:['open']});
 document.addEventListener('visibilitychange',syncPattern);
 document.addEventListener('toggle',e=>{if(e.target.matches?.('.game-action-dock'))schedule();},true);
 schedule();
})();
