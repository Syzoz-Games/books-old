const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
function cacheFixture(){
 let now=0,sequence=0;const requests=[],timers=new Map();
 const context=vm.createContext({Map,Date:{now:()=>now},AbortController,URLSearchParams,
  setTimeout:fn=>{const id=++sequence;timers.set(id,fn);return id;},clearTimeout:id=>timers.delete(id),
  fetch:(url,options)=>new Promise((resolve,reject)=>{
   const request={url,signal:options.signal,resolve:data=>resolve({ok:true,json:async()=>data}),reject};requests.push(request);
   options.signal.addEventListener('abort',()=>reject(new Error('Aborted')),{once:true});
  })});
 const source=fs.readFileSync('host/site/ad-networks.js','utf8').split('// One observer handles visibility')[0];
 vm.runInContext(source+'\nglobalThis.cache=adNetworkRequests;globalThis.pending=adNetworkPending;',context);
 return {context,requests,timers,advance:n=>now+=n,async load(packageName,status='ok'){const promise=context.loadAdNetworks(packageName);requests.at(-1).resolve({status,networks:[]});await promise;}};
}
(async()=>{
 const f=cacheFixture(),first=f.context.loadAdNetworks('com.shared');
 assert.equal(f.context.loadAdNetworks('com.shared'),first);assert.equal(f.requests.length,1,'Concurrent calls share one request');
 f.requests[0].resolve({status:'ok',networks:[]});await first;
 assert.equal(f.context.pending.size,0);assert.equal(f.timers.size,0);
 for(let i=0;i<31;i++)await f.load('com.cache.'+i);
 assert.equal(f.context.cache.size,32);
 assert.equal(f.context.loadAdNetworks('com.shared'),first,'Cache hit retains shared result');
 await f.load('com.new');assert.equal(f.context.cache.size,32);assert(f.context.cache.has('com.shared'),'Access promotes recent entry');assert(!f.context.cache.has('com.cache.0'),'Oldest response evicted');
 f.advance(300001);await f.load('com.after.expiry');assert.equal(f.context.cache.size,1,'Expired distinct responses are released');
 const pending=f.context.loadAdNetworks('com.pending'),request=f.requests.at(-1);
 for(let i=0;i<40;i++)await f.load('com.fill.'+i);
 assert.equal(f.context.cache.size,32);assert.equal(f.context.loadAdNetworks('com.pending'),pending,'Cache churn never loses pending deduplication');assert.equal(request.signal.aborted,false);
 request.resolve({status:'ok',networks:[]});await pending;assert.equal(f.context.pending.size,0);assert.equal(f.context.cache.size,32);
 const failed=f.context.loadAdNetworks('com.failed');const rejection=assert.rejects(failed,/Aborted/);
 for(const timeout of f.timers.values())timeout();await rejection;assert.equal(f.context.pending.size,0);assert(!f.context.cache.has('com.failed'));assert.equal(f.timers.size,0);
 await f.load('com.failed');assert(f.context.cache.has('com.failed'),'Failed requests can retry');
 await f.load('com.short','pending');f.advance(5001);const refresh=f.context.loadAdNetworks('com.short');f.requests.at(-1).resolve({status:'ok',networks:[]});await refresh;
 console.log('Ad networks: 32-entry LRU, expiry, active dedupe, cache churn, timeout release and retry pass.');

 const events={},frames=new Map(),writes=[];let deliver,frame=0,observations=0;
 const img={nodeType:1,isConnected:true,dataset:{lazySrc:'https://example/image',lazySrcset:'https://example/large 2x',lazySizes:'100vw'},closest:()=>null,matches:()=>true,
  set sizes(v){writes.push(['sizes',v]);},set srcset(v){writes.push(['srcset',v]);},set src(v){writes.push(['src',v]);}};
 const document={hidden:true,body:{nodeType:1,matches:()=>false,querySelectorAll:()=>[img]},querySelector:()=>null,addEventListener:(name,fn)=>events[name]=fn};
 const lazy=vm.createContext({document,Set,HTMLImageElement:class{},getComputedStyle:()=>({visibility:'visible'}),
  IntersectionObserver:class{constructor(fn){deliver=fn;}observe(){observations++;}unobserve(){}},MutationObserver:class{observe(){}},
  requestAnimationFrame:fn=>{const id=++frame;frames.set(id,fn);return id;},cancelAnimationFrame:id=>frames.delete(id)});
 vm.runInContext(fs.readFileSync('host/site/visible-images.js','utf8'),lazy);
 const entry={target:img,isIntersecting:true,intersectionRect:{width:100,height:100}};
 deliver([entry]);assert.equal(writes.length,0);assert.equal(img.dataset.lazySrc,'https://example/image','Hidden callback preserves inert pending URL');
 document.hidden=false;events.visibilitychange();assert.equal(frames.size,1);for(const fn of frames.values())fn();frames.clear();assert.equal(observations,2,'Visible resume reobserves pending image');
 deliver([entry]);assert.deepEqual(writes.map(x=>x[0]),['sizes','srcset','src']);assert.equal(img.dataset.lazySrc,undefined);
 console.log('Lazy images: hidden callbacks start no image requests; visible resume retains responsive ordering.');
})().catch(error=>{console.error(error);process.exit(1);});
