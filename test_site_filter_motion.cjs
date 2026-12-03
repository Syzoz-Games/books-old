const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/navigation.js','utf8');
const marker='/* Keep the existing gradient unchanged while visible.';
const start=source.indexOf(marker);assert.ok(start>=0);
const end=source.indexOf('})();',start)+5;assert.ok(end>start);
const lifecycle=source.slice(start,end);
function fixture({hidden=false,original='',supported=true}={}){
 const events={},filters={style:{animationPlayState:original}};let callback,observes=0,disconnects=0;
 const document={hidden,getElementById:id=>id==='filters'?filters:null,addEventListener:(n,f)=>events[n]=f};
 const window={addEventListener:(n,f)=>events[n]=f};
 const context={document,window};
 if(supported)context.IntersectionObserver=class{constructor(fn){callback=fn;}observe(target){assert.equal(target,filters);observes++;}disconnect(){disconnects++;}};
 vm.runInNewContext(lifecycle,context);
 return {events,document,filters,get observes(){return observes;},get disconnects(){return disconnects;},intersection(value){callback([{target:filters,isIntersecting:value}]);}};
}
const f=fixture();assert.equal(f.filters.style.animationPlayState,'','Visible appearance must not be altered');
f.intersection(false);assert.equal(f.filters.style.animationPlayState,'paused');
f.intersection(true);assert.equal(f.filters.style.animationPlayState,'','Returning filter restores CSS animation, not forced running');
f.document.hidden=true;f.events.visibilitychange();assert.equal(f.filters.style.animationPlayState,'paused');
f.intersection(true);assert.equal(f.filters.style.animationPlayState,'paused');
f.document.hidden=false;f.events.visibilitychange();assert.equal(f.filters.style.animationPlayState,'');
f.events.pagehide();assert.equal(f.disconnects,1);assert.equal(f.filters.style.animationPlayState,'paused');
f.events.pageshow();assert.equal(f.observes,2);assert.equal(f.filters.style.animationPlayState,'');
f.events.pageshow();assert.equal(f.observes,2,'Repeated show must not duplicate observers');
const prior=fixture({original:'running'});prior.intersection(false);prior.intersection(true);assert.equal(prior.filters.style.animationPlayState,'running');
const hidden=fixture({hidden:true});assert.equal(hidden.filters.style.animationPlayState,'paused');
const unsupported=fixture({supported:false});assert.equal(unsupported.filters.style.animationPlayState,'');
console.log('Filter animation lifecycle: original visible style, offscreen/hidden pause, resume and BFCache cleanup pass.');
