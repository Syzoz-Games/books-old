const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/app.js','utf8');
function section(start,end){const a=source.indexOf(start),b=source.indexOf(end,a);assert(a>=0&&b>a);return source.slice(a,b);}
const frames=[],listeners={};let measured=0,scrollReads=0;
const bar={style:{},value:'0'},box={scrollTop:0,get scrollHeight(){scrollReads++;return 1000},clientHeight:400,addEventListener(name,fn){listeners[name]=fn}},dialog={open:true,getBoundingClientRect(){measured++;return {top:20,right:1000,bottom:700}},querySelector(){return null},addEventListener(name,fn){listeners[name]=fn}};
const context=vm.createContext({requestAnimationFrame:fn=>(frames.push(fn),frames.length),$:id=>({'popup-scrollbar':bar,'detail-body':box,detail:dialog}[id]),window:{innerWidth:1200,addEventListener(name,fn){listeners[name]=fn}},ResizeObserver:class{constructor(fn){this.fn=fn}observe(){}},MutationObserver:class{constructor(fn){this.fn=fn}observe(){}}});
vm.runInContext(section("const popupBar=$('popup-scrollbar');",'let lockedPagePosition=null'),context);
context.updatePopupScrollbar();frames.shift()();assert.equal(measured,1);assert.equal(bar.style.display,'block');
for(let i=0;i<50;i++){box.scrollTop=i*4;listeners.scroll()}
assert.equal(frames.length,1,'Scroll burst schedules one display frame');assert.equal(measured,1,'Scroll events do not synchronously measure layout');
frames.shift()();assert.equal(measured,1,'Scrolling reuses track geometry');assert.equal(scrollReads,2,'One scroll-height read per frame');assert.equal(bar.value,'327');
listeners.resize();listeners.resize();assert.equal(frames.length,1);frames.shift()();assert.equal(measured,2,'Resize updates geometry once');
dialog.open=false;context.updatePopupScrollbar();frames.shift()();assert.equal(measured,2,'Closed popup does not measure geometry');assert.equal(bar.style.display,'none');
dialog.open=true;context.updatePopupScrollbar();frames.shift()();assert.equal(measured,3,'Reopen recalculates geometry');
bar.value='500';bar.oninput();assert.equal(box.scrollTop,300,'Dragging thumb updates active pane scroll position');listeners.scroll();frames.shift()();assert.equal(bar.value,'500');assert.equal(measured,3,'Thumb movement does not remeasure dialog geometry');
let requested=null,scrolled=0;const page=vm.createContext({busy:false,pages:5,searchTimer:1,clearTimeout(){},window:{scrollTo(){scrolled++}},load:target=>(requested=target),$:()=>{throw Error('Paging unnecessarily touched existing results')},games:[{package:'old'}],render(){throw Error('Paging unnecessarily repainted old results')}});
vm.runInContext(section('function navigateCatalogPage(','let detailCacheScope='),page);
page.navigateCatalogPage(2);assert.equal(requested,2);assert.equal(scrolled,1);assert.equal(page.games.length,1,'Current page stays visible until replacement resolves');
page.navigateCatalogPage(999);assert.equal(requested,5);page.busy=true;page.navigateCatalogPage(1);assert.equal(requested,5);
console.log('Popup runtime: coalesced scrolling, geometry reuse, hidden work and stable paging passed');
async function refreshLifecycle(){
 const tasks=[],calls=[],failures=[];let retries=0;
 const ctx=vm.createContext({Date,JSON,DOMException,Error,sessionStorage:{getItem:()=>null},detailMemory:new Map(),detailPending:new Map(),catalogCacheEpoch:1,catalogGeneration:'v2:1',detailCacheScope:'user',DETAIL_TTL:300000,detailCatalogRevision:()=>'',withKnownCardMetrics:d=>d,syncDetailCatalogRow(){},saveGameDetailCache(){},ensureCatalogGeneration:async()=>{},setTimeout(){retries++},
  queueEnrichment(key,task,valid,group,priority){tasks.push({key,task,valid,group,priority});return Promise.resolve().then(()=>valid()?task():null)},
  api:async(route,params,method,options)=>{calls.push({params,options});if(!params.refresh)return {package:params.package,_refresh_parts:['play']};return new Promise((resolve,reject)=>options.signal.addEventListener('abort',()=>reject(new DOMException('cancelled','AbortError')),{once:true}))}});
 vm.runInContext(section('async function cachedGameDetails','function detailIdentity'),ctx);
 const controller=new AbortController();await ctx.cachedGameDetails('game.one',false,null,false,e=>failures.push(e),{signal:controller.signal,refreshKey:7});
 assert.equal(calls.length,2);assert.equal(calls[1].options.signal,controller.signal,'Visible-view cancellation reaches provider refresh fetch');assert.equal(tasks[0].key,'detail:1:game.one:view:7');
 controller.abort();await new Promise(resolve=>setImmediate(resolve));assert.equal(failures.length,0,'Leaving the popup is not a refresh error');assert.equal(retries,0,'Aborted foreground refresh is not retried');assert.equal(tasks[0].valid(),false,'Queued obsolete refresh cannot start');
 const already=new AbortController();already.abort();await ctx.cachedGameDetails('game.two',false,null,false,null,{signal:already.signal,refreshKey:8});assert.equal(tasks.length,1,'A view closed before saved data arrived does not enqueue refresh');
 assert.equal(calls[2].params.package,'game.two','Shared saved-detail reads still populate cache');
 console.log('Popup runtime: obsolete provider refresh cancelled without cancelling shared saved reads');
}
refreshLifecycle().catch(error=>{console.error(error);process.exitCode=1});
