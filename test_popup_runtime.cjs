const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/app.js','utf8');
function section(start,end){const a=source.indexOf(start),b=source.indexOf(end,a);assert(a>=0&&b>a);return source.slice(a,b);}
const frames=[],listeners={},mutations=[];let measured=0,scrollReads=0,contentHeight=1000;
const bar={style:{},value:'0'},box={scrollTop:0,get scrollHeight(){scrollReads++;return contentHeight},clientHeight:400,addEventListener(name,fn){listeners[name]=fn}},dialog={open:true,getBoundingClientRect(){measured++;return {top:20,right:1000,bottom:700}},querySelector(){return null},addEventListener(name,fn){listeners[name]=fn}};
const context=vm.createContext({syncPopupCharts(){},document:{addEventListener(){}},requestAnimationFrame:fn=>(frames.push(fn),frames.length),$:id=>({'popup-scrollbar':bar,'detail-body':box,detail:dialog}[id]),window:{innerWidth:1200,addEventListener(name,fn){listeners[name]=fn}},ResizeObserver:class{constructor(fn){this.fn=fn}observe(){}},MutationObserver:class{constructor(fn){this.fn=fn}observe(target,options){mutations.push({fn:this.fn,options})}}});
vm.runInContext(section("const popupBar=$('popup-scrollbar');",'let lockedPagePosition=null'),context);
context.updatePopupScrollbar();frames.shift()();assert.equal(measured,1);assert.equal(bar.style.display,'block');
for(let i=0;i<50;i++){box.scrollTop=i*4;listeners.scroll()}
assert.equal(frames.length,1,'Scroll burst schedules one display frame');assert.equal(measured,1,'Scroll events do not synchronously measure layout');
frames.shift()();assert.equal(measured,1,'Scrolling reuses track geometry');assert.equal(scrollReads,2,'One scroll-height read per frame');assert.equal(bar.value,'327');
listeners.resize();listeners.resize();assert.equal(frames.length,1);frames.shift()();assert.equal(measured,2,'Resize updates geometry once');
dialog.open=false;context.updatePopupScrollbar();frames.shift()();assert.equal(measured,2,'Closed popup does not measure geometry');assert.equal(bar.style.display,'none');
dialog.open=true;context.updatePopupScrollbar();frames.shift()();assert.equal(measured,3,'Reopen recalculates geometry');
bar.value='500';bar.oninput();assert.equal(box.scrollTop,300,'Dragging thumb updates active pane scroll position');listeners.scroll();frames.shift()();assert.equal(bar.value,'500');assert.equal(measured,3,'Thumb movement does not remeasure dialog geometry');
const contentMutation=mutations.find(m=>m.options.childList);assert(contentMutation,'Scrollable content must be observed separately from fixed pane dimensions');
contentHeight=400;box.scrollTop=0;contentMutation.fn();frames.shift()();assert.equal(bar.style.display,'none','Collapsed short content hides thumb even when pane dimensions stay fixed');
contentHeight=1600;for(let i=0;i<30;i++)contentMutation.fn();assert.equal(frames.length,1,'Content mutation bursts coalesce into one frame');frames.shift()();assert.equal(bar.style.display,'block','Expanded content restores thumb without needing a scroll event');assert.equal(measured,3,'Content changes reuse dialog geometry');
box.scrollTop=600;contentHeight=2000;listeners.load();frames.shift()();assert.equal(bar.value,'375','Loaded media updates scroll extent without a resize event');
dialog.open=false;contentMutation.fn();listeners.load();assert.equal(frames.length,0,'Hidden popup content changes schedule no frames');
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
async function detailControlLifecycle(){
 const timers=new Map(),writes=[];let id=0,failed=false,cleaned=0;
 const ctx=vm.createContext({activePopupCharts:new Set(),navigator:{clipboard:{writeText:async value=>{writes.push(value);if(failed)throw Error('denied');}}},clearTimeout:key=>timers.delete(key),setTimeout:fn=>{timers.set(++id,fn);return id;}});
 vm.runInContext(section('function cleanupDetailCharts','// Compare generated section markup'),ctx);
 const attrs=new Map(),classes=new Set(),button={isConnected:true,textContent:'Copy ID',classList:{add:c=>classes.add(c),remove:c=>classes.delete(c)},setAttribute:(k,v)=>attrs.set(k,v),removeAttribute:k=>attrs.delete(k)};
 await ctx.copyDetailPackage(button,'com.example.one');assert.equal(attrs.get('aria-label'),'Package name copied');assert.equal(button.textContent,'Copied!');
 timers.get(button.copyFeedbackTimer)();assert.equal(button.textContent,'Copy ID');assert(!attrs.has('aria-label'),'Reset lets visible Copy ID label become accessible name again');
 await ctx.copyDetailPackage(button,'com.example.two');const previousTimer=button.copyFeedbackTimer;failed=true;await ctx.copyDetailPackage(button,'com.example.two');
 assert(!timers.has(previousTimer),'Retry cancels old success feedback timer');assert.equal(button.textContent,'Copy unavailable');assert(!attrs.has('aria-label'),'Failed copy cannot retain the successful accessible label');assert(!classes.has('copied'));
 button.isConnected=false;failed=false;await ctx.copyDetailPackage(button,'com.example.three');assert.equal(button.textContent,'Copy unavailable','Closed/replaced control is not updated after asynchronous clipboard completion');
 const chart={chartCleanup(){cleaned++},querySelectorAll:()=>[]};ctx.cleanupDetailCharts(chart);ctx.cleanupDetailCharts({querySelectorAll:()=>[chart]});assert.equal(cleaned,2,'Cleanup covers chart roots and descendants before removing a section');
 console.log('Popup controls: clipboard feedback/accessibility, detached controls and chart cleanup passed');
}
detailControlLifecycle().catch(error=>{console.error(error);process.exitCode=1});
function retainedChartLifecycle(){
 const make=()=>({hidden:false,suspended:false,suspends:0,resumes:0,closest(){return this.hidden?{}:null},chartSuspend(){if(!this.suspended){this.suspended=true;this.suspends++}},chartResume(){if(this.suspended){this.suspended=false;this.resumes++}}});
 const a=make(),b=make(),document={visibilityState:'visible'};let current=a,attached=[a,b];
 const pane={contains:chart=>chart===current},dialog={open:true,querySelectorAll:()=>attached};
 const ctx=vm.createContext({document,$:id=>id==='detail'?dialog:pane});
 vm.runInContext(section('let activePopupCharts=','function cleanupDetailCharts'),ctx);
 ctx.syncPopupCharts();assert.equal(a.suspends,0);assert.equal(b.suspends,1,'Hidden retained pane is suspended');
 current=b;ctx.syncPopupCharts();assert.equal(a.suspends,1);assert.equal(b.resumes,1,'Cached view switch resumes retained chart');
 dialog.open=false;ctx.syncPopupCharts();assert.equal(b.suspends,2,'Popup close suspends active chart');
 dialog.open=true;ctx.syncPopupCharts();assert.equal(b.resumes,2,'Reopen resumes chart without remounting or discarding state');
 document.visibilityState='hidden';ctx.syncPopupCharts();assert.equal(b.suspends,3,'Background tab has no active chart observer');document.visibilityState='visible';ctx.syncPopupCharts();assert.equal(b.resumes,3);
 attached=[a];current=a;ctx.syncPopupCharts();assert.equal(b.suspends,4,'Detached cached view is suspended before dropping active reference');assert.equal(a.resumes,1);
 a.hidden=true;ctx.syncPopupCharts();assert.equal(a.suspends,2,'Explicitly hidden chart is suspended');a.hidden=false;ctx.syncPopupCharts();assert.equal(a.resumes,2);
 for(let i=0;i<20;i++)ctx.syncPopupCharts();assert.equal(a.resumes,2,'Ordinary content mutations do not repeatedly resume/render active chart');
 console.log('Popup charts: cached switching, close/reopen, visibility and detached-pane suspension passed');
}
retainedChartLifecycle();
