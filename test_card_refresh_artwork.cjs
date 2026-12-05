const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync(process.env.CARD_REFRESH_SOURCE||'host/site/app.js','utf8');
const start=source.indexOf('function syncDetailCatalogRow('),end=source.indexOf('function saveGameDetailCache(',start);
for(const grid of [true,false])for(const scenario of ['same','different-url','different-srcset','failed','pending','missing']){
 const game={package:'fixture.game',title:'Fixture',version:'1',icon:'https://example.test/icon.png'};
 const oldSet='https://example.test/small.png 128w';
 const oldImage=scenario==='missing'?null:{dataset:scenario==='pending'?{lazySrc:game.icon,lazySrcset:oldSet}:{},complete:scenario!=='pending',naturalWidth:scenario==='failed'?0:128,alt:'old',classList:new Set(['is-loaded']),getAttribute:k=>k==='src'?game.icon:k==='srcset'?oldSet:null};
 let painted=null,observed=0;
 const replacement={image:null,querySelector(){return this.image;}};
 const fresh={dataset:{lazySrc:scenario==='different-url'?'https://example.test/new.png':game.icon,lazySrcset:scenario==='different-srcset'?'https://example.test/new-small.png 128w':oldSet},alt:'',getAttribute:()=>null,replaceWith(image){replacement.image=image;}};
 replacement.image=fresh;
 const node={dataset:{package:game.package},matches:()=>grid,querySelector:()=>oldImage,replaceWith(next){painted=next;}};
 const out={querySelectorAll:()=>[node]};
 const context=vm.createContext({Date,JSON,Object,games:[game],catalogMemory:new Map(),checkedMetrics:new Map(),$:()=>out,gameCard:()=>'',tableRow:()=>'',observeCardMetrics(){observed++;},document:{createElement:()=>({content:{querySelector:()=>replacement}})}});
 vm.runInContext(source.slice(start,end),context);
 context.syncDetailCatalogRow({package:game.package,version:'2'});
 assert.equal(game.version,'2');assert.equal(observed,1);assert.equal(painted,replacement);
 if(scenario==='same'){
  assert.equal(painted.image,oldImage,'Metadata refresh must retain the loaded image node behind a modal');
  assert(oldImage.classList.has('is-loaded'),'Loaded state must survive without a second load event');
  assert.equal(oldImage.alt,'');
 }else assert.equal(painted.image,fresh,scenario+' must keep the new image/load lifecycle');
}
console.log('Card refresh artwork: loaded grid/table images retained; changed URLs/srcsets, missing, pending and failed images keep fresh loading.');
