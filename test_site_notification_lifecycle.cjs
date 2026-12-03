const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/store-notifications.js','utf8');
const start=source.indexOf(' let pageActive=true;');assert.ok(start>0);
const lifecycle=source.slice(start,source.lastIndexOf('})();'));
function fixture(hidden=false){
 const handlers={},timers=new Map();let next=0,loads=0,gate=null;
 const document={hidden,addEventListener:(name,fn)=>handlers[name]=fn};
 const window={addEventListener:(name,fn)=>handlers[name]=fn};
 const context={document,window,timer:0,clearTimeout:id=>timers.delete(id),setTimeout:(fn,ms)=>{assert.equal(ms,60000);const id=++next;timers.set(id,fn);return id;},load:()=>{loads++;return gate||Promise.resolve();}};
 vm.runInNewContext(lifecycle,context);
 return {document,timers,handlers,get loads(){return loads;},set gate(value){gate=value;},async tick(){assert.equal(timers.size,1);const [id,fn]=timers.entries().next().value;timers.delete(id);await fn();}};
}
(async()=>{
 const hidden=fixture(true);assert.equal(hidden.loads,0);assert.equal(hidden.timers.size,0);
 hidden.document.hidden=false;hidden.handlers.visibilitychange();assert.equal(hidden.loads,1);assert.equal(hidden.timers.size,1);
 const f=fixture();assert.equal(f.loads,1);assert.equal(f.timers.size,1);
 f.handlers.pageshow();assert.equal(f.loads,1,'Initial pageshow must not duplicate initial load');
 await f.tick();assert.equal(f.loads,2);assert.equal(f.timers.size,1);
 f.document.hidden=true;f.handlers.visibilitychange();assert.equal(f.timers.size,0);
 f.document.hidden=false;f.handlers.visibilitychange();assert.equal(f.loads,3);assert.equal(f.timers.size,1);
 f.handlers.pagehide();assert.equal(f.timers.size,0);
 f.handlers.visibilitychange();assert.equal(f.loads,3,'Hidden-page visibility events must not restart work');
 f.handlers.pageshow();assert.equal(f.loads,4);assert.equal(f.timers.size,1);
 f.handlers.pageshow();assert.equal(f.loads,4);assert.equal(f.timers.size,1);
 let release;f.gate=new Promise(resolve=>release=resolve);const polling=f.tick();
 f.document.hidden=true;f.handlers.visibilitychange();release();await polling;
 assert.equal(f.timers.size,0,'An in-flight read finishing after hide must not revive polling');
 f.gate=null;f.document.hidden=false;f.handlers.visibilitychange();assert.equal(f.timers.size,1);
 console.log('Notifications lifecycle: hidden startup, timer sleep, visible resume, pagehide/BFCache resume and in-flight hide pass.');
})().catch(error=>{console.error(error);process.exitCode=1;});
