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

 const mutations=[],events={},frames=new Map();let sequence=0,geometryReads=0;
 const style=()=>{const values=new Map();return {setProperty:(k,v)=>values.set(k,v),removeProperty:k=>values.delete(k),getPropertyValue:k=>values.get(k)||''};};
 const icon={complete:true,naturalWidth:32,currentSrc:'https://icon/one'};
 const pane={querySelector:selector=>selector==='.game-icon'?icon:null};
 const viewport={querySelector:()=>pane,addEventListener:(type,fn)=>events['viewport:'+type]=fn};
 const classes=new Set();const dialog={open:false,style:style(),classList:{contains:k=>classes.has(k),toggle:(k,v)=>v?classes.add(k):classes.delete(k)},prepend:()=>{},addEventListener:(type,fn)=>events['dialog:'+type]=fn};
 const document={hidden:false,getElementById:id=>id==='detail'?dialog:viewport,createElement:()=>({style:style(),setAttribute:()=>{},getBoundingClientRect:()=>{geometryReads++;throw Error('Geometry read');}}),addEventListener:(type,fn)=>events[type]=fn};
 class MutationObserver {constructor(fn){this.fn=fn;mutations.push(this);}observe(target){this.target=target;}}
 const frame=fn=>{const id=++sequence;frames.set(id,fn);return id;};const flush=()=>{for(const [id,fn]of [...frames]){frames.delete(id);fn();}};
 const backdrop=vm.createContext({document,MutationObserver,window:{addEventListener:()=>{}},requestAnimationFrame:frame,cancelAnimationFrame:id=>frames.delete(id)});
 vm.runInContext(fs.readFileSync('host/site/popup-backdrop.js','utf8'),backdrop);assert.equal(frames.size,0);
 dialog.open=true;mutations.find(o=>o.target===dialog).fn([]);assert.equal(frames.size,1);flush();assert.equal(geometryReads,0);assert.equal(dialog.style.getPropertyValue('--popup-icon-image'),'url("https://icon/one")');
 const subtree=mutations.find(o=>o.target===viewport);subtree.fn([{type:'childList',addedNodes:[{nodeType:3}],removedNodes:[]}]);assert.equal(frames.size,0);
 events['viewport:load']({target:{matches:()=>false}});assert.equal(frames.size,0);
 events['viewport:load']({target:{matches:()=>true}});assert.equal(frames.size,1);document.hidden=true;events.visibilitychange();assert.equal(frames.size,0);
 document.hidden=false;events.visibilitychange();assert.equal(frames.size,1);dialog.open=false;events['dialog:close']();assert.equal(frames.size,0);assert.equal(dialog.style.getPropertyValue('--popup-icon-image'),'');
 console.log('Backdrop: no geometry reads, ignores unrelated media/text changes, cancels hidden/closed frames.');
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
