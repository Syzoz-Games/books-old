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


 }
 function schedule(){if(dialog.open&&!document.hidden&&!frame)frame=requestAnimationFrame(sync);}
 function stop(){if(frame)cancelAnimationFrame(frame);frame=0;}
 function visibility(){if(document.hidden)stop();else schedule();}
 // Static reflection textures depend only on the loaded icon, not scroll or geometry.
 viewport.addEventListener('load',event=>{if(event.target.matches?.('.game-icon'))schedule();},true);
 viewport.addEventListener('error',event=>{if(event.target.matches?.('.game-icon'))schedule();},true);
 dialog.addEventListener('popup-state-change',schedule);
 dialog.addEventListener('close',()=>{stop();sync();});
 document.addEventListener('visibilitychange',visibility);
 const ownsIcon=node=>node.nodeType===1&&(node.matches('.game-icon,.popup-pane')||!!node.querySelector('.game-icon'));
 new MutationObserver(records=>{
  for(const record of records){
   if(record.type==='childList'?Array.from(record.addedNodes).some(ownsIcon)||Array.from(record.removedNodes).some(ownsIcon):record.target.matches('.game-icon,.popup-pane')){schedule();break;}
  }
 }).observe(viewport,{childList:true,subtree:true,attributes:true,attributeFilter:['class','src','srcset']});
 new MutationObserver(()=>{if(dialog.open)schedule();else{stop();sync();}}).observe(dialog,{attributes:true,attributeFilter:['open']});
 schedule();
})();
