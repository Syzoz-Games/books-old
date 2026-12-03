/* Outside actions share the game's modal lifecycle; results use the existing sliding collection. */
(() => {
 const dialog=document.getElementById('detail'),dock=document.createElement('div');
 dock.className='game-action-dock';dock.setAttribute('popover','manual');dock.setAttribute('aria-label','Game actions');
 // Download game is a visual placeholder; its action will be connected later.
 // Cart is presentation only; no handler or request is attached.
 dock.innerHTML='<button type="button" class="game-action-tile cart-action" aria-label="Add to cart" title="Add to cart"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3h2l2.4 12.2a2 2 0 0 0 2 1.6H18a2 2 0 0 0 2-1.6L21 7H6"/><circle cx="10" cy="21" r="1"/><circle cx="18" cy="21" r="1"/><path d="M13 4v6m-3-3h6"/></svg><span>Add to<br>cart</span></button><button type="button" class="game-action-tile download-game-action" aria-label="Get game" title="Game download"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7.5 7h9a4 4 0 0 1 3.9 3.1l1.3 6a2.5 2.5 0 0 1-4.2 2.3L15 16H9l-2.5 2.4a2.5 2.5 0 0 1-4.2-2.3l1.3-6A4 4 0 0 1 7.5 7Z"/><path d="M7.5 10v4m-2-2h4"/><circle cx="16" cy="10.5" r=".7" fill="currentColor" stroke="none"/><circle cx="18" cy="13" r=".7" fill="currentColor" stroke="none"/></svg><span>Get<br>game</span></button><button type="button" class="game-action-tile assets-action" aria-label="Save game assets" title="Save icons and screenshots as a ZIP"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="3" width="15" height="15" rx="2.5"/><path d="M17 21H5a2 2 0 0 1-2-2V7m3 7 4-4 4 4 3-3 4 4"/><circle cx="16" cy="7" r="1" fill="currentColor" stroke="none"/></svg><span>Save<br>assets</span></button><button type="button" class="game-action-tile similar-games-action" aria-label="Find similar games"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="11" height="11" rx="3"/><rect x="10" y="10" width="11" height="11" rx="3"/></svg><span>Similar<br>games</span></button><span class="sr-only" role="status" aria-live="polite"></span>';
 const decompileDock=document.createElement('div');
 decompileDock.className='game-action-dock decompile-dock';decompileDock.setAttribute('popover','manual');decompileDock.setAttribute('aria-label','Play and decompile game');
 // Presentation only: no action, download, request, or decompilation is attached.
 decompileDock.innerHTML='<button type="button" class="game-action-tile decompile-action play-action" aria-disabled="true" aria-label="Play selected game — coming soon" title="Play — coming soon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 4 12 8-12 8V4Z"/></svg><span>Play</span></button><button type="button" class="game-action-tile decompile-action" aria-label="Decompile selected game — not connected yet" title="Decompile — not connected yet"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 6-6 6 6 6m8-12 6 6-6 6m-3-14-2 16"/></svg><span>Decompile</span></button>';
 dialog.append(dock,decompileDock);
 const similar=dock.querySelector('.similar-games-action'),download=dock.querySelector('.assets-action'),downloadLabel=download.querySelector('span'),status=dock.querySelector('[role=status]');
 let frame=0,exportController=null,resetTimer=0;
 function sync(){
  frame=0;const source=window.developerStore?.currentGame();
  const visible=dialog.open&&!!source?.package&&!dialog.querySelector('.image-viewer[open]');
  if(visible)dialog.classList.add('has-game-actions');else if(!dialog.open)dialog.classList.remove('has-game-actions');
  if(!visible){for(const actionDock of [dock,decompileDock])if(actionDock.matches(':popover-open'))actionDock.hidePopover();updatePopupScrollbar();return;}
  for(const actionDock of [dock,decompileDock])if(!actionDock.matches(':popover-open'))actionDock.showPopover();
  const r=dialog.getBoundingClientRect(),beside=r.left>=130&&innerWidth-r.right>=130;
  dock.classList.toggle('is-below',!beside);decompileDock.classList.toggle('is-below',!beside);
  dock.style.left=Math.round(beside?r.left-dock.offsetWidth-14:Math.max(12,r.left))+'px';
  dock.style.top=Math.round(beside?r.bottom-dock.offsetHeight:Math.min(innerHeight-dock.offsetHeight-10,r.bottom+10))+'px';
  decompileDock.style.left=Math.round(beside?r.right+14:Math.min(innerWidth-decompileDock.offsetWidth-12,r.right-decompileDock.offsetWidth))+'px';
  decompileDock.style.top=Math.round(beside?r.bottom-decompileDock.offsetHeight:Math.min(innerHeight-decompileDock.offsetHeight-10,r.bottom+10))+'px';
  updatePopupScrollbar();
 }
 function schedule(){if(!frame)frame=requestAnimationFrame(sync);}
 similar.onclick=()=>{
  const game=window.developerStore?.currentGame();if(!game?.package)return;
  window.developerStore.openCollection({
   id:'similar:'+game.package,name:'Similar to '+game.title,label:'SIMILAR GAMES',
   searchLabel:'Filter similar games',order:'match',orders:[['match','Best match'],['title','Title A–Z']],
   platforms:[['all','All'],['mobile','Mobile'],['windows','Steam']],
   description:'Name similarity 80% · Description keywords 20%',
   loadingTitle:'Finding similar games',
   loadingDescription:'Comparing names and descriptions in the selected platform.',
   load:({q,order,platform,page,signal})=>api('similar-games',{package:game.package,q,order,platform,page},'GET',{signal})
  },{mode:'push'});
 };
 download.onclick=async()=>{
  let game=window.developerStore?.currentGame();if(!game?.package||exportController)return;
  clearTimeout(resetTimer);exportController=new AbortController();const own=exportController;
  download.disabled=true;download.setAttribute('aria-busy','true');downloadLabel.textContent='Preparing…';status.textContent='Preparing assets for '+game.title;
  try{
   // Finish pending detail enrichment before exporting an otherwise empty gallery.
   if(game._refresh_parts?.length)game=await api('detail',{package:game.package,refresh:'1'},'GET',{signal:own.signal});
   const result=await window.gameAssets.download(game,(done,total)=>{downloadLabel.textContent=done+' / '+total;status.textContent='Downloaded '+done+' of '+total+' images';},own.signal);
   downloadLabel.textContent=result.failed?result.failed+' unavailable':'ZIP saved';
   status.textContent=result.failed?'ZIP saved with '+result.saved+' images. '+result.failed+' unavailable images are listed in game.json.':'ZIP saved with '+result.saved+' images and game.json.';
   download.title=status.textContent;
  }catch(error){downloadLabel.textContent=error.name==='AbortError'?'Cancelled':'Try again';status.textContent=error.name==='AbortError'?'Download cancelled':error.message;download.title=status.textContent;}
  finally{if(exportController===own)exportController=null;download.disabled=false;download.removeAttribute('aria-busy');resetTimer=setTimeout(()=>{downloadLabel.innerHTML='Save<br>assets';},6000);}
 };
 dialog.addEventListener('popup-state-change',schedule);
 dialog.addEventListener('close',()=>{exportController?.abort();schedule();});
 new MutationObserver(schedule).observe(dialog,{attributes:true,attributeFilter:['open'],childList:true,subtree:true});
 new ResizeObserver(schedule).observe(dialog);window.addEventListener('resize',schedule);
})();
