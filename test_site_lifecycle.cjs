const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync('host/site/app.js','utf8');
function section(start,end){return source.slice(source.indexOf(start),source.indexOf(end,source.indexOf(start)));}
async function main(){
 const requestContext=vm.createContext({AbortController,setTimeout,clearTimeout,Error,location:{replace(){throw Error('unexpected redirect')}}});
 vm.runInContext(section('async function readCatalogResponse','async function api'),requestContext);
 requestContext.fetch=async()=>({status:200,json:async()=>({ok:true})});
 assert.equal((await requestContext.readCatalogResponse('/test',{},100)).data.ok,true);
 requestContext.fetch=async(url,{signal})=>({status:200,json:()=>new Promise((resolve,reject)=>signal.addEventListener('abort',()=>reject(new DOMException('abort','AbortError')),{once:true}))});
 await assert.rejects(requestContext.readCatalogResponse('/slow-body',{},5),/too long/);
 const caller=new AbortController();
 const cancelled=requestContext.readCatalogResponse('/cancelled',{signal:caller.signal},100);
 await new Promise(resolve=>setTimeout(resolve,1));caller.abort();
 await assert.rejects(cancelled,error=>error.name==='AbortError');

 let apiCalls=0,generationChecks=0;
 const details=vm.createContext({Date,DOMException,Error,JSON,sessionStorage:{getItem:()=>null},
   detailMemory:new Map(),detailPending:new Map(),catalogCacheEpoch:1,catalogGeneration:'v2:1',detailCacheScope:'user',DETAIL_TTL:300000,
   detailCatalogRevision:()=>'',withKnownCardMetrics:data=>data,syncDetailCatalogRow(){},saveGameDetailCache(){},
   ensureCatalogGeneration:async()=>{generationChecks++},api:async()=>{apiCalls++;return {package:'game.one'}}});
 vm.runInContext(section('async function cachedGameDetails','function detailIdentity'),details);
 await details.cachedGameDetails('game.one');
 assert.equal(apiCalls,1);assert.equal(generationChecks,0,'Uncached detail should not serialize a generation HTTP round trip');
 details.detailMemory.set('syzoz-detail:v8:user:v2:1:game.one',{saved:Date.now(),revision:'',data:{package:'game.one'}});
 await details.cachedGameDetails('game.one');
 assert.equal(apiCalls,1);assert.equal(generationChecks,1,'Cache hit still verifies current generation');
 details.ensureCatalogGeneration=async()=>{generationChecks++;details.catalogGeneration='v2:2'};
 await details.cachedGameDetails('game.one');assert.equal(apiCalls,2,'Generation change fetches a current detail');

 const checked=new Map();let observed=0;
 const cards=vm.createContext({Date,checkedMetrics:checked,metricsTargets:new Map(),visibleMetrics:new Set(),metricsObserver:{observe(){observed++},unobserve(){}},games:[]});
 vm.runInContext(section('function observeCardMetrics','function paintCardMetrics'),cards);
 const game={package:'game.unknown',platform:'mobile',rating:null,release_ts:null};
 checked.set(game.package,{time:Date.now(),row:game});
 cards.observeCardMetrics({contains:()=>false,querySelectorAll:()=>[{dataset:{}}]},[game]);
 assert.equal(observed,0,'Canonical page result should not immediately trigger a duplicate metrics read');
 checked.clear();cards.observeCardMetrics({contains:()=>false,querySelectorAll:()=>[{dataset:{}}]},[game]);assert.equal(observed,1);
 assert(!section('async function updateCardMetrics','document.addEventListener(\'catalog-cache-reset\'').includes('refreshCardMetrics('),'Visible metrics must not schedule provider refreshes');
 // An on-demand detail refresh updates the visible model and cached pages,
 // preserves missing values, accepts zero, and excludes nested provider blobs.
 const visible={package:'game.one',version:'1',rating:4,installs:10,icon:'saved'};
 const cached={...visible};let paints=0;
 const sync=vm.createContext({Date,JSON,Object,games:[visible],catalogMemory:new Map([['page',{data:{games:[cached]}}]]),checkedMetrics:new Map(),$:()=>({querySelectorAll:()=>[]}),observeCardMetrics(){paints++}});
 vm.runInContext(section('function syncDetailCatalogRow','function saveGameDetailCache'),sync);
 sync.syncDetailCatalogRow({package:'game.one',version:'2',rating:0,installs:0,icon:null,play:{rating:5}});
 assert.equal(visible.version,'2');assert.equal(cached.version,'2');assert.equal(visible.rating,0);assert.equal(visible.installs,0);assert.equal(visible.icon,'saved');assert.equal(visible.play,undefined);assert.equal(paints,1);
 sync.syncDetailCatalogRow({package:'game.one',version:'2'});assert.equal(paints,1,'Unchanged data must not repaint or reload');
 console.log('site lifecycle: timeout/body/cancel, detail generation, canonical metrics reuse passed');
}
main().catch(error=>{console.error(error);process.exitCode=1});
