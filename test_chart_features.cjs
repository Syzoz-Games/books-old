const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const context=vm.createContext({chartRangeButtons:()=>'<button data-chart-period="30">1m</button>'});
vm.runInContext(fs.readFileSync('host/site/install-chart.js','utf8'),context);
const day=86400,now=1800000000;
const history={metric:'reviews',points:[
 {observed_at:now-4*day,total:10,source:'a'},
 {observed_at:now-2*day,total:30,source:'a'},
 {observed_at:now-day,total:30,source:'a'},
 {observed_at:now,total:100,source:'b'},
 {observed_at:now+day,total:999,source:'b'}
]};
const daily=context.installChartSeries(history,7,now*1000,'daily').points;
let summary=context.chartPeriodSummary(daily);
assert.equal(summary.latest,null,'New source baseline must not show a daily zero or old daily rate');
assert.equal(summary.peak,10,'Peak is an interval average, not total change or cumulative total');
assert.equal(summary.observations,4,'Future values must not enter summaries');
summary=context.chartPeriodSummary(daily.slice(0,3));
assert.equal(summary.latest,0,'Verified zero daily change must remain visible');
assert.equal(context.chartPeriodSummary([daily[0]]).peak,null,'A lone baseline is not a measured zero peak');
assert.equal(context.chartPeriodSummary([]).observations,0);
const csv=context.chartHistoryCSV(daily,'reviews','daily');
const lines=csv.trim().split('\r\n');
assert.equal(lines.length,5,'CSV exports observations, not invented missing daily rows');
assert.equal(lines[1],`"${daily[0].date.toISOString()}","10","","","baseline"`);
assert.equal(lines[2],`"${daily[1].date.toISOString()}","30","10","2","observed"`);
assert.equal(lines[3],`"${daily[2].date.toISOString()}","30","0","1","observed"`);
assert.equal(lines[4],`"${daily[3].date.toISOString()}","100","","","source_changed"`);
const revised=context.installChartSeries({points:[{observed_at:now-day,total:100},{observed_at:now,total:90}]},7,now*1000).points;
assert.ok(context.chartHistoryCSV(revised).includes('"90","","1","total_revised"'));
assert.ok(context.chartHistoryCSV(daily,'owners').startsWith('"Observed at (UTC)","Estimated owners (lower bound)"'));
const players=[{date:new Date(now*1000),value:null,total:null},{date:new Date((now+1)*1000),value:0,total:0}];
assert.ok(context.chartHistoryCSV(players,'concurrent_players').includes('"","unavailable"'));
assert.ok(context.chartHistoryCSV(players,'concurrent_players').includes('"0","observed"'));
const total=context.installChartSeries(history,7,now*1000,'total').points;
assert.equal(context.chartPeriodSummary(total).latest,100);
const geometry=context.installChartGeometry([{date:0,value:0},{date:1,value:10}],0,1,0,10,700,160);
assert.equal(geometry.points[0][0],36);assert.equal(geometry.points[0][1],134);
assert.equal(geometry.points[1][0],692,'Plot reaches new actual container width');assert.equal(geometry.points[1][1],14);
const markup=context.installHistoryChart('reviews');
assert.equal((markup.match(/data-chart-export/g)||[]).length,1);
assert.ok(markup.includes('aria-label="Selected period summary"'));
assert.ok(markup.indexOf('data-chart-export')<markup.indexOf('chart-periods'),'CSV lives in header, not another mobile control row');
console.log('Chart feature tests: summary baseline/zero/source/peak, exact CSV observations, units, missing values, responsive geometry and accessible markup passed');
// Width changes retain the selected observation even when geometry is rebuilt.
const selectionPoints=[{date:new Date(1000)},{date:new Date(2000)},{date:new Date(3000)}];
assert.equal(context.chartSelectionIndex(selectionPoints,2000),1);
assert.equal(context.chartSelectionIndex(selectionPoints,2200),1);
assert.equal(context.chartSelectionIndex(selectionPoints,null),2);
assert.equal(context.chartSelectionIndex([],2000),-1);
assert.ok(!markup.includes('data-chart-expand'),'Compact chart must not add a height-expanding control');
assert.equal(context.chartObservationNote({interval:2}), 'Average over 2 days · UTC');
assert.equal(context.chartObservationNote({interval:.25}), 'Average over 6 hours · UTC');
assert.equal(context.chartObservationNote({baseline:true}), 'Baseline · daily change unavailable');
assert.equal(context.chartObservationNote({sourceChanged:true,interval:2}), 'Source changed · new baseline · UTC');
assert.equal(context.chartObservationNote({revised:true}), 'Total revised; growth unavailable');
assert.equal(context.chartObservationNote(null), 'No saved observation in this period.');
console.log('Chart resize: selected observation restoration and shared interval/quality explanations passed');
