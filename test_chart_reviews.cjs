const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const ctx=vm.createContext({});vm.runInContext(fs.readFileSync('host/site/install-chart.js','utf8'),ctx);
const day=86400,now=1800000000;
function series(points,mode='daily'){return ctx.installChartSeries({metric:'reviews',points},30,now*1000,mode).points;}
let points=[{observed_at:now-3*day,total:0,source:'steam_store_summary'},{observed_at:now-day,total:20,source:'steam_store_summary'}];
let result=series(points);assert.equal(result[0].value,null);assert.equal(result[0].baseline,true);assert.equal(result[0].total,0);assert.equal(result[1].value,10);assert.equal(result.length,2);
result=series(points,'total');assert.equal(result[0].value,0);assert.equal(result[1].value,20);
result=series([...points,{observed_at:now,total:15,source:'steam_store_summary'}]);assert.equal(result[2].value,null);assert.equal(result[2].revised,true);
result=series([...points,{observed_at:now,total:300,source:'steam_reviews'}]);assert.equal(result[2].baseline,true);assert.equal(result[2].value,null);
const mobile=ctx.installChartSeries({points:[{observed_at:now-day,total_installs:100},{observed_at:now,total_installs:120}]},7,now*1000);assert.equal(mobile.points[1].value,20);
assert.equal(ctx.installChartDefaultRange({metric:'reviews',points},now*1000),7);
console.log('Review chart: zero, baseline, gaps, total mode, downward revision, source change and mobile compatibility passed');

// Sparse real observations should not produce a blank default48h plot.
assert.equal(ctx.installChartDefaultRange({points:[{observed_at:now-40*day,total:2},{observed_at:now-20*day,total:4}]},now*1000),90);
assert.equal(ctx.installChartDefaultRange({points:[{observed_at:now+day,total:2}]},now*1000),2);
assert.equal(ctx.installChartDefaultRange({points:[{observed_at:now-2*day,total:0}]},now*1000),2);
// Unknown-to-known source is a new baseline too, not measured acquisitions.
const switched=series([{observed_at:now-2*day,total:1},{observed_at:now-day,total:100,source:'steam_reviews'},{observed_at:now,total:105,source:'steam_reviews'}]);
assert.equal(switched[1].sourceChanged,true);assert.equal(switched[1].value,null);assert.equal(switched[2].value,5);
const totalSwitch=series([{observed_at:now-day,total:2,source:'a'},{observed_at:now,total:20,source:'b'}],'total');
const split=ctx.installChartGeometry(totalSwitch,(now-2*day)*1000,now*1000,0,20);
assert.equal((split.line.match(/M/g)||[]).length,2);assert.equal(split.line.includes('L'),false);
// Preserve every baseline segment when several source changes are in view.
const groups=[{date:0,value:null,baseline:true},{date:1,value:2},{date:2,value:null,baseline:true},{date:3,value:3}];
assert.equal((ctx.installChartGeometry(groups,0,3,0,4).baselineLine.match(/M/g)||[]).length,2);
// Nearest-point lookup stays logarithmic at the largest saved-history size.
let reads=0;const many=new Proxy(Array.from({length:4096},(_,i)=>[i,0]),{get(target,key){if(/^\d+$/.test(String(key)))reads++;return target[key];}});
assert.equal(ctx.chartNearestPoint(many,2012.6),2013);assert.ok(reads<20);
assert.equal(ctx.chartNearestPoint([[1,0],[3,0]],2),0);assert.equal(ctx.chartNearestPoint([[1,0],[3,0]],9),1);
// Detail model takes canonical text/date and preserves explicitzero reviews.
Object.assign(ctx,{num:String,category:String,date:x=>x,categoryLabels:()=>[],bool:x=>x,esc:String,marketRatingMarkup:()=>'',architectureTags:()=>''});
vm.runInContext(fs.readFileSync('host/site/game-details.js','utf8'),ctx);
const game={platform:'windows',package:'steam:10',installs:0,installs_estimated:'0',rating_count:0,description:'Canonical',release_ts:now,steam:{description:'Stale duplicate',release_label:'Old date'}};
const model=ctx.gameDetailView(game);assert.equal(model.fields.description,'Canonical');assert.equal(model.estimatedOwners,false);assert.equal(model.fields.release_date,new Date(now*1000).toISOString());
const markup=ctx.detailStats(game,model);assert.ok(markup.includes('0 reviews'));assert.ok(!markup.includes('ESTIMATED OWNERS'));
console.log('Chart audit: sparse defaults, source boundaries, baseline segments, logarithmic hit testing and canonical detail metrics passed');
