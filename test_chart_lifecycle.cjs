const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
let nextFrame=0,frames=new Map(),observers=[];
const document={activeElement:null,createElement:()=>node()};
function node(){return {children:[],attrs:{},dataset:{},style:{},hidden:false,clientWidth:674,offsetWidth:160,classList:{toggle(){}},append(...children){this.children.push(...children);},replaceChildren(...children){this.children=children;},setAttribute(k,v){this.attrs[k]=String(v);},removeAttribute(k){delete this.attrs[k];},focus(){document.activeElement=this;this.onfocus?.();},getBoundingClientRect(){return {left:0,width:674};}};}
const heading=node(),saved=node(),toggle=node(),summary=node(),exportButton=node(),plot=node(),root=node();
root.isConnected=true;
let svg,tip,cursor,renderCount=0;
Object.defineProperty(plot,'innerHTML',{set(value){
 renderCount++;svg=node();const growth=/data-growth="([^"]+)"/.exec(value);svg.dataset.growth=growth[1];
 const elements=Object.fromEntries(['time','strong','.tooltip-label','small'].map(k=>[k,node()]));
 tip=node();tip.hidden=true;tip.querySelector=k=>elements[k];
 const shapes=Object.fromEntries(['line','rect','circle'].map(k=>[k,node()]));cursor=node();cursor.querySelector=k=>shapes[k];
}});
plot.querySelector=k=>k==='svg'?svg:k==='.install-history-note'?node():null;
root.querySelector=k=>({'.chart-mode-switch':toggle,'.chart-heading strong':heading,'.chart-heading>span':saved,'.chart-summary':summary,'[data-chart-export]':exportButton,'.install-plot':plot,'.install-plot>svg':svg,'.chart-cursor':cursor,'.install-tooltip':tip}[k]??null);
root.querySelectorAll=()=>[];
class ResizeObserver{constructor(fn){this.fn=fn;this.active=false;observers.push(this);}observe(){this.active=true;}disconnect(){this.active=false;}}
const ctx=vm.createContext({document,ResizeObserver,getComputedStyle:()=>({getPropertyValue:()=>104}),requestAnimationFrame:f=>{frames.set(++nextFrame,f);return nextFrame;},cancelAnimationFrame:id=>frames.delete(id),chartRangeButtons:()=>''});
vm.runInContext(fs.readFileSync('host/site/install-chart.js','utf8'),ctx);
const now=Math.floor(Date.now()/1000),day=86400;
ctx.mountInstallChart(root,{metric:'reviews',points:[{observed_at:now-3*day,total:10},{observed_at:now-2*day,total:20},{observed_at:now-day,total:40}]});
assert.equal(toggle.attrs['aria-label'],'Show total reviews');
assert.match(ctx.installHistoryChart('reviews'),/aria-label="Show total reviews"/);
assert.ok(!ctx.installHistoryChart('reviews').includes('lifetime install'));
// Pick total mode and an older observation, then close before queued hover runs.
root.onclick({target:{closest:k=>k==='[data-chart-switch]'?toggle:null}});
svg.focus();svg.onkeydown({key:'Home',preventDefault(){}});
assert.equal(root.dataset.chartMode,'total');assert.equal(svg.attrs['aria-valuenow'],'1');
const oldSvg=svg,oldObserver=observers[0];oldSvg.onpointermove({clientX:673});assert.equal(frames.size,1);
const previousRenders=renderCount;root.chartSuspend();root.chartSuspend();
assert.equal(frames.size,0);assert.equal(oldObserver.active,false);assert.equal(oldSvg.onpointermove,null);
oldObserver.fn();assert.equal(renderCount,previousRenders,'Already queued ResizeObserver delivery does no closed-chart work');
root.chartResume();
assert.equal(oldObserver.active,true);assert.equal(root.dataset.chartMode,'total');assert.equal(svg.attrs['aria-valuenow'],'1','Cached reopen retains selected observation');assert.equal(root.dataset.chartDays,'7');
assert.equal(typeof svg.onpointermove,'function');assert.equal(typeof root.onclick,'function');
const resumedRenders=renderCount;root.chartResume();assert.equal(renderCount,resumedRenders,'Repeated resume does not rebuild open plot');
// Detached cached DOM suspends and can resume when reconnected.
root.isConnected=false;oldObserver.fn();assert.equal(oldObserver.active,false);root.chartResume();assert.equal(oldObserver.active,false);
root.isConnected=true;root.chartResume();assert.equal(oldObserver.active,true);
// Actual removal permanently disposes this instance, but a fresh mount works.
root.chartCleanup();root.chartResume();assert.equal(oldObserver.active,false);assert.equal(root.onclick,null);
ctx.mountInstallChart(root,{points:[]});assert.equal(observers.at(-1).active,true);assert.equal(typeof root.onclick,'function');
root.chartCleanup();
console.log('Mounted chart lifecycle: close/resume preserves mode, range, selection; queued work cancelled; cached detach safe; final disposal and remount passed');
