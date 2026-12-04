const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/cart.js','utf8');
assert(!source.includes('data-cart-close'),'Dropdown has no heading close X');
assert(!source.includes('showModal('),'Cart must not make the page inert');
function fixture(){
 const events={},boxEvents={},closes=[],details=[],changes=[];let focus=0,shown=0,peerCloses=0,loads=0;
 const trigger={isConnected:true,contains:n=>n===trigger,setAttribute(k,v){this[k]=v;},focus(){focus++;}};
 const box={open:false,contains:n=>n===box||n.inside===true,show(){this.open=true;shown++;},close(){if(this.open){this.open=false;closes.push(()=>boxEvents.close());}},addEventListener:(k,fn)=>boxEvents[k]=fn};
 const action={},account={setAttribute(k,v){this[k]=v;}},menu={classList:{add(value){menu.hidden=value==='hidden';}}};
 const context={box,trigger,returnFocus:trigger,search:{},document:{getElementById:id=>({'account-menu':menu,'account-toggle':account,'notifications-dialog':{close(){peerCloses++;}}}[id]),querySelector:()=>action,addEventListener:(k,fn)=>events[k]=fn},
  current:()=>({package:'example'}),data:{items:[{package:'example'}]},render(){},load(){loads++;},change:async(...args)=>changes.push(args),message(){},showDetail:async(...args)=>details.push(args)};
 vm.runInNewContext(source.slice(source.indexOf(' function close('),source.indexOf(" detail.addEventListener('popup-state-change'")),context);
 const click=dataset=>boxEvents.click({target:{inside:true,closest:()=>({dataset,hasAttribute:k=>k==='data-cart-refresh'&&dataset.refresh})}});
 return {context,box,trigger,events,click,details,changes,menu,account,flush(){while(closes.length)closes.shift()();},get focus(){return focus;},get shown(){return shown;},get peerCloses(){return peerCloses;},get loads(){return loads;}};
}
(async()=>{
 let f=fixture();f.trigger.onclick();assert(f.box.open);assert.equal(f.shown,1);assert(f.menu.hidden);assert.equal(f.account['aria-expanded'],'false');assert.equal(f.peerCloses,1);
 f.trigger.onclick();assert(!f.box.open);assert.equal(f.focus,1);f.flush();assert.equal(f.focus,1);
 f=fixture();f.trigger.onclick();f.events.pointerdown({target:{inside:true}});assert(f.box.open,'Clicking a row keeps dropdown open');
 f.events.pointerdown({target:{id:'account-toggle'}});assert(!f.box.open);f.flush();assert.equal(f.focus,0,'Opening another dropdown must retain its focus');
 f.trigger.onclick();f.events.click({target:{id:'notifications-toggle'}});assert(!f.box.open,'Keyboard activation outside also closes');
 f=fixture();f.trigger.onclick();let prevented=0,stopped=0;f.events.keydown({key:'Escape',preventDefault(){prevented++;},stopPropagation(){stopped++;}});assert(!f.box.open);assert.equal(f.focus,1);assert.equal(prevented,1);assert.equal(stopped,1);
 f=fixture();f.trigger.onclick();await f.click({cartRemove:'example'});assert.deepEqual(f.changes,[['remove','example']]);assert(f.box.open,'Row removal keeps dropdown open');
 await f.click({cartOpen:'example'});assert(!f.box.open);assert.equal(f.details[0][0],'example');f.flush();assert.equal(f.focus,0,'Queued close cannot steal game popup focus');
 f=fixture();f.trigger.onclick();f.events.pointerdown({target:{}});f.trigger.onclick();f.flush();assert.equal(f.trigger['aria-expanded'],'true','Old close event cannot reset a reopened dropdown');
 console.log('Cart dropdown: nonmodal opening, no close X, peer closing, toggle/outside/Escape behavior, row operations and navigation focus pass.');
})().catch(error=>{console.error(error);process.exitCode=1;});
