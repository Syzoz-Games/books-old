const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const c=vm.createContext({});vm.runInContext(fs.readFileSync('host/site/install-chart.js','utf8'),c);
const t=s=>Date.parse(s)/1000;
const history={points:[
 {observed_at:t('2026-12-01T10:00Z'),total_installs:116245},
 {observed_at:t('2026-12-02T10:00Z'),total_installs:116245},
 {observed_at:t('2026-12-09T10:00Z'),total_installs:401370},
 {observed_at:t('2026-12-09T10:05Z'),total_installs:401370}
]};
const data=c.installChartSeries(history,30,t('2026-12-09T12:00Z')*1000);
assert.equal(data.points.length,3);
assert.equal(data.points.at(-1).total,401370);
assert.ok(data.points.at(-1).value>38000);
assert.equal(data.points.at(-1).gap,true);
assert.match(c.chartObservationNote(data.points.at(-1)),/Missing daily readings/);
const geometry=c.installChartGeometry(data.points,data.start,data.end,0,60000);
assert.equal((geometry.line.match(/M/g)||[]).length,2,'Missing week must break the line');
assert.equal((geometry.line.match(/L/g)||[]).length,0,'No diagonal across missing days');
assert.equal(c.installChartSeries(history,30,t('2026-12-09T12:00Z')*1000,'total').points.length,4,'Raw totals preserved');
assert.equal(history.points.length,4,'No stored observation removed');
console.log('Daily recovery: latest UTC-day reading, gap break, interval disclosure, raw totals preserved');
