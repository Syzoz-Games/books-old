const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/store-notifications.js','utf8');
const between=(a,b)=>{const start=source.indexOf(a),end=source.indexOf(b,start);assert.ok(start>=0&&end>start);return source.slice(start,end);};
const esc=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const rows=()=>[{id:3,package:'com.example.read',title:'Read <game>',platform:'mobile',developer:'Example',read_at:100,found_at:90},{id:2,package:'com.example.unread',title:'Unread game',platform:'mobile',developer:'Example',read_at:null,found_at:90},{id:1,package:'com.example.older',title:'Older read',platform:'mobile',developer:'Example',read_at:100,found_at:90}];
function fixture(){
 const handlers={},calls=[],focused=[],errors=[];let failing=false,release=null,gate=false;
 const c={data:{items:rows(),latest_id:3,read_count:2,unread:1,stores:[]},items:rows(),next:null,tab:'all',mutating:false,pending:false,requestId:0,navigationId:0,readFailure:'',opened:true,
  content:{querySelector:s=>({focus(){focused.push(s);}})},trigger:{setAttribute(){},contains(){return false;},focus(){}},
  dialog:{open:true,addEventListener:(type,fn)=>handlers[type]=fn,querySelector:s=>({focus(){focused.push(s);}}),close(){this.open=false;},contains(){return false;}},
  document:{addEventListener(){},getElementById(){return null;}},sync(){},render(){},showError(message){errors.push(message);},load(){},showDetail(){throw Error('Removal navigated to a game');},window:{},
  async request(input){calls.push(JSON.parse(JSON.stringify(input)));if(gate)await new Promise(r=>release=r);if(failing)throw Error('Offline');
   let items=c.data.items.slice();
   if(input.action==='dismiss')items=items.filter(n=>n.id!==input.id||!n.read_at);
   if(input.action==='clear_read')items=items.filter(n=>n.id>input.id||!n.read_at);
   if(input.action==='read')items=items.map(n=>n.id===input.id?{...n,read_at:input.read?101:null}:n);
   return {...c.data,items,read_count:items.filter(n=>n.read_at).length,unread:items.filter(n=>!n.read_at).length,next_before:null};}
 };
 vm.runInNewContext(between(' async function change(',' function focusAfterRemoval(')+between(' function focusAfterRemoval(',' window.storeNotifications='),c);
 const click=dataset=>handlers.click({target:{closest:()=>({dataset,hasAttribute:name=>Object.hasOwn(dataset,name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase()))})}});
 return {c,click,calls,focused,errors,set failing(v){failing=v;},set gate(v){gate=v;},release(){release();}};
}
(async()=>{
 let f=fixture();await f.click({dismissNotice:'3'});assert.deepEqual(f.calls,[{action:'dismiss',id:3}]);assert.deepEqual(f.c.items.map(n=>n.id),[2,1]);assert.equal(f.focused.at(-1),'[data-open-notice="2"]','Removal keeps keyboard focus on next row');
 f=fixture();await f.click({dismissNotice:'2'});assert.equal(f.calls.length,0,'Unread items cannot be dismissed');
 f=fixture();f.c.mutating=true;await f.click({dismissNotice:'3'});await f.click({clearRead:''});assert.equal(f.calls.length,0,'Mutations cannot overlap');
 f=fixture();f.gate=true;const removing=f.click({dismissNotice:'3'});assert.equal(f.c.mutating,true);assert.equal(f.c.items.length,3,'Keep the row until server acknowledgement');await f.click({dismissNotice:'1'});assert.equal(f.calls.length,1);f.release();await removing;assert.equal(f.c.mutating,false);
 f=fixture();f.failing=true;await f.click({dismissNotice:'3'});assert.equal(f.c.items.length,3,'Failed removal preserves items');assert.equal(f.errors.at(-1),'Offline');assert.equal(f.focused.length,0);
 f=fixture();await f.click({clearRead:''});assert.deepEqual(f.calls,[{action:'clear_read',id:3}]);assert.deepEqual(f.c.items.map(n=>n.id),[2]);assert.equal(f.c.data.unread,1,'Clear read preserves unread badge');
 f=fixture();f.c.items=f.c.data.items=f.c.items.filter(n=>n.read_at);await f.click({clearRead:''});assert.equal(f.focused.at(-1),'[data-notice-tab="all"]','Empty inbox returns focus to All');
 f=fixture();f.c.data.latest_id=0;await f.click({clearRead:''});assert.equal(f.calls.length,0,'Empty snapshot does not send an invalid ID');
 f=fixture();f.gate=true;const closing=f.click({dismissNotice:'3'});f.c.dialog.open=false;f.release();await closing;assert.equal(f.focused.length,0,'Late completion cannot steal focus from another view');
 // Exercise rendered rows: remove exists only on read items, with accessible icons.
 const html={innerHTML:''},r={dialog:{querySelectorAll:()=>[]},content:html,data:{stores:[]},items:rows(),tab:'all',next:null,mutating:false,esc,picture:()=>'<span class="notice-art"></span>',platformLabel:()=> 'Google Play',dateLabel:()=> 'Today',readIcon:'<svg data-check></svg>',unreadIcon:'<svg data-unread></svg>',trashIcon:'<svg data-trash></svg>',bellIcon:'<svg></svg>'};
 vm.runInNewContext(between(' function render(){',' async function load('),r);vm.runInNewContext('render()',r);
 assert.equal((html.innerHTML.match(/data-dismiss-notice=/g)||[]).length,2);assert.ok(!html.innerHTML.includes('data-dismiss-notice="2"'));assert.match(html.innerHTML,/aria-label="Remove read notification for Read &lt;game&gt;"/);assert.match(html.innerHTML,/title="Mark unread"/);assert.match(html.innerHTML,/title="Mark read"/);
 r.mutating=true;vm.runInNewContext('render()',r);assert.equal((html.innerHTML.match(/ disabled>/g)||[]).length,5,'Read/remove controls disable during mutation');
 console.log('Notification removal: read-only actions, server acknowledgement, failure preservation, bulk snapshot, unread badge, focus, no navigation and accessible render pass.');
})().catch(e=>{console.error(e);process.exitCode=1;});
