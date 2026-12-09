(function () {
  'use strict';
  const COUNT = new Intl.NumberFormat();
  const count = value => value !== null && value !== undefined && value !== '' && Number.isSafeInteger(Number(value)) && Number(value) >= 0 ? Number(value) : null;
  const number = value => count(value) === null ? '—' : COUNT.format(Number(value));
  function safeRunUrl(value) {
    try {
      const url = new URL(value);
      return url.protocol === 'https:' && url.hostname === 'github.com' && !url.username && !url.password && /^\/Syzoz-Games\/books-old\/actions\/runs\/[1-9][0-9]*\/?$/.test(url.pathname) ? url.href : null;
    } catch (_) { return null; }
  }
  function stageState(stage, paused) {
    if (stage.state === 'done') return 'complete';
    if (stage.state === 'running') return paused ? 'paused' : 'running';
    return 'waiting';
  }
  function deliveryModel(stage) {
    const delivery=stage.delivery||{},collectors=delivery.collectors;
    if(delivery.mode!=='artifact'||!collectors)return null;
    const expected=count(collectors.expected),applied=count(collectors.applied);
    const observed=count(delivery.observed_at),observedDate=observed===null?null:new Date(observed*1000);
    const observation=observedDate&&Number.isFinite(observedDate.getTime())?'Uploads checked '+observedDate.toLocaleTimeString(undefined,{hour:'2-digit',minute:'2-digit',second:'2-digit',timeZone:'UTC'})+' UTC.':'Upload status has not been checked yet.';
    const metrics=[['Queued',number(collectors.queued)],['Saving now',number(collectors.applying)],['Saved',number(collectors.applied)]];
    const received=count(collectors.received);
    const collected=expected>0&&received!==null&&received>=expected;
    const collection=stage.state==='pending'?'Not started':collected?'All results received':received===null?'Checking uploads':number(received)+' / '+number(expected)+' received';
    const rankings=delivery.ranking_result;
    let rankingNote='';
    if(rankings){
      rankingNote=count(rankings.applied)===1?'Rankings · Saved with this cycle':count(rankings.applying)>0?'Rankings · Saving':
        count(rankings.received)>0?'Rankings · Received, queued for saving':'Rankings · Collected alongside games';
      if(count(rankings.received)===null&&count(rankings.applied)!==1&&!(count(rankings.applying)>0))rankingNote='Rankings · Included in Steam collection';
    }
    return {expected,metrics,observation,collected,collection,progress:expected>0&&applied!==null?{value:Math.min(applied,expected),max:expected}:null,
      caption:number(applied)+' / '+number(expected)+' results saved to database',
      waiting:count(collectors.awaiting_results)===null?'Waiting for the server to detect uploaded results.':
        collected?'Collection is complete. Database saving continues independently.':number(collectors.awaiting_results)+' uploads still expected.',rankingNote};
  }
  function stageModel(provider, stage, paused) {
    const state = stageState(stage, paused);
    const model = {state, label:{complete:'Completed',paused:'Paused',running:provider === 'index' ? 'Indexing' : 'Active stage',waiting:'Waiting'}[state],metrics:[],progress:null,run:null,deferred:0,delivery:deliveryModel(stage)};
    if(provider!=='index'&&stage.state==='running'&&!paused&&model.delivery?.collected)model.label=count(stage.delivery.collectors.applied)===count(stage.delivery.collectors.expected)?'Finishing':'Saving to database';
    if (provider === 'index') {
      model.metrics.push(['Search remaining',number(stage.search_pending)],['Growth remaining',number(stage.growth_pending)]);
      const work = count(stage.search_pending) > 0 ? 'Updating search' : count(stage.growth_pending) > 0 ? 'Updating install growth' : 'Checking completion';
      model.description=stage.state==='done'?'Search and growth indexes are up to date.':stage.state==='running'?work:'Starts after Google Play and Steam are saved.';
      return model;
    }
    const discovery = stage.discovery || {}, refresh = stage.refresh || {};
    const done=count(discovery.pages_done),total=count(discovery.pages_total);
    if(total !== null && total > 0 && done !== null) model.progress={value:Math.min(done,total),max:total,caption:number(done)+' / '+number(total)};
    model.metrics.push(['Discovery identities saved',number(discovery.identities_processed)]);
    model.metrics.push(['Refresh batches saved',number(refresh.batches_done)]);
    model.metrics.push(['Refresh batches remaining',number(refresh.batches_pending)]);
    model.metrics.push(['Refresh assignments',refresh.scan_done ? 'Ready' : !count(refresh.ids_scanned) ? 'Not prepared' : 'Preparing']);
    model.deferred=count(stage.deferred_observations)||0;

    model.run=safeRunUrl(stage.run && stage.run.url);
    return model;
  }
  if (typeof module !== 'undefined' && module.exports) module.exports={safeRunUrl,stageModel,stageState,deliveryModel};
  if (typeof document === 'undefined') return;
  const byId=id=>document.getElementById(id);
  if(!byId('pipeline-title')) return;
  let snapshot=null, csrf=document.querySelector('meta[name="sync-csrf"]')?.content||'', request=null, generation=0, timer=null, command=false, disposed=false;
  const error=byId('pipeline-error'),feedback=byId('pipeline-feedback'),toggle=byId('pipeline-toggle'),refresh=byId('pipeline-refresh');
  function text(node,value){if(node.textContent!==value)node.textContent=value;}
  function notice(node,message){text(node,message);node.hidden=!message;}
  function controls(){refresh.disabled=!!request||command;toggle.disabled=!snapshot||!csrf||!!request||command;}
  function metrics(node,rows){node.replaceChildren();for(const [label,value] of rows){const item=document.createElement('div');item.className='pipeline-metric';const term=document.createElement('dt'),description=document.createElement('dd');term.textContent=label;description.textContent=value;item.append(term,description);node.append(item);}}
  function render(data){
    if(data.schema!==2||typeof data.paused!=='boolean'||!data.stages||!['google_play','steam','index'].every(key=>data.stages[key]&&['pending','running','done'].includes(data.stages[key].state))) throw new Error('The server returned an unsupported pipeline status.');
    snapshot=data;if(typeof data.csrf==='string') csrf=data.csrf;
    const cycle=data.cycle,controller=data.controller||{};
    let state=data.paused?'paused':cycle&&!['done','superseded'].includes(cycle.state)?'running':'waiting';
    let label=data.paused?'Paused':cycle&&!['done','superseded'].includes(cycle.state)?'Cycle active':'Ready for next cycle';
    if(!data.paused&&['retry_backoff','awaiting_dispatch_visibility','awaiting_dispatch_registration'].includes(controller.state)){state='waiting';label=controller.state==='retry_backoff'?'Retry scheduled':'Dispatch pending';}
    const retrying=['retrying_failed_jobs','awaiting_retry_acknowledgement'].includes(controller.retry_state);
    const controllerNote=controller.state==='import_error'?'The server could not apply an uploaded result. Saved progress is retained; it will retry on the next check.':retrying?'Retrying failed GitHub jobs. Successful results and saved database progress are retained.':controller.state==='awaiting_plan'?'Waiting for GitHub to publish the collection plan.':controller.state==='retry_backoff'?'The last GitHub run did not finish successfully. The server will retry from saved checkpoints.':controller.state==='unavailable'?'The host status report is unavailable. The database checkpoints below are still shown; check the linked GitHub run for its current outcome.':'';
    notice(byId('pipeline-controller-note'),data.paused?'':controllerNote);
    const badge=byId('pipeline-state');badge.dataset.state=state;text(badge,label);
    byId('pipeline-cycle').textContent=cycle?'Cycle '+number(cycle.id):'No cycle started yet';
    toggle.textContent=data.paused?'Resume pipeline':'Pause pipeline';toggle.dataset.kind=data.paused?'primary':'pause';
    for(const provider of ['google_play','steam','index']){
      const stage=data.stages[provider]||{state:'pending'},model=stageModel(provider,stage,data.paused),node=byId('pipeline-'+provider);
      node.dataset.state=model.state;node.dataset.pending=String(stage.state==='pending');node.querySelector('.pipeline-stage-status').textContent=model.label;metrics(node.querySelector('.pipeline-metrics'),model.metrics);
      if(provider==='index')text(node.querySelector('.pipeline-stage-note'),model.description);
      if(provider!=='index'){
        const delivery=node.querySelector('.pipeline-delivery');delivery.hidden=!model.delivery;
        if(model.delivery){
          text(delivery.querySelector('.pipeline-collectors-count'),'Collection');
          text(delivery.querySelector('.pipeline-collection-state'),model.delivery.collection);
          delivery.querySelector('.pipeline-collection-state').dataset.complete=String(model.delivery.collected);
          text(node.querySelector('.pipeline-stage-summary'),stage.state==='pending'?'Starts after '+(provider==='steam'?'Google Play is saved.':'the current cycle finishes.'):stage.state==='done'?'All collected results are saved.':model.delivery.collected?'GitHub collection delivered. The server is saving the queue.':'60 collectors gather data and upload independently.');
          metrics(delivery.querySelector('.pipeline-delivery-metrics'),model.delivery.metrics);
          const saved=delivery.querySelector('progress');saved.hidden=!model.delivery.progress;
          if(model.delivery.progress){saved.max=model.delivery.progress.max;saved.value=model.delivery.progress.value;}
          text(delivery.querySelector('.pipeline-delivery-caption'),model.delivery.caption);
          text(delivery.querySelector('.pipeline-delivery-waiting'),model.delivery.waiting);
          text(delivery.querySelector('.pipeline-delivery-help'),model.delivery.observation);
          const ranking=delivery.querySelector('.pipeline-ranking-delivery');ranking.hidden=!model.delivery.rankingNote;text(ranking,model.delivery.rankingNote);
        }
        const bar=node.querySelector('.pipeline-progress progress'),caption=node.querySelector('.pipeline-progress-caption');
        bar.hidden=!model.progress;if(model.progress){bar.max=model.progress.max;bar.value=model.progress.value;caption.textContent=model.progress.caption;}else caption.textContent=stage.state==='done'?'Complete':stage.state==='running'?'Awaiting saved results':'Not started';
        const deferred=node.querySelector('.pipeline-deferred');deferred.hidden=!model.deferred;deferred.textContent=model.deferred?number(model.deferred)+' observations could not be refreshed. Previous values are kept for a later check.':'';
        const run=node.querySelector('.pipeline-run');
        // Keep the same link node while polling so keyboard focus is not discarded.
        if(run.dataset.url!==(model.run||'')){run.dataset.url=model.run||'';run.replaceChildren();if(model.run){const link=document.createElement('a');link.className='pipeline-link';link.href=model.run;link.target='_blank';link.rel='noopener noreferrer';link.textContent='View GitHub run ↗';run.append(link);}}
      }
    }
    const at=new Date(Number(data.checked_at)*1000);byId('pipeline-updated').textContent=Number.isFinite(at.getTime())?'Status checked '+at.toLocaleTimeString(undefined,{hour:'2-digit',minute:'2-digit',second:'2-digit',timeZone:'UTC'})+' UTC':'Status received';
    controls();
  }
  function schedule(){clearTimeout(timer);if(!disposed&&!document.hidden&&!command)timer=setTimeout(()=>load(),10000);}
  async function load(action){
    if(disposed||document.hidden&&!action||request&&!action)return;
    clearTimeout(timer);if(request)request.abort();
    const controller=new AbortController(),id=++generation;request=controller;command=!!action;controls();
    const timeout=setTimeout(()=>controller.abort(),15000);
    try{
      const options={credentials:'same-origin',cache:'no-store',signal:controller.signal};
      if(action){options.method='POST';options.headers={'Content-Type':'application/json','X-CSRF-Token':csrf};options.body=JSON.stringify({action});}
      const response=await fetch('sync-data.php',options);let data;
      try{data=await response.json();}catch(_){throw new Error('The server did not return a valid status. Try refreshing.');}
      if(id!==generation||disposed)return;
      if(!response.ok)throw new Error(response.status===401||response.status===403?'Your administrator session expired. Sign in again to continue.':typeof data.error==='string'?data.error:'Could not read pipeline status.');
      render(data);notice(error,'');
      if(action)notice(feedback,action==='pause'?'Pipeline paused. Saved checkpoints are preserved; running GitHub jobs are not cancelled.':'Pipeline resumed. The host scheduler will continue the saved cycle.');
    }catch(failure){
      if(id===generation&&!disposed&&!document.hidden)notice(error,(controller.signal.aborted?'The status request timed out.':failure.message)+' '+(snapshot?'Showing the last received status.':'Status is not available yet.'));
    }finally{clearTimeout(timeout);if(id===generation){request=null;command=false;controls();schedule();}}
  }
  refresh.addEventListener('click',()=>{notice(feedback,'');load();});
  toggle.addEventListener('click',()=>{if(!toggle.disabled&&snapshot)load(snapshot.paused?'resume':'pause');});
  document.addEventListener('visibilitychange',()=>{clearTimeout(timer);if(document.hidden){if(!command&&request){generation++;request.abort();request=null;controls();}}else load();});
  window.addEventListener('pagehide',()=>{disposed=true;clearTimeout(timer);generation++;if(request)request.abort();request=null;command=false;});
  window.addEventListener('pageshow',event=>{if(event.persisted&&disposed){disposed=false;controls();load();}});
  try{
    const parentRoot=window.parent.document.documentElement;
    const theme=()=>{document.documentElement.dataset.theme=parentRoot.dataset.theme==='light'?'light':'dark';};theme();
    const observer=new MutationObserver(theme),observeTheme=()=>{theme();observer.observe(parentRoot,{attributes:true,attributeFilter:['data-theme']});};observeTheme();
    window.addEventListener('pagehide',()=>observer.disconnect());
    window.addEventListener('pageshow',event=>{if(event.persisted)observeTheme();});
  }catch(_){document.documentElement.dataset.theme='dark';}
  // Fit the embedded panel instead of leaving the old fixed-height canvas visible.
  try {
    const frame=window.frameElement,panel=document.querySelector('.pipeline-panel');
    if(frame&&panel){
      const fit=()=>{const height=Math.ceil(panel.getBoundingClientRect().height)+2+'px';if(frame.style.minHeight!=='0')frame.style.minHeight='0';if(frame.style.height!==height)frame.style.height=height;};
      fit();const sizing=new ResizeObserver(fit);sizing.observe(panel);
      window.addEventListener('pagehide',()=>sizing.disconnect());
      window.addEventListener('pageshow',event=>{if(event.persisted){fit();sizing.observe(panel);}});
    }
  }catch(_){}
  load();
})();
