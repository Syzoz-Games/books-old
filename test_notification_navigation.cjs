const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/store-notifications.js','utf8');
const start=source.indexOf(' function closeForNavigation()'),end=source.indexOf(' window.storeNotifications=');
assert.ok(start>0&&end>start);
function fixture(){
 const handlers={},closes=[],details=[],stores=[];let focus=0,changes=0,release;
 const context={navigationId:0,opened:true,mutating:false,requestId:0,pending:false,tab:'all',items:[{id:1,package:'com.example.one',read_at:null}],next:null,
  data:{stores:[{id:2,seed:'com.example.two',platform:'mobile',developer:'Example'}]},
  document:{getElementById:()=>null},trigger:{setAttribute(){},focus(){focus++;}},
  dialog:{open:true,showModal(){this.open=true;},close(){this.open=false;closes.push(handlers.close);},setAttribute(){},addEventListener:(type,fn)=>handlers[type]=fn},
  render(){},load(){},showError(){},showDetail:async p=>details.push(p),
  window:{developerStore:{openStore:async p=>stores.push(p)}},
  change:async()=>{changes++;context.mutating=true;const result=await new Promise(r=>release=r);context.mutating=false;return result;}
 };
 vm.runInNewContext(source.slice(start,end),context);
 const click=dataset=>{
  const button={dataset,hasAttribute:name=>Object.hasOwn(dataset,name.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase()))};
  return handlers.click({target:{closest:()=>button}});
 };
 return {context,details,stores,click,get changes(){return changes;},get focus(){return focus;},resolve(value=true){release(value);},flushClose(){while(closes.length)closes.shift()();}};
}
(async()=>{
 let f=fixture();f.context.mutating=true;await f.click({openNotice:'1'});assert.equal(f.changes,0);assert.equal(f.details.length,0,'Busy mutation must not launch unread item');
 f=fixture();let action=f.click({openNotice:'1'});f.context.dialog.close();f.flushClose();f.resolve();await action;assert.equal(f.details.length,0,'Closing inbox cancels pending navigation');
 f=fixture();action=f.click({openNotice:'1'});f.context.dialog.close();f.flushClose();f.context.trigger.onclick();f.resolve();await action;assert.equal(f.details.length,0,'Reopened inbox must not receive old navigation');
 f=fixture();action=f.click({openNotice:'1'});f.resolve(false);await action;assert.equal(f.details.length,0,'Unperformed mutation must not navigate');
 f=fixture();action=f.click({openNotice:'1'});f.resolve();await action;assert.deepEqual(f.details,['com.example.one']);f.flushClose();assert.equal(f.focus,0,'Queued close must not steal focus from game dialog');
 f=fixture();await f.click({openStore:'2'});assert.equal(f.stores.length,1);f.flushClose();assert.equal(f.focus,0,'Queued close must not steal focus from developer dialog');
 f=fixture();f.context.dialog.close();f.flushClose();assert.equal(f.focus,1,'Manual close still restores bell focus');
 console.log('Notification navigation: mutation guard, close/reopen races, successful navigation and focus ownership pass.');
})().catch(error=>{console.error(error);process.exitCode=1;});
