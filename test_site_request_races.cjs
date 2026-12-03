const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/app.js','utf8');
const section=(start,end)=>source.slice(source.indexOf(start),source.indexOf(end,source.indexOf(start)));
async function main(){
 const changes=vm.createContext({catalogGeneration:'v2:10',catalogMemory:new Map([['old',{}]]),detailMemory:new Map([['old',{}]]),localStorage:{setItem(){}},catalogGenerationStorageKey:'test',BigInt,clearDetailCache(){throw Error('Ordinary update reset visible data')},generation:4,detailGeneration:7,busy:true,games:[{package:'saved.game'}]});
 vm.runInContext(section('function catalogGenerationToken','function ensureCatalogGeneration'),changes);
 assert.equal(changes.observeCatalogGeneration('v2:11'),false);assert.equal(changes.catalogGeneration,'v2:11');assert.equal(changes.games.length,1);assert.equal(changes.busy,true);assert.equal(changes.generation,4);assert.equal(changes.detailGeneration,7);
 assert.equal(changes.observeCatalogGeneration('v2:9'),false);assert.equal(changes.catalogGeneration,'v2:11');

 let calls=0;
 const listing=vm.createContext({Date,URLSearchParams,AbortController,DOMException,catalogGeneration:'v2:10',catalogCacheEpoch:1,detailCacheScope:'user',catalogMemory:new Map(),catalogPending:new Map(),catalogController:null,activeCatalogKey:'',ensureCatalogGeneration:async()=>{},api:async()=>{calls++;listing.catalogGeneration='v2:11';return {catalog_generation:'v2:11',games:[]}}});
 vm.runInContext(section('function catalogGenerationToken','function observeCatalogGeneration'),listing);
 vm.runInContext(section('function catalogCacheKey','function rememberCatalogPlatform'),listing);
 vm.runInContext(section('async function cachedCatalog','async function load'),listing);
 await listing.cachedCatalog({page:1});assert(listing.catalogMemory.has('user:v2:11:page=1'));assert(!listing.catalogMemory.has('user:v2:10:page=1'));
 await listing.cachedCatalog({page:1});assert.equal(calls,1,'Current response should serve immediate repeated page without another read');
 listing.api=async()=>{listing.catalogGeneration='v2:13';return {catalog_generation:'v2:12',games:[]}};
 await listing.cachedCatalog({page:2});assert(!listing.catalogMemory.has('user:v2:13:page=2'),'Late response must not be cached as a newer snapshot');

 const old={package:'saved.game',rating:4.7,rating_count:99,rating_source:'old',rating_scope:'US',installs:100,release_ts:123};
 const metrics=vm.createContext({Object,games:[old],checkedMetrics:new Map([[old.package,{row:old}]])});
 vm.runInContext(section('function withKnownCardMetrics','function syncDetailCatalogRow'),metrics);
 const fresh=metrics.withKnownCardMetrics({package:old.package,rating:null,rating_count:0,rating_source:null,rating_scope:null,installs:null,release_ts:null});
 assert.equal(fresh.rating,null);assert.equal(fresh.rating_count,0);assert.equal(fresh.installs,null);assert.equal(fresh.release_ts,null);
 const missing=metrics.withKnownCardMetrics({package:old.package});assert.equal(missing.rating,4.7);assert.equal(missing.installs,100);
 const sync=vm.createContext({Date,JSON,Object,games:[old],catalogMemory:new Map(),checkedMetrics:new Map(),$:()=>({querySelectorAll:()=>[]}),observeCardMetrics(){}});
 vm.runInContext(section('function syncDetailCatalogRow','function saveGameDetailCache'),sync);sync.syncDetailCatalogRow(fresh);assert.equal(old.rating,null);assert.equal(old.rating_count,0);assert.equal(old.rating_source,null);

 const details=vm.createContext({Date,JSON,detailMemory:new Map(),DETAIL_TTL:300000,sessionStorage:{setItem(){},removeItem(){}},catalogGeneration:'v2:11',detailCacheScope:'user'});
 vm.runInContext(section('function catalogGenerationToken','function observeCatalogGeneration'),details);
 vm.runInContext(section('function saveGameDetailCache','async function cachedGameDetails'),details);
 details.saveGameDetailCache('syzoz-detail:v8:user:v2:10:saved.game','',{package:'saved.game',catalog_generation:'v2:11'});
 assert(details.detailMemory.has('syzoz-detail:v8:user:v2:11:saved.game'));
 details.saveGameDetailCache('old','',{package:'older.game',catalog_generation:'v2:9'});assert.equal(details.detailMemory.size,1);
 console.log('Site request races: ordinary writes keep results; response cache revision; late responses; explicit zero-review clear passed');
}
main().catch(e=>{console.error(e);process.exitCode=1});
