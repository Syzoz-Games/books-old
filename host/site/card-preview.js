/* Small hover artwork; the screenshot viewer keeps its original URLs. */
function catalogPreviewImageUrl(source){
 try{
  const decoded=typeof embeddedIconFallback==='function'?embeddedIconFallback(source):'';
  const url=new URL(decoded||source);
  if(url.protocol!=='https:')return source;
  if(url.hostname==='play-lh.googleusercontent.com'&&!url.search&&!url.hash){
   if(url.pathname.includes('=')&&!/=(?:[whs]\d+|rw|rj|c)(?:-(?:[whs]\d+|rw|rj|c))*$/.test(url.pathname))return source;
   return url.origin+url.pathname.replace(/=.*$/,'')+'=w320-h320-rj';
  }
  if(url.hostname==='image.winudf.com'&&url.pathname.startsWith('/v2/image1/')&&!url.searchParams.has('k')){
   url.searchParams.set('w','320');url.searchParams.set('h','320');return url.href;
  }
 }catch{}
 return source;
}
/* A single on-demand, icon-anchored preview. Reuses the popup detail cache. */
(()=>{
 const fine=matchMedia('(hover:hover) and (pointer:fine)'),motion=matchMedia('(prefers-reduced-motion:reduce)');
 const box=document.createElement('div');box.className='card-hover-preview';box.hidden=true;box.setAttribute('role','group');box.setAttribute('aria-label','Screenshot preview');document.body.appendChild(box);
 let current=null,delay=0,timer=0,retryTimer=0,leaveTimer=0,generation=0,resume=()=>{};
 const transitionFrames=new Set(),transitionTimers=new Set();
 const detail=document.getElementById('detail');
 const blocked=()=>document.hidden||Boolean(detail?.open);
 function clearTransitions(){for(const id of transitionFrames)cancelAnimationFrame(id);transitionFrames.clear();for(const id of transitionTimers)clearTimeout(id);transitionTimers.clear();}
 function transitionFrame(fn){const id=requestAnimationFrame(()=>{transitionFrames.delete(id);fn();});transitionFrames.add(id);}
 function transitionCleanup(fn){const id=setTimeout(()=>{transitionTimers.delete(id);fn();},500);transitionTimers.add(id);}
 const inside=node=>node instanceof Node&&(box.contains(node)||Boolean(current?.contains(node)));
 const interacting=()=>box.matches(':hover')||box.contains(document.activeElement);
 function pause(){clearInterval(timer);timer=0;}
 function keep(){clearTimeout(leaveTimer);if(interacting())pause();}
 function leave(){clearTimeout(leaveTimer);leaveTimer=setTimeout(()=>{if(!interacting())stop();},250);}
 function stop(){generation++;clearTransitions();clearTimeout(leaveTimer);resume=()=>{};clearTimeout(delay);clearTimeout(retryTimer);clearInterval(timer);timer=0;current?.classList.remove('preview-active');current=null;box.hidden=true;box.replaceChildren();}
 function position(target,ratio=9/16){
  if(!Number.isFinite(ratio)||ratio<=0)ratio=9/16;
  const r=target.getBoundingClientRect(),wide=ratio>=1.15,maxH=Math.max(1,Math.min(wide?400:480,innerHeight-32));
  let w=Math.max(1,Math.min(wide?640:300,innerWidth-32)),h=w/ratio;
  if(h>maxH){h=maxH;w=h*ratio;}
  const right=innerWidth-r.right-28,leftRoom=r.left-28;
  const side=right>=w?'right':leftRoom>=w?'left':right>=leftRoom?'right':'left',available=side==='right'?right:leftRoom;
  if(available>160&&w>available){w=available;h=w/ratio;}
  // Narrow mouse-enabled windows may have no usable side; keep the whole box visible.
  const desiredLeft=side==='right'?r.right+16:r.left-w-16;
  const left=Math.max(12,Math.min(desiredLeft,innerWidth-w-12));
  const top=Math.max(12,Math.min(r.top+(r.height-h)/2,innerHeight-h-12));
  box.dataset.side=side;box.style.left=left+'px';box.style.top=top+'px';box.style.width=w+'px';box.style.height=h+'px';
  box.style.setProperty('--preview-anchor',Math.max(18,Math.min(h-18,r.top+r.height/2-top))+'px');
 }
 async function open(target,retried=false){
  const id=++generation;let slideVersion=0,signature='',refreshed=false,hasImages=false;
  const valid=()=>!blocked()&&id===generation&&target===current&&target.isConnected;
  position(target);box.hidden=false;box.innerHTML=loadingDots('Loading screenshots');
  const message=text=>{if(!valid()||hasImages)return;box.hidden=false;box.textContent=text;};
  const failed=error=>{
   if(!valid()||hasImages)return;
   if(error.status===429&&!retried){
    message('Screenshots will retry shortly.');clearTimeout(retryTimer);
    retryTimer=setTimeout(()=>{if(valid())open(target,true);},Math.max(1,error.retryAfter||1)*1000+50);
   }else message('Preview temporarily unavailable.');
  };
  const draw=data=>{
   if(!valid())return;
   const shots=[...new Set((gameDetailView(data).fields.screenshots||[]).filter(safeUrl))];
   if(!shots.length){
    if(hasImages)return;
    if(data._refresh_parts?.length&&!data.play_error&&!data.apk_error)box.innerHTML=loadingDots('Loading screenshots');
    else message('No screenshots available.');
    return;
   }
   const next=JSON.stringify(shots);if(next===signature)return;signature=next;
   clearTimeout(retryTimer);clearInterval(timer);timer=0;clearTransitions();
   const revision=++slideVersion,slides=document.createElement('div'),caption=document.createElement('span');
   caption.className='preview-counter';slides.className='preview-slides';hasImages=false;box.hidden=false;box.replaceChildren(slides,caption);
   const previous=document.createElement('button'),nextButton=document.createElement('button');
   for(const [button,direction,label] of [[previous,-1,'Previous screenshot'],[nextButton,1,'Next screenshot']]){
    button.type='button';button.className='preview-arrow '+(direction<0?'preview-previous':'preview-next');button.setAttribute('aria-label',label);button.title=label;
    button.innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'+(direction<0?'m14 6-6 6 6 6':'m10 6 6 6-6 6')+'"/></svg>';
    button.hidden=shots.length<2;button.onclick=event=>{event.preventDefault();event.stopPropagation();pause();show(direction);};box.appendChild(button);
   }
   let shown=-1,active=null,pending=false,failures=0;
   const prefetched=new Map();
   const preloadNext=index=>{
    if(shots.length<2)return;
    const url=catalogPreviewImageUrl(shots[(index+1)%shots.length]);
    if(prefetched.has(url))return;
    const nextImage=new Image();nextImage.decoding='async';nextImage.fetchPriority='low';prefetched.set(url,nextImage);nextImage.src=url;
    // Keep only the next images alive instead of retaining every decoded screenshot.
    while(prefetched.size>2)prefetched.delete(prefetched.keys().next().value);
   };
   const activeDraw=()=>valid()&&revision===slideVersion;
   const show=(direction=1,requested=null)=>{
    if(!activeDraw()||pending)return;pending=true;
    const index=requested??(shown+direction+shots.length)%shots.length,original=shots[index],image=document.createElement('img');
    if(direction<0)image.classList.add('slide-from-left');
    image.alt='Screenshot '+(index+1);image.decoding='async';
    image.onload=()=>{
     if(!activeDraw())return;pending=false;failures=0;hasImages=true;
     position(target,image.naturalWidth/image.naturalHeight);slides.appendChild(image);
     if(!active||motion.matches){active?.remove();image.classList.add('loaded','slide-active');}
     else{const previous=active;void image.offsetWidth;transitionFrame(()=>{if(!activeDraw())return;image.classList.add('loaded','slide-active');previous.classList.add(direction<0?'slide-out-right':'slide-out');});transitionCleanup(()=>previous.remove());}
     active=image;shown=index;caption.textContent='Screenshot '+(index+1)+' / '+shots.length;
     preloadNext(index);resume();
    };
    image.onerror=()=>{
     if(!activeDraw())return;
     // Do not download a full-size original when a small preview fails.
     pending=false;failures++;
     if(failures<shots.length)show(direction,(index+direction+shots.length)%shots.length);
     else{clearInterval(timer);timer=0;if(!active){signature='';message('Preview temporarily unavailable.');}}
    };
    image.src=catalogPreviewImageUrl(original);
   };
   resume=()=>{if(activeDraw()&&!motion.matches&&shots.length>1&&!timer&&!interacting())timer=setInterval(()=>{if(blocked()||motion.matches){pause();return;}show();},3000);};
   show();
  };
  try{
   const data=await cachedGameDetails(target.dataset.previewPackage,false,fresh=>{refreshed=true;draw(fresh);},true,failed);
   if(!refreshed)draw(data);
  }catch(error){failed(error);}
 }
 document.addEventListener('pointerover',e=>{if(!fine.matches||blocked()||e.pointerType!=='mouse')return;if(box.contains(e.target)){keep();pause();return;}const target=e.target.closest?.('[data-preview-package]');if(!target)return;if(target===current){keep();resume();return;}stop();current=target;target.classList.add('preview-active');delay=setTimeout(()=>open(target),280);},{passive:true});
 document.addEventListener('pointerout',e=>{if(!current||!inside(e.target))return;if(inside(e.relatedTarget)){keep();if(current.contains(e.relatedTarget))resume();}else leave();},{passive:true});
 box.addEventListener('focusin',()=>{keep();pause();});
 box.addEventListener('focusout',e=>{if(!inside(e.relatedTarget))leave();});
 box.addEventListener('keydown',e=>{if(e.key==='Escape'){stop();return;}if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();box.querySelector(e.key==='ArrowLeft'?'.preview-previous':'.preview-next')?.click();}});
 const results=document.getElementById('results');if(results)new MutationObserver(()=>{if(current&&!current.isConnected)stop()}).observe(results,{childList:true});
 document.addEventListener('click',e=>{if(!box.contains(e.target))stop();},true);document.addEventListener('visibilitychange',()=>{if(document.hidden)stop()});addEventListener('scroll',stop,{passive:true,capture:true});addEventListener('resize',stop,{passive:true});fine.addEventListener('change',stop);motion.addEventListener('change',stop);
 document.addEventListener('catalog-cache-reset',stop);
 // Keyboard and programmatic popup opens do not produce a document click.
 // Stop background slides immediately instead of repainting behind the blur.
 if(detail)new MutationObserver(()=>{if(detail.open)stop();}).observe(detail,{attributes:true,attributeFilter:['open']});
 addEventListener('pagehide',stop);
})();
