const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/country-ratings.js','utf8');
function fixture(){
 const handlers={},timers=new Map(),buttons=[];let next=0,resolveData;
 const document={activeElement:null,addEventListener:(name,fn)=>handlers[name]=fn,querySelectorAll:()=>buttons,getElementById:()=>({})};
 class Element{
  constructor(kind='div'){this.kind=kind;this.attrs={};this.style={};this.children=[];this.dataset={};this.isConnected=true;this.hidden=false;this.classList={toggle(){}};}
  setAttribute(k,v){this.attrs[k]=v;}hasAttribute(k){return k in this.attrs;}
  contains(e){return e===this||this.children.some(c=>c.contains(e));}
  closest(selector){if(selector==='[data-ratings-package]')return this.hasAttribute('data-ratings-package')?this:null;if(selector==='.ratings-close')return this.kind==='close'?this:null;return null;}
  getBoundingClientRect(){return {right:200,bottom:40,height:180};}
  append(e){this.children.push(e);}
  focus(options){assert.equal(options?.preventScroll,true);document.activeElement=this;}
  set innerHTML(value){if(this.contains(document.activeElement))document.activeElement=document.body;this.html=value;this.close=new Element('close');this.pending=new Element('pending');this.children=[this.close,this.pending];}
  querySelector(selector){return selector==='.ratings-close'?this.close:selector==='.ratings-pending'?this.pending:this.parts?.[selector]||null;}
  matches(selector){return selector===':popover-open'&&this.popoverOpen;}
  showPopover(){this.popoverOpen=true;}hidePopover(){this.popoverOpen=false;}
 }
 document.body=new Element('body');document.activeElement=document.body;
 document.createElement=()=>new Element();
 const trigger=new Element('button');trigger.dataset.ratingsPackage='com.fixture.game';trigger.dataset.canonicalRating='com.fixture.game';trigger.setAttribute('data-ratings-package','com.fixture.game');trigger.setAttribute('data-canonical-rating','com.fixture.game');
 trigger.parts={'.market-rating-value':new Element(),'.market-rating-scope':new Element()};buttons.push(trigger);
 const request=new Promise(resolve=>resolveData=resolve);
 const window={};const context={window,document,innerWidth:800,innerHeight:600,games:[],console,Date,URL,Map,Number,String,JSON,Math,esc:String,loadingDots:()=>'',ensureCatalogGeneration:()=>Promise.resolve(),api:()=>request,sessionStorage:{getItem:()=>null,setItem(){},removeItem(){}},MutationObserver:class{observe(){}},addEventListener(){},setTimeout:fn=>{timers.set(++next,fn);return next;},clearTimeout:id=>timers.delete(id)};
 vm.runInNewContext(source,context);
 function event(target,detail=0){return {target,detail,preventDefault(){},stopPropagation(){},relatedTarget:null,pointerType:'mouse'};}
 return {document,trigger,handlers,timers,window,event,get panel(){return document.body.children[0];},resolve:()=>resolveData({checked_at:Date.now()/1000,markets:[],market_count:0,market_total:6}),tick(){for(const [id,fn] of [...timers]){timers.delete(id);fn();}}};
}
const flush=async()=>{for(let i=0;i<8;i++)await Promise.resolve();};
(async()=>{
 const f=fixture();f.trigger.focus({preventScroll:true});f.handlers.click(f.event(f.trigger));
 assert.equal(f.document.activeElement,f.panel.close,'First keyboard activation must enter rating dialog');
 const firstClose=f.panel.close;await flush();f.resolve();await flush();
 assert.notEqual(f.panel.close,firstClose,'Loaded content replaced pending controls');
 assert.equal(f.document.activeElement,f.panel.close,'Async content replacement preserves keyboard focus');
 f.panel.onpointerleave();f.tick();assert.equal(f.panel.hidden,false,'Pointer leaving must not dismiss keyboard-focused dialog');
 f.handlers.keydown({key:'Escape',preventDefault(){},stopPropagation(){}});assert.equal(f.panel.hidden,true);assert.equal(f.document.activeElement,f.trigger,'Escape restores trigger without scrolling');
 const h=fixture();h.handlers.pointerover(h.event(h.trigger,1));h.tick();assert.equal(h.document.activeElement,h.document.body,'Hover must not steal keyboard focus');
 h.panel.onpointerleave();h.tick();assert.equal(h.panel.hidden,true,'Unfocused hover dialog still closes normally');
 const moved=fixture();moved.handlers.click(moved.event(moved.trigger));moved.document.activeElement=moved.document.body;await flush();moved.resolve();await flush();assert.equal(moved.document.activeElement,moved.document.body,'Async paint must not steal focus after user moved away');
 const labels=fixture();const mobile={package:'com.fixture.game',platform:'mobile',rating:4,rating_source:'google_play',rating_scope:'US',rating_checked_at:10};
 labels.window.marketRatingMarkup(mobile);labels.window.marketRatingMarkup({...mobile,rating:4.5,rating_checked_at:11});
 assert.equal(labels.trigger.attrs['aria-label'],'4.5 out of 5 stars · Rating by country','Canonical update preserves action wording');
 assert.match(labels.window.marketRatingMarkup({...mobile,package:'steam:123',platform:'windows'}),/aria-label="4.0 out of 5 stars"/,'Steam static score keeps score-only label');
 console.log('Country ratings: first-key focus, async focus preservation, hover separation, Escape restore and action wording pass.');
})().catch(error=>{console.error(error);process.exitCode=1;});
