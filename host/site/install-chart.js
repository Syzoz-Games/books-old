/* Shared chart for install totals, daily review totals and concurrent players. */
function chartObservationTotal(point){return point.total??point.total_installs;}
function installChartSeries(history,days,now=Date.now(),mode='daily'){
 const day=86400000,end=now,start=end-days*day;
 const observations=(history?.points||[]).map(p=>({...p,total_installs:chartObservationTotal(p)})).filter(p=>Number.isSafeInteger(p.observed_at)&&p.observed_at>0&&p.observed_at*1000<=end&&Number.isSafeInteger(p.total_installs)&&p.total_installs>=0);
 const points=[...new Map(observations.map(p=>[p.observed_at,p])).values()].sort((a,b)=>a.observed_at-b.observed_at);
 const growth=mode==='daily';
 return {growth,latest:points.at(-1)||null,points:points.flatMap((p,i)=>{
  const at=p.observed_at*1000;if(at<start||at>end)return [];
  const candidate=points[i-1],sourceChanged=!!candidate&&(p.source??null)!==(candidate.source??null),prev=sourceChanged?null:candidate,elapsed=prev?(p.observed_at-prev.observed_at)/86400:0;
  const change=prev?p.total_installs-prev.total_installs:null;
  return [{date:new Date(at),total:p.total_installs,value:growth?(elapsed>0&&change>=0?change/elapsed:null):p.total_installs,interval:elapsed,baseline:growth&&!prev,revised:change!==null&&change<0,sourceChanged}];
 }),start,end};
}
// Baseline is an observation without a prior total, not a measured zero.
function installChartGeometry(series,start,end,min,max){
 const points=series.map(p=>[36+(p.date-start)/(end-start||1)*316,p.value===null?(p.baseline?78:null):78-(p.value-min)/(max-min||1)*64]);
 let line='',baselineLine='',pen=false;
 points.forEach(([x,y],i)=>{
  if(y===null||series[i].baseline){pen=false;return;}
  if(series[i].sourceChanged)pen=false;
  line+=(pen?'L':'M')+x+','+y;pen=true;
  if(i>0&&series[i-1].baseline)baselineLine+='M'+points[i-1].join(',')+'L'+x+','+y;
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
function installHistoryChart(metric='installs'){return '<aside class="demo-chart interactive-install-chart"><div class="chart-heading"><strong>'+ (metric==='players'?'Player history':metric==='reviews'?'Review history':'Install history') +'</strong><span>Uploaded data</span></div><div class="chart-periods" role="group" aria-label="Chart controls">'+chartRangeButtons('chart')+(metric==='players'?'':'<button type="button" class="chart-mode-switch" data-chart-switch role="switch" aria-checked="false" aria-label="Show lifetime install totals" title="Switch between daily estimates and lifetime install totals"><span class="chart-switch-track" aria-hidden="true"><i></i></span><span aria-hidden="true">Total</span></button>')+'</div><div class="install-plot"></div></aside>';}

function mountInstallChart(root,history={points:[]}){
 if(!root)return;const reviews=history.metric==='reviews',players=history.metric==='concurrent_players',estimated=!players&&history.estimated===true;let series=[],index=0,min=0,max=1,lastSelected=-1;
 let mode=root.dataset.chartMode==='total'?'total':'daily',selectedDays=Number(root.dataset.chartDays)||installChartDefaultRange(history);
 const modeToggle=root.querySelector('.chart-mode-switch');if(modeToggle){modeToggle.hidden=players;modeToggle.setAttribute('aria-label',reviews?'Show total reviews':'Show lifetime install totals');modeToggle.title=reviews?'Switch between daily review growth and total reviews':'Switch between daily estimates and lifetime install totals';}
 const dateFormatter=new Intl.DateTimeFormat(undefined,{month:'short',day:'numeric',year:'numeric',...(players?{hour:'2-digit',minute:'2-digit'}:{}),timeZone:'UTC'}),formatDate=d=>dateFormatter.format(d);
 function hide(){lastSelected=-1;const tip=root.querySelector('.install-tooltip');if(tip)tip.hidden=true;root.querySelector('.chart-cursor')?.setAttribute('display','none');}
 function select(i){if(!series.length)return;index=Math.max(0,Math.min(series.length-1,i));if(index===lastSelected)return;lastSelected=index;const p=series[index],svg=root.querySelector('svg'),x=Number(svg.dataset.start),end=Number(svg.dataset.end),px=36+(p.date-x)/(end-x||1)*316,y=p.value===null?78:78-(p.value-min)/(max-min||1)*64;
  const cursor=root.querySelector('.chart-cursor');cursor.removeAttribute('display');for(const k of ['x1','x2'])cursor.querySelector('line').setAttribute(k,px);cursor.querySelector('rect').setAttribute('x',px-9);const circle=cursor.querySelector('circle');circle.classList.toggle('install-baseline',!!p.baseline);circle.setAttribute('cx',px);circle.setAttribute('cy',y);circle.setAttribute('display',p.value===null&&!p.baseline?'none':'inline');
  const tip=root.querySelector('.install-tooltip');tip.hidden=false;tip.querySelector('time').textContent=formatDate(p.date);tip.querySelector('strong').textContent=p.baseline?p.total.toLocaleString():p.value===null?'—':Math.round(p.value).toLocaleString();tip.querySelector('.tooltip-label').textContent=players?'Players':p.baseline?'Saved total':svg.dataset.growth==='true'?(reviews?'Reviews / day':'Est. / day'):reviews?'Total reviews':estimated?'Owner lower bound':'Total installs';tip.querySelector('small').textContent=players?(p.bucket?'Peak in '+Math.ceil(p.bucket/60)+' minute bucket · UTC':'Concurrent players · UTC'):p.sourceChanged?'Source changed · new baseline · UTC':p.baseline?'Baseline · daily change unavailable':p.revised?(svg.dataset.growth==='true'?'Total revised; growth unavailable':'Reported total revised · UTC'):svg.dataset.growth!=='true'?'Cumulative total · UTC':p.interval>0?'Average over '+(p.interval<1?Number((p.interval*24).toFixed(2))+' hours':Number(p.interval.toFixed(2))+' days')+' · UTC':'Daily change unavailable';
  const plot=root.querySelector('.install-plot'),width=plot.clientWidth;tip.style.left=Math.max(4,Math.min(width-tip.offsetWidth-4,px/360*width-tip.offsetWidth/2))+'px';svg.setAttribute('aria-valuenow',index+1);svg.setAttribute('aria-valuetext',tip.innerText);
 }
 function render(days){lastSelected=-1;selectedDays=days;root.dataset.chartDays=String(days);root.dataset.chartMode=mode;if(modeToggle)modeToggle.setAttribute('aria-checked',String(mode==='total'));const data=players?playerChartSeries(history,days):installChartSeries(history,days,Date.now(),mode);series=data.points;index=series.length-1;root.querySelector('.chart-heading strong').textContent=players?'Player history':reviews?(data.growth?'Daily reviews':'Total reviews'):data.growth?(estimated?'Estimated owner changes':'Estimated daily installs'):data.latest?(estimated?'Owner estimate · lower bound':'Total installs'):'Install history';root.querySelector('.chart-heading>span').textContent=players?(history.points?.length?'Saved history':'Uploaded data'):history.points?.length===1?'1 snapshot':'Uploaded data';for(const b of root.querySelectorAll('[data-chart-period]'))b.setAttribute('aria-pressed',String(Number(b.dataset.chartPeriod)===days));const plot=root.querySelector('.install-plot');
  if(!series.length){
   plot.replaceChildren();const box=document.createElement('div');box.className='install-history-empty';const title=document.createElement('strong'),note=document.createElement('span');
   if(players){title.textContent=history.unavailable?'History temporarily unavailable':data.latest?'No observations in this period':'Waiting for first upload';note.textContent=data.latest?'Choose a longer period to see saved player observations.':'Player history appears when the chart file is uploaded.';}
   else if(!data.latest){title.textContent=history.unavailable?'History temporarily unavailable':'Waiting for first upload';note.textContent=reviews?'The chart appears after the first saved review count.':'The chart appears when install history is uploaded.';}
   else{title.textContent=data.latest.total_installs.toLocaleString()+(reviews?' reviews':estimated?' estimated owners':' installs');note.textContent='No observations in this period. Last saved total: '+formatDate(new Date(data.latest.observed_at*1000))+'. Choose a longer period.';}
   box.append(title,note);plot.append(box);return;
  }
  const peak=series.reduce((peak,p)=>Math.max(peak,p.value??0),1),step=10**Math.floor(Math.log10(peak));max=Math.ceil(peak/step)*step;min=0;if(players||!data.growth){const measured=series.filter(p=>p.value!==null).map(p=>p.value);if(measured.length){const low=measured.reduce((a,b)=>Math.min(a,b)),high=measured.reduce((a,b)=>Math.max(a,b)),spread=Math.max(1,high-low,high*.05),unit=10**Math.floor(Math.log10(spread));min=Math.max(0,Math.floor((low-spread*.15)/unit)*unit);max=Math.ceil((high+spread*.15)/unit)*unit;if(max<=min)max=min+unit;}}
  const geometry=installChartGeometry(series,data.start,data.end,min,max),pts=geometry.points,line=geometry.line;
  const compact=n=>new Intl.NumberFormat(undefined,{notation:'compact',maximumFractionDigits:1}).format(n),axis=d=>new Intl.DateTimeFormat(undefined,players&&data.end-data.start<3*86400000?{hour:'2-digit',minute:'2-digit',hour12:false,timeZone:'UTC'}:{month:'short',day:'numeric',timeZone:'UTC'}).format(d);
  plot.innerHTML=`<svg viewBox="0 0 360 104" role="slider" tabindex="0" aria-label="${players?'Player':reviews?'Review':'Install'} history. Use arrow keys to explore observations" aria-valuemin="1" aria-valuemax="${series.length}" aria-valuenow="${series.length}" data-start="${data.start}" data-end="${data.end}" data-growth="${data.growth}">${[14,46,78].map((y,i)=>`<line x1="36" x2="352" y1="${y}" y2="${y}"/><text x="0" y="${y+3}">${compact(max-(max-min)*i/2)}</text>`).join('')}<path class="install-line" d="${line}" fill="none"/>${geometry.baselineLine?`<path class="install-baseline-line" d="${geometry.baselineLine}" fill="none"/>`:''}${pts.map((p,i)=>p[1]===null?'':`<circle class="${series[i].baseline?'install-baseline':'install-observation'}" cx="${p[0]}" cy="${p[1]}" r="${series[i].baseline?3.8:data.growth?2.7:4.5}"/>`).join('')}${!data.growth&&series.length===1&&series[0].value!==null?`<text class="first-snapshot-value" x="${pts[0][0]-8}" y="${Math.min(70,pts[0][1]+18)}" text-anchor="end">${compact(series[0].total)}</text>`:''}<g class="chart-cursor" display="none"><rect y="8" width="18" height="70"/><line y1="8" y2="78"/><circle r="5"/></g><text x="36" y="100">${axis(data.start)}</text><text x="352" y="100" text-anchor="end">${axis(data.end)}</text></svg><div class="install-tooltip" hidden><time></time><span><i></i><b class="tooltip-label"></b><strong></strong></span><small></small></div>${players?'<p class="install-history-note"></p>':series.some(p=>p.baseline)?'<p class="install-history-note">Hollow marker: baseline total, not zero daily '+(reviews?'reviews':estimated?'owners':'installs')+'.</p>':!data.growth?'<p class="install-history-note">Recorded lifetime totals · only saved observations are shown.</p>':''}`;
  if(players)plot.querySelector('.install-history-note').textContent=history.points.length===1?'One saved observation · more uploads will build the trend.':data.grouped?'Concurrent players · bucket peaks · UTC':series.length+' saved observations · available coverage shown · UTC';
  const svg=plot.querySelector('svg');svg.onpointermove=e=>{const r=svg.getBoundingClientRect(),x=(e.clientX-r.left)/r.width*360;select(chartNearestPoint(pts,x));};svg.onpointerleave=()=>{if(document.activeElement!==svg)hide();};svg.onfocus=()=>select(index);svg.onblur=hide;svg.onkeydown=e=>{const target={ArrowLeft:index-1,ArrowRight:index+1,Home:0,End:series.length-1}[e.key];if(target!==undefined){e.preventDefault();select(target);}else if(e.key==='Escape'){e.preventDefault();e.stopPropagation();hide();}};
 }
 root.onclick=e=>{const metric=e.target.closest('[data-chart-switch]');if(metric&&!players){mode=mode==='total'?'daily':'total';render(selectedDays);return;}const button=e.target.closest('[data-chart-period]');if(button)render(Number(button.dataset.chartPeriod));};render(selectedDays);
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
