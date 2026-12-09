const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/portal/assets/pipeline-panel.js','utf8');
const {safeRunUrl,stageModel,stageState,deliveryModel}=require('./host/portal/assets/pipeline-panel.js');
assert.equal(safeRunUrl('javascript:alert(1)'),null);
assert.equal(safeRunUrl('https://github.com.evil.test/Syzoz-Games/books-old/actions/runs/1'),null);
assert.equal(safeRunUrl('https://x:y@github.com/Syzoz-Games/books-old/actions/runs/1'),null);
assert.equal(safeRunUrl('https://github.com/Syzoz-Games/books-old/actions/runs/47'),'https://github.com/Syzoz-Games/books-old/actions/runs/47');
assert.equal(stageState({state:'running'},true),'paused');assert.equal(stageState({state:'done'},true),'complete');
assert.deepEqual(stageModel('index',{state:'running',pending_items:134842,search_pending:0,growth_pending:134842},false).metrics,[['Pending index items','134,842'],['Stage','Updating install growth']]);
assert.equal(stageModel('index',{state:'running',search_pending:2,growth_pending:5},false).metrics[1][1],'Updating search');
assert.equal(stageModel('google_play',{state:'pending',discovery:{pages_total:null,pages_done:0}},false).progress,null);
assert.equal(stageModel('google_play',{state:'running',refresh:{ids_scanned:100000,max_game_id:1500000}},false).metrics.find(r=>r[0]==='Refresh assignments')[1],'Preparing');
assert(!stageModel('google_play',{state:'running',refresh:{ids_scanned:100000,max_game_id:1500000}},false).metrics.some(r=>r[1]==='100,000'));
assert(!stageModel('steam',{state:'running',owners:{state:'pending'},rankings:{completed:3,total:3}},false).metrics.some(row=>row[0]==='Owner estimates'));
const delivery={mode:'artifact',collectors:{expected:60,assigned:60,received:12,queued:7,applying:1,applied:4,awaiting_results:48},ranking_result:{expected:1,received:1,queued:1,applying:0,applied:0}};
assert.deepEqual(deliveryModel({delivery}).metrics,[['Uploads detected','12'],['Waiting to save','7'],['Partly saved','1'],['Saved','4']]);
assert.deepEqual(deliveryModel({delivery}).progress,{value:4,max:60});
assert.equal(deliveryModel({delivery}).caption,'4 / 60 collector results saved');
assert.equal(deliveryModel({delivery}).rankingNote,'Ranking results received; waiting to save.');
assert.equal(deliveryModel({delivery:{mode:'legacy',collectors:null}}),null);
const unknownDelivery={...delivery,collectors:{expected:60,assigned:60,received:null,queued:null,applying:0,applied:0,awaiting_results:null},ranking_result:null};
assert.equal(deliveryModel({delivery:unknownDelivery}).metrics[0][1],'—','unknown uploads are never shown as zero');
assert.equal(deliveryModel({delivery:unknownDelivery}).metrics[1][1],'—','unknown queue is never shown as zero');
assert.match(deliveryModel({delivery:unknownDelivery}).waiting,/Waiting for the server/);
assert.equal(deliveryModel({delivery:unknownDelivery}).observation,'Upload status has not been checked yet.');
assert.match(deliveryModel({delivery:{...delivery,observed_at:1796310000}}).observation,/^Uploads checked .+ UTC\.$/);
assert(!stageModel('google_play',{state:'running',refresh:{batches_pending:5000}},false).metrics.some(r=>r[0]==='Batches in flight'),'reserved assignments are not presented as active work');
const view=fs.readFileSync('host/portal/app/sync-view.html','utf8');
assert.match(view,/Sitemaps saved/);assert(!view.includes('owner estimates'));
class Element{
 constructor(){this.dataset={};this.textContent='';this.hidden=false;this.disabled=false;this.listeners={};this.children=[];this.parts={};}
 get textContent(){return this.text||'';}set textContent(value){this.text=value;this.textWrites=(this.textWrites||0)+1;}
 addEventListener(n,f){this.listeners[n]=f;}replaceChildren(...x){this.children=x;}append(...x){this.children.push(...x);}querySelector(s){return this.parts[s]??=new Element();}
}
function fixture(){
 const elements={},document={hidden:false,documentElement:new Element(),listeners:{},getElementById(id){return elements[id]??=new Element();},querySelector(){return {content:'fixture-csrf'};},createElement(){return new Element();},addEventListener(n,f){this.listeners[n]=f;}};
 const window={listeners:{},frameElement:{style:{}},parent:{document:{documentElement:new Element()}},addEventListener(n,f){(this.listeners[n]??=[]).push(f);}};
 const panel={getBoundingClientRect:()=>({height:500})};document.querySelector=selector=>selector==='.pipeline-panel'?panel:{content:'fixture-csrf'};
 const timers=new Map(),requests=[],observers=[];let next=1;
 class Observer{constructor(){this.connected=false;observers.push(this);}observe(){this.connected=true;}disconnect(){this.connected=false;}}
 const context={document,window,Intl,URL,Date,Number,Error,AbortController,MutationObserver:Observer,ResizeObserver:Observer,setTimeout(fn,ms){const id=next++;timers.set(id,{fn,ms});return id;},clearTimeout(id){timers.delete(id);},fetch(url,options){return new Promise((resolve,reject)=>requests.push({url,options,resolve,reject}));}};
 vm.runInNewContext(source,context);return {elements,document,window,timers,requests,observers};
}
const status=(paused=false,id=47)=>({schema:2,paused,csrf:'fresh-csrf',checked_at:1796310000,cycle:{id,state:'play'},controller:{state:'running'},stages:{google_play:{state:'running',discovery:{pages_total:80,pages_done:2,identities_processed:90},refresh:{batches_done:0,batches_pending:0,ids_scanned:0},deferred_observations:0},steam:{state:'pending'},index:{state:'pending'}}});
const flush=()=>new Promise(resolve=>setImmediate(resolve));
async function respond(r,data,ok=true,statusCode=200){r.resolve({ok,status:statusCode,json:async()=>data});await flush();}
(async()=>{
 const f=fixture();assert.equal(f.requests.length,1);assert.equal(f.requests[0].url,'sync-data.php');assert.equal(f.requests[0].options.method,undefined);assert(f.elements['pipeline-toggle'].disabled);
 f.elements['pipeline-refresh'].listeners.click();assert.equal(f.requests.length,1,'no overlapping polling');
 await respond(f.requests[0],status());assert.equal(f.elements['pipeline-cycle'].textContent,'Cycle 47');assert(!f.elements['pipeline-toggle'].disabled);
 assert([...f.timers.values()].some(t=>t.ms===10000));
 f.elements['pipeline-refresh'].listeners.click();const stale=f.requests[1];
 f.document.hidden=true;f.document.listeners.visibilitychange();assert(stale.options.signal.aborted);assert.equal(f.timers.size,1,'only aborted request timeout remains until finally');
 f.document.hidden=false;f.document.listeners.visibilitychange();const current=f.requests[2];await respond(current,status(false,48));await respond(stale,status(false,1));assert.equal(f.elements['pipeline-cycle'].textContent,'Cycle 48','stale response never replaces newer status');
 f.elements['pipeline-toggle'].listeners.click();const action=f.requests[3];assert.equal(action.options.method,'POST');assert.deepEqual(JSON.parse(action.options.body),{action:'pause'});assert.equal(action.options.headers['X-CSRF-Token'],'fresh-csrf');assert(f.elements['pipeline-toggle'].disabled);
 f.elements['pipeline-toggle'].listeners.click();assert.equal(f.requests.length,4,'pending command cannot duplicate');
 await respond(action,status(true,48));assert.equal(f.elements['pipeline-state'].textContent,'Paused');assert.equal(f.elements['pipeline-toggle'].textContent,'Resume pipeline');assert.match(f.elements['pipeline-feedback'].textContent,/not cancelled/);
 f.elements['pipeline-refresh'].listeners.click();const bad=f.requests[4];await respond(bad,{error:'fixture unavailable'},false,503);assert.equal(f.elements['pipeline-cycle'].textContent,'Cycle 48');assert.match(f.elements['pipeline-error'].textContent,/last received status/);
 f.elements['pipeline-refresh'].listeners.click();const timeout=f.requests[5];[...f.timers.values()].find(t=>t.ms===15000).fn();assert(timeout.options.signal.aborted);timeout.reject(new Error('aborted'));await flush();assert.match(f.elements['pipeline-error'].textContent,/timed out/);
 f.elements['pipeline-refresh'].listeners.click();const late=f.requests[6];f.window.listeners.pagehide.forEach(fn=>fn());assert(late.options.signal.aborted);await respond(late,status(false,99));assert.equal(f.elements['pipeline-cycle'].textContent,'Cycle 48');assert(![...f.timers.values()].some(t=>t.ms===10000),'no polling after page unload');
 assert(f.observers.every(observer=>!observer.connected),'embedded observers stop on pagehide');
 f.window.parent.document.documentElement.dataset.theme='light';
 f.window.listeners.pageshow.forEach(fn=>fn({persisted:true}));assert.equal(f.requests.length,8,'BFCache restore refreshes status once');
 assert(f.observers.every(observer=>observer.connected),'embedded observers resume');assert.equal(f.document.documentElement.dataset.theme,'light');assert.equal(f.window.frameElement.style.height,'502px');
 const linked=status(false,49);linked.stages.google_play.run={url:'https://github.com/Syzoz-Games/books-old/actions/runs/47'};
 await respond(f.requests[7],linked);const run=f.elements['pipeline-google_play'].parts['.pipeline-run'],link=run.children[0];
 linked.stages.google_play.delivery=delivery;
 const liveWrites=f.elements['pipeline-state'].textWrites;
 f.elements['pipeline-refresh'].listeners.click();await respond(f.requests[8],linked);assert.equal(run.children[0],link,'unchanged GitHub run retains focused DOM node');assert.equal(f.elements['pipeline-state'].textWrites,liveWrites,'unchanged live status is not announced every poll');
 const deliveryNode=f.elements['pipeline-google_play'].parts['.pipeline-delivery'];assert(!deliveryNode.hidden);assert.equal(deliveryNode.parts['.pipeline-delivery-caption'].textContent,'4 / 60 collector results saved');assert.equal(deliveryNode.parts.progress.value,4);assert.equal(deliveryNode.parts.progress.max,60);
 f.window.listeners.pagehide.forEach(fn=>fn());assert(f.observers.every(observer=>!observer.connected),'observers stop on subsequent BFCache leave');
 assert(!/play-history|play-discovery|steam-rankings|CatalogSyncControl|action:['"]reset/.test(source),'no legacy endpoints or reset');
 console.log('Portal UI: safe links, null progress, paused state, bounded polling, hidden abort, stale fencing, explicit CSRF commands, errors, timeout and disposal passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
