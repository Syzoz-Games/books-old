const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/store-notifications.js','utf8');
const start=source.indexOf(' function closeForNavigation()'),end=source.indexOf(' window.storeNotifications=');
assert.ok(start>0&&end>start);
const app=fs.readFileSync('host/site/app.js','utf8'),detailStart=app.indexOf('async function showDetail('),detailEnd=app.indexOf(' // A provider refresh belongs',detailStart);
assert.ok(detailStart>0&&detailEnd>detailStart);
function fixture(){
 const handlers={},documentHandlers={},attributes={},closes=[],details=[],stores=[],errors=[],seeds=[];let focus=0,changes=0,shown=0,cartClosed=0,accountHidden=false,release,reject;
 const gameDialog={querySelector:()=>null,classList:{add(){}},open:false},pane={innerHTML:'',scrollTop:1};
 const context={navigationId:0,readFailure:'',opened:true,mutating:false,requestId:0,pending:false,tab:'all',items:[{id:1,package:'com.example.one',title:'Off-page game',platform:'mobile',icon:'https://example.com/icon.png',developer:'Example',read_at:null}],next:null,
  data:{stores:[{id:2,seed:'com.example.two',platform:'mobile',developer:'Example'}]},
  document:{getElementById:id=>id==='cart-dialog'?{close(){cartClosed++;}}:id==='account-menu'?{classList:{add(){accountHidden=true;}}}:id==='account-toggle'?{setAttribute(){}}:null,addEventListener:(type,fn)=>documentHandlers[type]=fn},trigger:{contains:target=>target===context.trigger||target.inside==='trigger',setAttribute(k,v){attributes[k]=v;},focus(){focus++;}},
  dialog:{open:true,contains:target=>target===context.dialog||target.inside==='dialog',show(){shown++;this.open=true;},close(){if(!this.open)return;this.open=false;closes.push(handlers.close);},setAttribute(){},addEventListener:(type,fn)=>handlers[type]=fn},
  render(){},sync(){},request:async()=>({items:context.items,stores:context.data.stores,next_before:null}),showError(message){errors.push(message);},
  games:[],detailRefreshController:null,detailGeneration:0,$:id=>id==='detail'?gameDialog:pane,
  cleanupDetailCharts(){},detailPlaceholder:g=>g.title,openGameDialog(d){d.open=true;details.push(seeds.at(-1).package);},syncPopupCharts(){},
  window:{developerStore:{findGame:()=>null,gameOpening:async g=>{seeds.push(g);return false;},entered(){},openStore:async p=>stores.push(p)}},
  change:async()=>{changes++;context.mutating=true;try{return await new Promise((resolve,fail)=>{release=resolve;reject=fail;});}finally{context.mutating=false;}}
 };
 // Exercise the actual detail resolver and opening path, not a showDetail mock.
 // The authoritative detail network/render phase is covered by separate suites.
 vm.runInNewContext(app.slice(detailStart,detailEnd)+'\n}',context);
 vm.runInNewContext(source.slice(source.indexOf(' async function load('),source.indexOf(' async function change(')),context);
 vm.runInNewContext(source.slice(start,end),context);
 const click=dataset=>{
  const button={dataset,hasAttribute:name=>Object.hasOwn(dataset,name.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase()))};
  return handlers.click({target:{closest:()=>button}});
 };
 return {context,documentHandlers,attributes,details,stores,errors,seeds,click,get shown(){return shown;},get cartClosed(){return cartClosed;},get accountHidden(){return accountHidden;},get changes(){return changes;},get focus(){return focus;},resolve(value=true){release(value);},reject(error){reject(error);},flushClose(){while(closes.length)closes.shift()();}};
}
const flush=async()=>{await Promise.resolve();await Promise.resolve();await Promise.resolve();};
(async()=>{
 let f=fixture();await f.click({openNotice:'1'});assert.deepEqual(f.details,['com.example.one'],'Off-page game opens before read POST resolves');assert.equal(f.changes,1);assert.equal(f.context.mutating,true);assert.equal(f.seeds[0].id,undefined,'Notification ID must not become game ID');assert.equal(f.seeds[0].title,'Off-page game');f.flushClose();assert.equal(f.focus,0,'Queued close must not steal focus from game dialog');f.resolve();await flush();assert.equal(f.details.length,1);
 f=fixture();await f.click({openNotice:'1'});f.reject(Error('Server unavailable'));await flush();assert.deepEqual(f.details,['com.example.one'],'Failed read write does not block navigation');assert.match(f.context.readFailure,/Server unavailable/);f.flushClose();f.context.trigger.onclick();assert.match(f.errors.at(-1),/Could not mark the notification read/,'Failure remains discoverable on next inbox opening');
 f=fixture();f.context.mutating=true;await f.click({openNotice:'1'});assert.equal(f.changes,0);assert.equal(f.details.length,1,'Busy read mutation must not block navigation');
 f=fixture();f.context.mutating=true;await f.click({readNotice:'1'});assert.equal(f.changes,0,'Read toggle remains guarded');assert.equal(f.details.length,0);
 f=fixture();f.context.items[0].read_at=1;await f.click({openNotice:'1'});assert.equal(f.changes,0,'Already read item needs no write');assert.equal(f.details.length,1);
 f=fixture();await f.click({openNotice:'1'});f.resolve(false);await flush();assert.equal(f.details.length,1,'Skipped mutation must not block navigation');
 f=fixture();await f.click({openNotice:'1'});f.context.trigger.onclick();f.flushClose();assert.equal(f.context.opened,true,'Old close event must not reset a reopened inbox');assert.equal(f.focus,0);f.resolve();await flush();assert.equal(f.details.length,1,'Late write must not reopen game');
 f=fixture();await f.click({openStore:'2'});assert.equal(f.stores.length,1);f.flushClose();assert.equal(f.focus,0,'Queued close must not steal focus from developer dialog');
 f=fixture();f.context.dialog.close();f.flushClose();assert.equal(f.focus,0,'Peer/programmatic close never steals focus');
 f=fixture();f.context.dialog.open=false;f.context.trigger.onclick();assert.equal(f.shown,1,'Bell uses nonmodal show, not showModal');assert.equal(f.cartClosed,1,'Opening notifications closes the cart');assert.equal(f.accountHidden,true,'Opening notifications closes account menu');assert.equal(f.attributes['aria-expanded'],'true');f.context.trigger.onclick();f.flushClose();assert.equal(f.context.dialog.open,false,'Bell toggles dropdown closed');assert.equal(f.attributes['aria-expanded'],'false');assert.equal(f.focus,1,'Explicit bell toggle restores focus');
 f=fixture();let prevented=0,stopped=0;const outside={target:{},preventDefault(){prevented++;},stopPropagation(){stopped++;}};f.documentHandlers.pointerdown(outside);f.flushClose();assert.equal(f.context.dialog.open,false);assert.equal(f.focus,0,'Outside click must not steal focus from page');assert.equal(prevented+stopped,0,'Outside page action must remain interactive');
 f=fixture();f.documentHandlers.click({target:{id:'account-toggle'}});f.flushClose();assert.equal(f.context.dialog.open,false,'Keyboard click on another header menu dismisses notifications');assert.equal(f.focus,0);
 f=fixture();f.documentHandlers.pointerdown({target:{inside:'dialog'}});f.documentHandlers.click({target:{inside:'trigger'}});assert.equal(f.context.dialog.open,true,'Inside and bell events are not outside dismissals');
 f=fixture();f.documentHandlers.keydown({key:'Escape',preventDefault(){prevented++;},stopPropagation(){stopped++;}});f.flushClose();assert.equal(f.context.dialog.open,false);assert.equal(f.focus,1,'Escape restores bell focus');assert.equal(prevented,1);assert.equal(stopped,1);
 assert.ok(!source.includes('data-notice-close'),'Dropdown has no close X markup or handler');
 console.log('Notification navigation/dropdown: real off-page opening, read failures, nonmodal toggle, outside/Escape dismissal and focus ownership pass.');
})().catch(error=>{console.error(error);process.exitCode=1;});
