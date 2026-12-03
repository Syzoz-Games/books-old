const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/app.js','utf8');
function section(start,end){const a=source.indexOf(start),b=source.indexOf(end,a);assert(a>=0&&b>a);return source.slice(a,b);}
for(const locale of ['en-US','de-DE','ar-EG']){
 let creations=0;const events={};
 const context=vm.createContext({Date,Number,Intl:{NumberFormat:function(_,options){creations++;return new Intl.NumberFormat(locale,options)},DateTimeFormat:function(_,options){creations++;return new Intl.DateTimeFormat(locale,options)}},window:{addEventListener:(name,fn)=>events[name]=fn},document:{getElementById:()=>({}),querySelector:()=>null},localStorage:{getItem:()=>null}});
 vm.runInContext(source.slice(0,source.indexOf('// Elapsed time'))+section('function compactCount(','function gameReleaseAge(')+'\nglobalThis.testFormats={num,date,compactCount};',context);
 const {num,date,compactCount}=context.testFormats;
 for(const value of [null,undefined,0,-12,0.125,1234,987654321,NaN,Infinity,'42']){
  assert.equal(num(value),Number(value||0).toLocaleString(locale));
  assert.equal(compactCount(value),new Intl.NumberFormat(locale,{notation:'compact',maximumFractionDigits:2}).format(Number(value)));
 }
 for(const value of [null,'','invalid','2026-12-03','2026-12-03T23:59:59Z','2026-03-29T00:30:00Z']){
  const parsed=new Date(value),expected=!value?'Not indexed':isNaN(parsed)?'Not provided':parsed.toLocaleDateString(locale,{year:'numeric',month:'short',day:'numeric'});
  assert.equal(date(value),expected);
 }
 for(let i=0;i<100;i++){num(i);compactCount(1234+i);date('2026-12-03');}
 assert.equal(creations,3,'A page render should reuse its locale formatters');
 events.languagechange();date('2026-12-03');assert.equal(creations,6,'Changed browser language must recreate formatters');
 events.focus();num(1);assert.equal(creations,9,'Returning to page refreshes default time-zone/locale settings');
}
let renders=0,writes=0;const nodes={};for(const name of ['grid-view','table-view'])nodes[name]={classList:{toggle(){}},setAttribute(){}};
const context=vm.createContext({view:'grid',$:id=>nodes[id],localStorage:{setItem(){writes++}},render(){renders++}});
vm.runInContext(section('function setCatalogView(',"$('filters').onsubmit="),context);
assert.equal(context.setCatalogView('grid'),false);assert.equal(renders,0);assert.equal(writes,0);
assert.equal(context.setCatalogView('table'),true);assert.equal(renders,1);assert.equal(writes,1);
assert.equal(context.setCatalogView('table'),false);assert.equal(renders,1);
assert.equal(context.setCatalogView('invalid'),false);assert.equal(renders,1);
assert.equal(context.setCatalogView('grid'),true);assert.equal(renders,2);
console.log('Catalog render work: exact locale/invalid-value parity, formatter reuse/reset, and no-op view preservation passed');
