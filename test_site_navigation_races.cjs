const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/app.js','utf8');
function section(start,end){const a=source.indexOf(start),b=source.indexOf(end,a);assert(a>=0&&b>a,'Source boundary changed');return source.slice(a,b);}
function deferred(){let resolve,reject;const promise=new Promise((a,b)=>{resolve=a;reject=b});return {promise,resolve,reject};}
function navigation(){
 const nodes={count:{innerHTML:'',textContent:''},results:{innerHTML:'saved rows',attributes:{},setAttribute(k,v){this.attributes[k]=v}},search:{value:''}};
 const requests=[],painted=[],classes=new Set(),cancelledTimers=[];
 const context=vm.createContext({generation:0,busy:false,searchTimer:42,clearTimeout:id=>cancelledTimers.push(id),document:{body:{classList:{add:c=>classes.add(c),remove:c=>classes.delete(c)}}},$:id=>nodes[id],catalogParams:page=>({page}),loadingDots:text=>text,esc:text=>text,applyCatalog:data=>{painted.push(data.page);nodes.results.innerHTML='page '+data.page},cachedCatalog:params=>{const d=deferred();requests.push({...d,page:params.page});return d.promise}});
 vm.runInContext(section('async function load(','// Paging keeps the current result set'),context);
 return {context,nodes,requests,painted,classes,cancelledTimers};
}
async function main(){
 const first=navigation();const old=first.context.load(1),current=first.context.load(2);
 assert.equal(first.cancelledTimers[0],42,'An immediate filter/submit load cancels the pending search debounce');assert.equal(first.context.searchTimer,null,'A later search event owns a fresh timer');
 first.requests[1].resolve({page:2});await current;first.requests[0].resolve({page:1});await old;
 assert.deepEqual(first.painted,[2]);assert.equal(first.nodes.results.innerHTML,'page 2');assert.equal(first.context.busy,false);assert.equal(first.nodes.results.attributes['aria-busy'],'false');assert(!first.classes.has('catalog-loading'));
 const second=navigation();const stale=second.context.load(1),fresh=second.context.load(2);
 second.requests[1].resolve({page:2});await fresh;second.requests[0].reject(Error('old request failed'));await stale;
 assert.deepEqual(second.painted,[2]);assert.equal(second.nodes.results.innerHTML,'page 2');assert.notEqual(second.nodes.count.textContent,'Unable to load games');
 const third=navigation();const fail=third.context.load(3);third.requests[0].reject(Error('current failure'));await fail;
 assert(third.nodes.results.innerHTML.includes('current failure'));assert.equal(third.nodes.count.textContent,'Unable to load games');assert.equal(third.context.busy,false);
 let calls=0;const pending=[];
 const cache=vm.createContext({Date,URLSearchParams,AbortController,DOMException,catalogGeneration:'v2:20',catalogCacheEpoch:1,detailCacheScope:'user',catalogMemory:new Map(),catalogPending:new Map(),catalogController:null,activeCatalogKey:'',ensureCatalogGeneration:async()=>{},api:(_action,params,_method,options)=>{calls++;const d=deferred();options.signal.addEventListener('abort',()=>d.reject(new DOMException('cancelled','AbortError')),{once:true});pending.push({...d,params,signal:options.signal});return d.promise}});
 vm.runInContext(section('function catalogGenerationToken','function observeCatalogGeneration'),cache);
 vm.runInContext(section('function catalogCacheKey','function rememberCatalogPlatform'),cache);
 vm.runInContext(section('async function cachedCatalog','async function load'),cache);
 const a=cache.cachedCatalog({q:'old'}),b=cache.cachedCatalog({q:'old'});const cancelledA=assert.rejects(a,e=>e.name==='AbortError'),cancelledB=assert.rejects(b,e=>e.name==='AbortError');
 assert.equal(calls,1,'Concurrent identical requests share one network operation');
 const c=cache.cachedCatalog({q:'new'});assert.equal(calls,2);assert.equal(pending[0].signal.aborted,true,'Changing the query aborts the old request');
 pending[1].resolve({catalog_generation:'v2:20',games:[]});await c;await cancelledA;await cancelledB;
 assert.equal(cache.catalogPending.size,0);assert.equal(cache.catalogController,null);assert(cache.catalogMemory.has('user:v2:20:q=new'));assert(!cache.catalogMemory.has('user:v2:20:q=old'));
 console.log('Site navigation races: stale success/error isolation, current errors, pending dedupe and cancellation passed');
}
main().catch(e=>{console.error(e);process.exitCode=1});
