const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
(async()=>{
 const created=[];
 class Image {constructor(){this.naturalWidth=20;created.push(this);} removeAttribute(name){if(name==='src')this.src='';} async decode(){this.decoded=true;}}
 const ctx=vm.createContext({Image,Promise,Map});vm.runInContext(fs.readFileSync('host/site/screenshot-viewer.js','utf8')+'\nglobalThis.pool=screenshotImagePool;',ctx);
 const a=ctx.pool.load('https://one');assert.equal(a,ctx.pool.load('https://one'));assert.equal(created.length,1);await created[0].onload();assert.equal(await a,created[0]);assert.equal(created[0].decoding,'async');assert.equal(created[0].decoded,true);
 // URL replacements are distinct; entries are bounded across all retained viewers.
 const pending=[];for(let i=0;i<7;i++)pending.push(ctx.pool.load('https://new/'+i));
 assert.equal(await pending[0],null);assert.equal(created[1].src,'');assert.equal(created[1].onload,null);
 const before=created.length;ctx.pool.load('https://one');assert.equal(created.length,before+1);
 const bad=ctx.pool.load('https://bad'),badImage=created.at(-1);badImage.onerror();assert.equal(await bad,null);ctx.pool.load('https://bad');assert.notEqual(created.at(-1),badImage);
 console.log('Screenshot pool: bounded, URL-keyed, shared, async decoded, failed loads retry.');

 // Original glass backdrop restored at user request; media tests cover retained optimizations.
 const imageEvents={},lazyMutations=[],lazyFrames=new Map();let lazySequence=0;
 const observed=[],unobserved=[];let lazyIntersection;
 class LazyImage {constructor(){this.nodeType=1;this.isConnected=true;this.dataset={lazySrc:'https://image'};}matches(selector){return selector==='img'||selector==='img[data-lazy-src]';}querySelectorAll(){return [];}closest(){return null;}}
 const one=new LazyImage(),two=new LazyImage();
 const body={nodeType:1,matches:()=>false,querySelectorAll:()=>[one,two]};
 const lazyDocument={body,hidden:false,addEventListener:(type,fn)=>imageEvents[type]=fn,querySelector:()=>null};
 class LazyMutationObserver {constructor(fn){lazyMutations.push(fn);}observe(){}}
 class IntersectionObserver {constructor(fn){lazyIntersection=fn;}observe(img){observed.push(img);}unobserve(img){unobserved.push(img);}}
 const lazyContext=vm.createContext({document:lazyDocument,MutationObserver:LazyMutationObserver,IntersectionObserver,HTMLImageElement:LazyImage,getComputedStyle:()=>({visibility:'visible'}),requestAnimationFrame:fn=>{const id=++lazySequence;lazyFrames.set(id,fn);return id;},cancelAnimationFrame:id=>lazyFrames.delete(id)});
 vm.runInContext(fs.readFileSync('host/site/visible-images.js','utf8'),lazyContext);assert.equal(observed.length,2);
 lazyMutations[0]([{type:'childList',addedNodes:[],removedNodes:[{nodeType:3}]}]);assert.equal(lazyFrames.size,0);assert.equal(unobserved.length,0);
 one.isConnected=false;lazyMutations[0]([{type:'childList',addedNodes:[],removedNodes:[one]}]);assert.deepEqual(unobserved,[one]);assert.equal(lazyFrames.size,0);
 lazyMutations[0]([{type:'attributes',attributeName:'open',target:{matches:()=>false}}]);assert.equal(lazyFrames.size,1);
 lazyDocument.hidden=true;imageEvents.visibilitychange();assert.equal(lazyFrames.size,0);
 console.log('Lazy images: unrelated removals do not reobserve catalog, detached images release individually, hidden frames cancel.');

})().catch(error=>{console.error(error);process.exit(1);});
