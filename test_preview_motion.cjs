const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
function fixture(options={}){
 let next=0,fetches=0,pendingResolve=null;const timers=new Map(),intervals=new Map(),frames=new Map(),observers=[],listeners=new Map(),windowListeners=new Map(),images=[];
 class Element{
  constructor(tag='div'){this.tagName=tag.toUpperCase();this.children=[];this.hidden=false;this.open=false;this.isConnected=true;this.dataset={};this.style={setProperty(){}};this.classes=new Set();this.classList={add:(...v)=>v.forEach(x=>this.classes.add(x)),remove:(...v)=>v.forEach(x=>this.classes.delete(x))};this.events=new Map();}
  appendChild(n){this.children.push(n);n.parentNode=this;return n;}replaceChildren(...n){this.children=n;n.forEach(x=>x.parentNode=this);}contains(n){return n===this||this.children.some(x=>x.contains?.(n));}setAttribute(){}matches(){return false;}addEventListener(k,fn){this.events.set(k,fn);}querySelector(s){return this.children.find(x=>s.includes('previous')?x.className?.includes('preview-previous'):x.className?.includes('preview-next'));}closest(s){return s==='[data-preview-package]'&&this.dataset.previewPackage?this:null;}getBoundingClientRect(){return options.rect||{left:400,right:500,top:200,height:100};}remove(){this.isConnected=false;if(this.parentNode)this.parentNode.children=this.parentNode.children.filter(x=>x!==this);}get offsetWidth(){return 100;}
 }
 const detail=new Element('dialog'),results=new Element(),body=new Element(),target=new Element();target.dataset.previewPackage='com.example.game';
 const fine={matches:true,addEventListener(){}},motion={matches:false,addEventListener(){}};
 const document={body,hidden:false,activeElement:null,createElement(tag){const e=new Element(tag);if(tag==='img'){e.naturalWidth=options.imageWidth??200;e.naturalHeight=options.imageHeight??400;images.push(e);}return e;},getElementById:id=>id==='detail'?detail:id==='results'?results:null,addEventListener:(k,fn)=>listeners.set(k,fn)};
 const context={document,Node:Element,Image:class extends Element{},URL,matchMedia:q=>q.includes('reduced')?motion:fine,innerWidth:options.width||1200,innerHeight:options.height||900,
 setTimeout:(fn,ms)=>{const id=++next;timers.set(id,{fn,ms});return id;},clearTimeout:id=>timers.delete(id),setInterval:fn=>{const id=++next;intervals.set(id,fn);return id;},clearInterval:id=>intervals.delete(id),requestAnimationFrame:fn=>{const id=++next;frames.set(id,fn);return id;},cancelAnimationFrame:id=>frames.delete(id),addEventListener:(k,fn)=>windowListeners.set(k,fn),MutationObserver:class{constructor(fn){this.fn=fn;}observe(target){observers.push({target,fn:this.fn});}},loadingDots:()=>'',safeUrl:()=>true,gameDetailView:data=>({fields:data}),cachedGameDetails:()=>{fetches++;return context.pending?new Promise(resolve=>pendingResolve=resolve):Promise.resolve({screenshots:['https://example.com/1','https://example.com/2']});}};
 vm.runInNewContext(fs.readFileSync('host/site/card-preview.js','utf8'),context);
 const box=body.children[0],hover=()=>listeners.get('pointerover')({pointerType:'mouse',target}),runDelay=()=>{for(const[id,t]of timers)if(t.ms===280){timers.delete(id);t.fn();}},flush=async()=>{await Promise.resolve();await Promise.resolve();},load=()=>images.at(-1).onload(),modal=()=>{detail.open=true;observers.filter(o=>o.target===detail).forEach(o=>o.fn());};
 return{context,detail,document,motion,box,target,hover,runDelay,flush,load,modal,timers,intervals,frames,images,listeners,windowListeners,get fetches(){return fetches;},resolve:()=>pendingResolve({screenshots:['https://example.com/1','https://example.com/2']})};
}
(async()=>{
 const f=fixture();f.hover();f.runDelay();await f.flush();f.load();assert.equal(f.intervals.size,1,'visible hover starts carousel');
 [...f.intervals.values()][0]();f.load();assert.equal(f.frames.size,1);assert.ok([...f.timers.values()].some(x=>x.ms===500));
 f.modal();assert.equal(f.intervals.size,0,'keyboard modal open stops carousel');assert.equal(f.frames.size,0,'queued transition cancelled');assert.equal(f.timers.size,0,'transition cleanup timers cancelled');assert.equal(f.box.hidden,true);
 const count=f.fetches;f.hover();f.runDelay();await f.flush();assert.equal(f.fetches,count,'modal blocks new background preview fetch');
 const reduced=fixture();reduced.motion.matches=true;reduced.hover();reduced.runDelay();await reduced.flush();reduced.load();assert.equal(reduced.intervals.size,0,'reduced motion disables automatic slides');
 const next=reduced.box.children.find(x=>x.className?.includes('preview-next'));next.onclick({preventDefault(){},stopPropagation(){}});reduced.load();assert.equal(reduced.images.length,2,'manual navigation still available');assert.equal(reduced.intervals.size,0);
 const stale=fixture();stale.context.pending=true;stale.hover();stale.runDelay();stale.modal();stale.resolve();await stale.flush();assert.equal(stale.images.length,0,'late detail result cannot revive hidden preview');assert.equal(stale.box.hidden,true);
 const hidden=fixture();hidden.hover();hidden.runDelay();await hidden.flush();hidden.load();hidden.document.hidden=true;hidden.listeners.get('visibilitychange')();assert.equal(hidden.intervals.size,0);assert.equal(hidden.box.hidden,true);
 const unload=fixture();unload.hover();unload.runDelay();await unload.flush();unload.load();unload.windowListeners.get('pagehide')();assert.equal(unload.intervals.size,0);assert.equal(unload.box.hidden,true);
 for(const options of [
  {width:390,height:844,imageWidth:1600,imageHeight:900,rect:{left:140,right:240,top:220,height:100}},
  {width:600,height:400,imageWidth:1600,imageHeight:900,rect:{left:480,right:580,top:290,height:100}},
  {width:390,height:844,imageWidth:0,imageHeight:0,rect:{left:140,right:240,top:220,height:100}},
 ]){
  const narrow=fixture(options);narrow.hover();narrow.runDelay();await narrow.flush();narrow.load();
  const left=parseFloat(narrow.box.style.left),top=parseFloat(narrow.box.style.top),width=parseFloat(narrow.box.style.width),height=parseFloat(narrow.box.style.height);
  assert.ok(Number.isFinite(left+top+width+height),'image dimensions cannot produce NaN geometry');
  assert.ok(left>=12&&left+width<=options.width-12,'preview stays within both horizontal edges');
  assert.ok(top>=12&&top+height<=options.height-12,'preview stays within both vertical edges');
 }
 const pendingImage=fixture();pendingImage.hover();pendingImage.runDelay();await pendingImage.flush();
 const lateImage=pendingImage.images.at(-1);pendingImage.modal();lateImage.onload();
 assert.equal(pendingImage.box.hidden,true,'late image load cannot reopen modal-blocked preview');assert.equal(pendingImage.box.children.length,0);assert.equal(pendingImage.intervals.size,0);
 assert.match(fs.readFileSync('host/site/card-preview.css','utf8'),/\.card-hover-preview\{box-sizing:border-box;/,'viewport dimensions include preview padding and border');
 console.log('Preview motion lifecycle: modal/hidden/pagehide cancellation, reduced-motion/manual controls, stale async results PASS');
})().catch(error=>{console.error(error);process.exitCode=1;});
