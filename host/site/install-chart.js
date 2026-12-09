/* Shared chart for install totals, daily review totals and concurrent players. */
function chartObservationTotal(point){return point.total??point.total_installs;}
function installChartSeries(history,days,now=Date.now(),mode='daily'){
 const day=86400000,end=now,start=end-days*day;
 const observations=(history?.points||[]).map(p=>({...p,total_installs:chartObservationTotal(p)})).filter(p=>Number.isSafeInteger(p.observed_at)&&p.observed_at>0&&p.observed_at*1000<=end&&Number.isSafeInteger(p.total_installs)&&p.total_installs>=0);
 const ordered=[...new Map(observations.map(p=>[p.observed_at,p])).values()].sort((a,b)=>a.observed_at-b.observed_at);
 const growth=mode==='daily';
 // Daily estimates use the latest real reading per UTC day. Keep raw readings in Total mode.
 const points=growth?[...new Map(ordered.map(p=>[Math.floor(p.observed_at/86400),p])).values()]:ordered;
 return {growth,latest:points.at(-1)||null,points:points.flatMap((p,i)=>{
  const at=p.observed_at*1000;if(at<start||at>end)return [];
  const candidate=points[i-1],sourceChanged=!!candidate&&(p.source??null)!==(candidate.source??null),prev=sourceChanged?null:candidate,elapsed=prev?(p.observed_at-prev.observed_at)/86400:0;
  const change=prev?p.total_installs-prev.total_installs:null;
  return [{date:new Date(at),total:p.total_installs,value:growth?(elapsed>0&&change>=0?change/elapsed:null):p.total_installs,interval:elapsed,gap:!!candidate&&Math.floor(p.observed_at/86400)-Math.floor(candidate.observed_at/86400)>1,baseline:growth&&!prev,revised:change!==null&&change<0,sourceChanged}];
 }),start,end};
}
// Baseline is an observation without a prior total, not a measured zero.
function installChartGeometry(series,start,end,min,max,width=360,height=104){
 const bottom=height-26,span=width-44,range=bottom-14;
 const points=series.map(p=>[36+(p.date-start)/(end-start||1)*span,p.value===null?(p.baseline?bottom:null):bottom-(p.value-min)/(max-min||1)*range]);
 let line='',baselineLine='',pen=false;
 points.forEach(([x,y],i)=>{
  if(y===null||series[i].baseline){pen=false;return;}
  if(series[i].sourceChanged||series[i].gap)pen=false;
  line+=(pen?'L':'M')+x+','+y;pen=true;
  if(i>0&&series[i-1].baseline&&!series[i].gap)baselineLine+='M'+points[i-1].join(',')+'L'+x+','+y;
 });
 return {points,line,baselineLine};
}
function installChartDefaultRange(history={points:[]},now=Date.now()){
 const observations=(history.points||[]).filter(p=>Number.isSafeInteger(p.observed_at)&&p.observed_at>0&&p.observed_at*1000<=now&&
  (history.metric==='concurrent_players'?Number.isSafeInteger(p.value)&&p.value>=0:Number.isSafeInteger(chartObservationTotal(p))&&chartObservationTotal(p)>=0));
 const times=[...new Set(observations.map(p=>p.observed_at))].sort((a,b)=>a-b);
 if(!times.length)return 2;
 const days=new Set(times.map(t=>Math.floor(t/86400))),base=days.size<=2?2:days.size<=7?7:30;
 // Include the latest two real observations, even when updates are sparse or old.
 const oldestNeeded=times[Math.max(0,times.length-2)],age=(now-oldestNeeded*1000)/86400000;
 return [2,7,30,90,180,365].find(range=>range>=base&&range>=age)||365;
}
function chartNearestPoint(points,x){
 let low=0,high=points.length;
 while(low<high){const mid=(low+high)>>>1;if(points[mid][0]<x)low=mid+1;else high=mid;}
 if(low===0)return 0;if(low===points.length)return low-1;
 return x-points[low-1][0]<=points[low][0]-x?low-1:low;
}
// Summaries describe only selected saved observations, never interpolated missing days.
function chartPeriodSummary(points){
 const latest=points.at(-1)||null,valid=points.filter(p=>p.value!==null&&Number.isFinite(p.value));
 return {latest:latest?.value??null,peak:valid.length?valid.reduce((n,p)=>Math.max(n,p.value),-Infinity):null,observations:points.length};
}
function chartHistoryCSV(points,metric='installs',mode='daily'){
 const players=metric==='concurrent_players';
 const rows=[players?['Observed at (UTC)','Concurrent players','Status']:['Observed at (UTC)',metric==='reviews'?'Total reviews':metric==='owners'?'Estimated owners (lower bound)':'Total installs','Average change per day','Interval days','Status']];
 for(const p of points){const status=p.sourceChanged?'source_changed':p.baseline?'baseline':p.revised?'total_revised':p.value===null?'unavailable':p.bucket?'bucket_peak':'observed';
  rows.push(players?[p.date.toISOString(),p.value??'',status]:[p.date.toISOString(),p.total??'',mode==='daily'?(p.value??''):'',p.interval||'',status]);
 }
 return rows.map(row=>row.map(value=>'"'+String(value).replaceAll('"','""')+'"').join(',')).join('\r\n')+'\r\n';
}
function chartObservationNote(point,players=false,growth=true){
 if(!point)return 'No saved observation in this period.';
 if(players)return point.bucket?'Peak in '+Math.ceil(point.bucket/60)+' minute bucket · UTC':'Concurrent players · UTC';
 if(point.sourceChanged)return 'Source changed · new baseline · UTC';
 if(point.baseline)return 'Baseline · daily change unavailable';
 if(point.revised)return growth?'Total revised; growth unavailable':'Reported total revised · UTC';
 if(!growth)return point.gap?'Cumulative total · missing days before this reading · UTC':'Cumulative total · UTC';
 if(point.gap)return 'Missing daily readings · interval average over '+Number(point.interval.toFixed(2))+' days · UTC';
 if(point.interval>0)return 'Average over '+(point.interval<1?Number((point.interval*24).toFixed(2))+' hours':Number(point.interval.toFixed(2))+' days')+' · UTC';
 return 'Daily change unavailable';
}
function chartSelectionIndex(points,observedAt){
 if(!points.length)return -1;
 if(!Number.isFinite(observedAt))return points.length-1;
 return chartNearestPoint(points.map(point=>[Number(point.date)]),observedAt);
}
// Pointer events can arrive faster than display refresh. Keep only the newest
// coordinate, and release all pending work when a plot is replaced or closed.
function bindChartInteraction(svg,points,width,{select,hide,getIndex}){
 let frame=0,pointerX=null;
 function cancelPointer(){if(frame)cancelAnimationFrame(frame);frame=0;pointerX=null;}
 function applyPointer(){frame=0;const x=pointerX;pointerX=null;if(x===null)return;const rect=svg.getBoundingClientRect();if(rect.width>0)select(chartNearestPoint(points,(x-rect.left)/rect.width*width));}
 svg.onpointermove=e=>{pointerX=e.clientX;if(!frame)frame=requestAnimationFrame(applyPointer);};
 svg.onpointerdown=e=>{cancelPointer();svg.focus({preventScroll:true});pointerX=e.clientX;applyPointer();};
 svg.onpointerleave=()=>{cancelPointer();if(document.activeElement!==svg)hide();};
 svg.onpointercancel=()=>{cancelPointer();hide();};
 svg.onfocus=()=>select(getIndex());
 svg.onblur=()=>{cancelPointer();hide();};
 svg.onkeydown=e=>{const index=getIndex(),target={ArrowLeft:index-1,ArrowRight:index+1,Home:0,End:points.length-1}[e.key];if(target!==undefined){e.preventDefault();cancelPointer();select(target);}else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();cancelPointer();hide();}};
 return ()=>{cancelPointer();for(const event of ['pointermove','pointerdown','pointerleave','pointercancel','focus','blur','keydown'])svg['on'+event]=null;};
}
function installHistoryChart(metric='installs'){return '<aside class="demo-chart interactive-install-chart"><div class="chart-heading"><strong>'+ (metric==='players'?'Player history':metric==='reviews'?'Review history':'Install history') +'</strong><span>Uploaded data</span><button type="button" class="chart-export" data-chart-export title="Download the selected saved observations as CSV" aria-label="Export selected chart observations as CSV">CSV ↓</button></div><div class="chart-periods" role="group" aria-label="Chart controls">'+chartRangeButtons('chart')+(metric==='players'?'':'<button type="button" class="chart-mode-switch" data-chart-switch role="switch" aria-checked="false" aria-label="'+(metric==='reviews'?'Show total reviews':'Show lifetime install totals')+'" title="'+(metric==='reviews'?'Switch between daily review growth and total reviews':'Switch between daily estimates and lifetime install totals')+'"><span class="chart-switch-track" aria-hidden="true"><i></i></span><span aria-hidden="true">Total</span></button>')+'</div><div class="chart-summary" aria-label="Selected period summary"></div><div class="install-plot"></div></aside>';}

function mountInstallChart(root,history={points:[]}){
 if(!root)return;root.chartCleanup?.();const reviews=history.metric==='reviews',players=history.metric==='concurrent_players',estimated=!players&&history.estimated===true;let series=[],index=0,min=0,max=1,lastSelected=-1,chartWidth=360,chartHeight=110,geometry=null;
 let interactionCleanup=null,observer=null,disposed=false,suspended=false;
 root.chartCleanup=()=>{disposed=true;observer?.disconnect();interactionCleanup?.();interactionCleanup=null;root.onclick=null;};
 root.chartSuspend=()=>{if(disposed||suspended)return;suspended=true;observer?.disconnect();interactionCleanup?.();interactionCleanup=null;};
 root.chartResume=()=>{if(disposed||!suspended||!root.isConnected)return;suspended=false;render(selectedDays,true);observer?.observe(root);};
 let mode=root.dataset.chartMode==='total'?'total':'daily',selectedDays=Number(root.dataset.chartDays)||installChartDefaultRange(history);
 const modeToggle=root.querySelector('.chart-mode-switch');if(modeToggle){modeToggle.hidden=players;modeToggle.setAttribute('aria-label',reviews?'Show total reviews':'Show lifetime install totals');modeToggle.title=reviews?'Switch between daily review growth and total reviews':'Switch between daily estimates and lifetime install totals';}

 const dateFormatter=new Intl.DateTimeFormat(undefined,{month:'short',day:'numeric',year:'numeric',...(players?{hour:'2-digit',minute:'2-digit'}:{}),timeZone:'UTC'}),formatDate=d=>dateFormatter.format(d);
 function hide(){lastSelected=-1;const tip=root.querySelector('.install-tooltip');if(tip)tip.hidden=true;root.querySelector('.chart-cursor')?.setAttribute('display','none');}
 function select(i){if(!series.length)return;index=Math.max(0,Math.min(series.length-1,i));if(index===lastSelected)return;lastSelected=index;const p=series[index],svg=root.querySelector('.install-plot>svg'),px=geometry.points[index][0],y=geometry.points[index][1]??chartHeight-26;
  const cursor=root.querySelector('.chart-cursor');cursor.removeAttribute('display');for(const k of ['x1','x2'])cursor.querySelector('line').setAttribute(k,px);cursor.querySelector('rect').setAttribute('x',px-9);const circle=cursor.querySelector('circle');circle.classList.toggle('install-baseline',!!p.baseline);circle.setAttribute('cx',px);circle.setAttribute('cy',y);circle.setAttribute('display',p.value===null&&!p.baseline?'none':'inline');
  const tip=root.querySelector('.install-tooltip');tip.hidden=false;tip.querySelector('time').textContent=formatDate(p.date);tip.querySelector('strong').textContent=p.baseline?p.total.toLocaleString():p.value===null?'—':Math.round(p.value).toLocaleString();tip.querySelector('.tooltip-label').textContent=players?'Players':p.baseline?'Saved total':svg.dataset.growth==='true'?(reviews?'Reviews / day':'Est. / day'):reviews?'Total reviews':estimated?'Owner lower bound':'Total installs';tip.querySelector('small').textContent=chartObservationNote(p,players,svg.dataset.growth==='true');
  const plot=root.querySelector('.install-plot'),width=plot.clientWidth,tipWidth=tip.offsetWidth;tip.style.left=Math.max(4,Math.min(width-tipWidth-4,px/chartWidth*width-tipWidth/2))+'px';svg.setAttribute('aria-valuenow',index+1);svg.setAttribute('aria-valuetext',tip.innerText);
 }
 function render(days,preserveSelection=false){const selectedAt=preserveSelection&&series[index]?Number(series[index].date):null,restoreTooltip=preserveSelection&&lastSelected>=0,restoreFocus=preserveSelection&&document.activeElement===root.querySelector('.install-plot>svg');interactionCleanup?.();interactionCleanup=null;lastSelected=-1;selectedDays=days;root.dataset.chartDays=String(days);root.dataset.chartMode=mode;if(modeToggle)modeToggle.setAttribute('aria-checked',String(mode==='total'));const data=players?playerChartSeries(history,days):installChartSeries(history,days,Date.now(),mode);series=data.points;index=chartSelectionIndex(series,selectedAt);root.querySelector('.chart-heading strong').textContent=players?'Player history':reviews?(data.growth?'Daily reviews':'Total reviews'):data.growth?(estimated?'Estimated owner changes':'Estimated daily installs'):data.latest?(estimated?'Owner estimate · lower bound':'Total installs'):'Install history';const savedLabel=root.querySelector('.chart-heading>span');savedLabel.textContent=data.latest?'Saved '+new Intl.DateTimeFormat(undefined,{month:'short',day:'numeric',timeZone:'UTC'}).format(new Date(data.latest.observed_at*1000)):'No saved data';savedLabel.title=data.latest?'Latest saved observation: '+formatDate(new Date(data.latest.observed_at*1000))+' UTC':'No verified observations are available.';for(const b of root.querySelectorAll('[data-chart-period]'))b.setAttribute('aria-pressed',String(Number(b.dataset.chartPeriod)===days));const plot=root.querySelector('.install-plot');
  chartWidth=Math.max(160,Math.round(plot.clientWidth||360));chartHeight=Number(getComputedStyle(root).getPropertyValue('--install-plot-height'))||110;
  const summary=chartPeriodSummary(series),summaryBox=root.querySelector('.chart-summary'),unit=players?'players':reviews?'reviews':estimated?'owners':'installs';
  if(summaryBox){summaryBox.replaceChildren();summaryBox.title=players?'Concurrent player observations, not daily changes.':'Daily rates average the interval between saved totals. Missing readings are not zero.';for(const [label,value] of [[players&&data.grouped?'Latest bucket peak':data.growth&&!players?'Latest / day':'Latest '+unit,summary.latest],[data.growth&&!players?'Peak / day':'Highest '+unit,summary.peak],[players&&data.grouped?'Time buckets':'Saved observations',summary.observations]]){const cell=document.createElement('div'),small=document.createElement('small'),strong=document.createElement('strong');small.textContent=label;strong.textContent=value===null?'—':Math.round(value).toLocaleString();cell.append(small,strong);if(summaryBox.children.length===0)cell.title=chartObservationNote(series.at(-1),players,data.growth);else if(summaryBox.children.length===1)cell.title=data.growth&&!players?'Highest interval-average rate among the saved observations in this period.':'Highest saved value in this period.';else cell.title=players&&data.grouped?'Number of displayed time buckets; each shows its saved peak.':'Number of actual saved observations; missing days are not filled with zero.';summaryBox.append(cell);}}
  const exportButton=root.querySelector('[data-chart-export]');if(exportButton)exportButton.disabled=!series.length;
  if(!series.length){
   plot.replaceChildren();const box=document.createElement('div');box.className='install-history-empty';const title=document.createElement('strong'),note=document.createElement('span');
   if(players){title.textContent=history.unavailable?'History temporarily unavailable':data.latest?'No observations in this period':'Waiting for first upload';note.textContent=data.latest?'Choose a longer period to see saved player observations.':'Player history appears when the chart file is uploaded.';}
   else if(!data.latest){title.textContent=history.unavailable?'History temporarily unavailable':'Waiting for first upload';note.textContent=reviews?'The chart appears after the first saved review count.':'The chart appears when install history is uploaded.';}
   else{title.textContent=data.latest.total_installs.toLocaleString()+(reviews?' reviews':estimated?' estimated owners':' installs');note.textContent='No observations in this period. Last saved total: '+formatDate(new Date(data.latest.observed_at*1000))+'. Choose a longer period.';}
   box.append(title,note);plot.append(box);return;
  }
  const peak=series.reduce((peak,p)=>Math.max(peak,p.value??0),1),step=10**Math.floor(Math.log10(peak));max=Math.ceil(peak/step)*step;min=0;if(players||!data.growth){const measured=series.filter(p=>p.value!==null).map(p=>p.value);if(measured.length){const low=measured.reduce((a,b)=>Math.min(a,b)),high=measured.reduce((a,b)=>Math.max(a,b)),spread=Math.max(1,high-low,high*.05),unit=10**Math.floor(Math.log10(spread));min=Math.max(0,Math.floor((low-spread*.15)/unit)*unit);max=Math.ceil((high+spread*.15)/unit)*unit;if(max<=min)max=min+unit;}}
  geometry=installChartGeometry(series,data.start,data.end,min,max,chartWidth,chartHeight);const pts=geometry.points,line=geometry.line,bottom=chartHeight-26,right=chartWidth-8;
  const compact=n=>new Intl.NumberFormat(undefined,{notation:'compact',maximumFractionDigits:1}).format(n),axis=d=>new Intl.DateTimeFormat(undefined,players&&data.end-data.start<3*86400000?{hour:'2-digit',minute:'2-digit',hour12:false,timeZone:'UTC'}:{month:'short',day:'numeric',timeZone:'UTC'}).format(d);
  plot.innerHTML=`<svg viewBox="0 0 ${chartWidth} ${chartHeight}" role="slider" tabindex="0" aria-label="${players?'Player':reviews?'Review':'Install'} history. Use arrow keys to explore observations" aria-valuemin="1" aria-valuemax="${series.length}" aria-valuenow="${series.length}" data-start="${data.start}" data-end="${data.end}" data-growth="${data.growth}">${[14,(14+bottom)/2,bottom].map((y,i)=>`<line x1="36" x2="${right}" y1="${y}" y2="${y}"/><text x="0" y="${y+3}">${compact(max-(max-min)*i/2)}</text>`).join('')}<path class="install-line" d="${line}" fill="none"/>${geometry.baselineLine?`<path class="install-baseline-line" d="${geometry.baselineLine}" fill="none"/>`:''}${pts.map((p,i)=>p[1]===null?'':`<circle class="${series[i].baseline?'install-baseline':'install-observation'}" cx="${p[0]}" cy="${p[1]}" r="${series[i].baseline?3.8:data.growth?2.7:4.5}"/>`).join('')}${!data.growth&&series.length===1&&series[0].value!==null?`<text class="first-snapshot-value" x="${pts[0][0]-8}" y="${Math.min(bottom-8,pts[0][1]+18)}" text-anchor="end">${compact(series[0].total)}</text>`:''}<g class="chart-cursor" display="none"><rect y="8" width="18" height="${bottom-8}"/><line y1="8" y2="${bottom}"/><circle r="5"/></g><text x="36" y="${chartHeight-4}">${axis(data.start)}</text><text x="${right}" y="${chartHeight-4}" text-anchor="end">${axis(data.end)}</text></svg><div class="install-tooltip" hidden><time></time><span><i></i><b class="tooltip-label"></b><strong></strong></span><small></small></div>${players?'<p class="install-history-note"></p>':series.some(p=>p.gap)?'<p class="install-history-note">Gaps are missing readings. Rates across gaps are interval averages, not daily measurements.</p>':series.some(p=>p.baseline)?'<p class="install-history-note">Hollow marker: baseline total, not zero daily '+(reviews?'reviews':estimated?'owners':'installs')+'.</p>':!data.growth?'<p class="install-history-note">Recorded lifetime totals · only saved observations are shown.</p>':''}`;
  if(players)plot.querySelector('.install-history-note').textContent=history.points.length===1?'One saved observation · more uploads will build the trend.':data.grouped?'Concurrent players · bucket peaks · UTC':series.length+' saved observations · available coverage shown · UTC';
  const svg=plot.querySelector('svg');interactionCleanup=bindChartInteraction(svg,pts,chartWidth,{select,hide,getIndex:()=>index});
  if(restoreFocus)svg.focus({preventScroll:true});else if(restoreTooltip)select(index);
 }
 root.onclick=e=>{if(e.target.closest('[data-chart-export]')){if(!series.length)return;const url=URL.createObjectURL(new Blob([chartHistoryCSV(series,players?'concurrent_players':reviews?'reviews':estimated?'owners':'installs',mode)],{type:'text/csv;charset=utf-8'})),link=document.createElement('a');link.href=url;link.download=(players?'players':reviews?'reviews':estimated?'owners':'installs')+'-'+selectedDays+'d.csv';link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);return;}const metric=e.target.closest('[data-chart-switch]');if(metric&&!players){mode=mode==='total'?'daily':'total';render(selectedDays);return;}const button=e.target.closest('[data-chart-period]');if(button)render(Number(button.dataset.chartPeriod));};render(selectedDays);
 if(typeof ResizeObserver!=='undefined'){observer=new ResizeObserver(()=>{if(disposed||suspended)return;if(!root.isConnected){root.chartSuspend();return;}const width=Math.max(160,Math.round(root.querySelector('.install-plot').clientWidth||360)),height=Number(getComputedStyle(root).getPropertyValue('--install-plot-height'))||110;if(width!==chartWidth||height!==chartHeight)render(selectedDays,true);});observer.observe(root);}
}

/* Steam timestamps are exact observations, never daily install differences. */
function playerChartSeries(history,days,now=Date.now()){
 let end=now,start=end-days*86400000;
 const observations=(history.points||[]).filter(p=>Number.isSafeInteger(p.observed_at)&&p.observed_at>0&&p.observed_at*1000<=end&&(p.value===null||(Number.isSafeInteger(p.value)&&p.value>=0)));
 const samples=[...new Map(observations.map(p=>[p.observed_at,p])).values()].sort((a,b)=>a.observed_at-b.observed_at);
 let points=samples.filter(p=>p.observed_at*1000>=start&&p.observed_at*1000<=end).map(p=>({date:new Date(p.observed_at*1000),value:p.value,total:p.value}));
 if(points.length>1){start=Number(points[0].date);end=Number(points.at(-1).date);}else if(points.length===1){const center=Number(points[0].date);start=center-1800000;end=center+1800000;}
 const grouped=points.length>720;
 if(grouped){const buckets=new Map(),interval=(end-start)/720;for(const p of points){const key=Math.min(719,Math.floor((p.date-start)/interval)),previous=buckets.get(key);if(!previous||previous.value===null||p.value!==null&&p.value>previous.value)buckets.set(key,{...p,bucket:interval/1000});}points=[...buckets.values()];}
 return {growth:samples.length>1,latest:samples.at(-1)||null,points,start,end,grouped};
}
