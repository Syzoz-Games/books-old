const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/similar-games.js','utf8'),css=fs.readFileSync('host/site/similar-games.css','utf8');
let docks=[],frames=[],calls=0,width=1600;
function fixture(viewport){
 width=viewport;docks=[];frames=[];calls=0;
 const labels=new Map();
 const classes=()=>({add(){},remove(){},toggle(){}});
 function make(){return {className:'',style:{},classList:classes(),attrs:{},open:false,buttons:[],setAttribute(k,v){this.attrs[k]=v;},matches(){return this.open;},showPopover(){this.open=true;},hidePopover(){this.open=false;},
  set innerHTML(html){this.html=html;this.buttons=[...html.matchAll(/<button\b([^>]*)>([\s\S]*?)<\/button>/g)].map(m=>({attrs:m[1],html:m[2],querySelector(){return {textContent:'',innerHTML:''};}}));},get innerHTML(){return this.html;},
  querySelector(selector){if(selector==='[role=status]')return {textContent:''};return this.buttons.find(b=>b.attrs.includes(selector.slice(1)));},
  get offsetWidth(){if(viewport>=1440)return 96;const w=viewport<=600?Math.max(38,Math.min(76,(viewport-72)/6)):76,gap=viewport<=600?6:14;return this.buttons.length*w+(this.buttons.length-1)*gap;},
  get offsetHeight(){return viewport>=1440?this.buttons.length*96+(this.buttons.length-1)*14:68;}};}
 const rect=viewport>=1440?{left:210,right:1390,top:24,bottom:760}:{left:18,right:viewport-18,top:18,bottom:690};
 const events={},dialog={open:true,classList:classes(),append(...nodes){docks.push(...nodes);},querySelector(){return null;},getBoundingClientRect(){return rect;},addEventListener(t,fn){events[t]=fn;}};
 vm.runInNewContext(source,{document:{getElementById:()=>dialog,createElement:make},window:{developerStore:{currentGame:()=>({package:'com.fixture.game'})},addEventListener(){}},innerWidth:viewport,innerHeight:844,
  MutationObserver:class{constructor(fn){this.fn=fn;}observe(){this.fn();}},ResizeObserver:class{constructor(fn){this.fn=fn;}observe(){this.fn();}},requestAnimationFrame(fn){frames.push(fn);return frames.length;},updatePopupScrollbar(){},clearTimeout(){},setTimeout(){},AbortController,api(){calls++;},fetch(){calls++;}});
 while(frames.length)frames.shift()();
 return {dialog,events,rect};
}
for(const width of [320,390,520,540,600,768,1600]){
 const f=fixture(width),right=docks[1],play=right.buttons[0];
 assert.match(play.attrs,/class="game-action-tile decompile-action play-action"/);assert.match(play.attrs,/aria-disabled="true"/);assert.match(play.html,/<span>Play<\/span>/);
 assert.match(right.buttons[1].attrs,/decompile-action/);assert.equal(play.onclick,undefined);assert.equal(calls,0);
 if(width>=1440){assert.equal(right.style.top,'554px');assert.equal(right.offsetHeight,206,'Play above Decompile');}
 else{const leftEnd=parseFloat(docks[0].style.left)+docks[0].offsetWidth;assert.ok(leftEnd<=parseFloat(right.style.left),`${width}: docks overlap`);assert.ok(parseFloat(right.style.left)+right.offsetWidth<=width-12,`${width}: right overflow`);}
 f.dialog.open=false;f.events.close();while(frames.length)frames.shift()();assert.ok(docks.every(d=>!d.open));
}
assert.match(css,/@media\(max-width:600px\)/);assert.match(css,/calc\(\(100vw - 72px\)\/6\)/);
console.log('Play placeholder: order, aria-disabled, no action/request, dock lifecycle, modeled320–1600 bounds pass.');
