const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync('host/site/screenshot-viewer.js','utf8');
function fixture(){
 const loads=[];
 class Element{
  constructor(){this.children=[];this.isConnected=true;this.open=false;this.listeners={};const names=new Set();this.classList={add:x=>names.add(x),remove:x=>names.delete(x),contains:x=>names.has(x)};}
  setAttribute(){}
  set innerHTML(value){this.html=value;if(value.includes('viewer-frame'))this.parts=Object.fromEntries(['.viewer-images','figcaption','.viewer-close','.viewer-prev','.viewer-next'].map(k=>[k,new Element()]));}
  querySelector(s){return this.parts[s];}
  appendChild(child){if(child.parent)child.parent.children=child.parent.children.filter(x=>x!==child);child.parent=this;this.children.push(child);}
  replaceChildren(...children){for(const child of this.children)child.parent=null;this.children=[];children.forEach(x=>this.appendChild(x));}
  addEventListener(event,fn){(this.listeners[event]??=[]).push(fn);}
  showModal(){assert.equal(this.isConnected,true);this.open=true;}
  close(){this.open=false;this.onclose?.();for(const fn of this.listeners.close||[])fn();}
 }
 class Image extends Element{
  constructor(){super();loads.push(this);this.naturalWidth=200;this.naturalHeight=100;}
  removeAttribute(){this.src='';}
  async decode(){}
  cloneNode(){const copy=Object.create(Image.prototype);Object.assign(copy,{src:this.src,naturalWidth:this.naturalWidth,naturalHeight:this.naturalHeight});return copy;}
 }
 const ctx=vm.createContext({Image,Map,WeakMap,Promise,document:{createElement:()=>new Element()},safeUrl:x=>x,loadingDots:()=>'<loading>'});
 vm.runInContext(source+'\nglobalThis.create=createScreenshotViewer;',ctx);
 return {parent:()=>new Element(),loads,create:ctx.create,resolve:async(url,portrait=false)=>{const image=loads.find(x=>x.src===url);assert.ok(image,url);if(portrait)image.naturalHeight=400;await image.onload();await Promise.resolve();}};
}
(async()=>{
 // Two retained panes reuse the request resource, never the displayed DOM node.
 let f=fixture(),one=f.parent(),two=f.parent();let showOne=f.create(one,['same'],'One'),showTwo=f.create(two,['same'],'Two');
 const first=showOne(0);await f.resolve('same');await first;const second=showTwo(0);await second;
 const a=one.children[0].querySelector('.viewer-images').children[0],b=two.children[0].querySelector('.viewer-images').children[0];
 assert.notEqual(a,b);assert.equal(a.alt,'One screenshot 1');assert.equal(b.alt,'Two screenshot 1');assert.equal(f.loads.length,1);
 // Replacing screenshots repeatedly adds no parent close-listener accumulation.
 let parent=f.parent(),oldShow=f.create(parent,['old'],'Old'),old=parent.children.at(-1);old.isConnected=false;
 let currentShow=f.create(parent,['current'],'Current'),current=parent.children.at(-1);
 assert.equal(parent.listeners.close.length,1);await oldShow(0);assert.equal(old.open,false);
 const pending=currentShow(0);parent.close();await f.resolve('current');await pending;assert.equal(current.querySelector('.viewer-images').children.length,0);
 // Out-of-order completions must not replace the latest image or caption.
 f=fixture();parent=f.parent();let show=f.create(parent,['a','b'],'Race'),viewer=parent.children[0];
 const slow=show(0),fast=show(1);await f.resolve('b');await fast;await f.resolve('a');await slow;
 assert.equal(viewer.querySelector('.viewer-images').children[0].src,'b');assert.equal(viewer.querySelector('figcaption').textContent,'2 / 2');
 // While a former pair is changing, navigation advances one pending image, not two.
 f=fixture();parent=f.parent();show=f.create(parent,['p1','p2','land','last'],'Navigation');viewer=parent.children[0];
 const pair=show(0);await f.resolve('p1',true);await f.resolve('p2',true);await pair;
 assert.equal(viewer.querySelector('.viewer-images').children.length,2);
 const land=viewer.querySelector('.viewer-next').onclick();const last=viewer.querySelector('.viewer-next').onclick();
 assert.ok(f.loads.some(x=>x.src==='last'));await f.resolve('last');await last;await f.resolve('land');await land;
 assert.equal(viewer.querySelector('.viewer-images').children[0].src,'last');
 let prevented=0,stopped=0;viewer.onkeydown({key:'ArrowRight',preventDefault(){prevented++;},stopPropagation(){stopped++;}});assert.equal(prevented,1);assert.equal(stopped,1);
 console.log('Screenshot viewer: shared resource without DOM theft, bounded parent listener, close/replacement cancellation, navigation races and keyboard isolation passed.');
})().catch(e=>{console.error(e);process.exit(1);});
