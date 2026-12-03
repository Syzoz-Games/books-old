/* One popup renderer consumes this normalized Android/Steam view model. */
function detailReleaseInfo(d){
 if(d.platform==='windows')return {basis:d.release_basis||'store',label:'RELEASE',note:'Steam listing release'};
 const basis=d.release_basis??d.play?.release_basis;
 if(basis==='store')return {basis,label:'GOOGLE PLAY RELEASE',note:'Google Play listing'};
 if(basis==='recorded')return {basis,label:'FIRST RECORDED',note:'Estimated from earliest saved chart observation'};
 if(basis==='update')return {basis,label:'RELEASE DATE (EST.)',note:'Update date used; original release and chart history unavailable'};
 if(basis==='first_build')return {basis,label:'EARLIEST LISTED BUILD',note:'Estimated from available version history'};
 if(basis==='catalog')return {basis,label:'CATALOG DATE',note:'Fallback from catalog record creation'};
 if(basis==='unknown')return {basis,label:'RELEASE DATE',note:'Original release date unavailable'};
 if(Number(d.catalog_date))return {basis:'catalog',label:'CATALOG DATE',note:'Fallback from catalog record creation'};
 if(Number(d.first_build_date))return {basis:'first_build',label:'EARLIEST LISTED BUILD',note:'Estimated from available version history'};
 return {basis:basis||'store',label:'GOOGLE PLAY RELEASE',note:'Google Play listing'};
}
function gameDetailView(d){
 const isSteam=d.platform==='windows',steam=d.steam||{};
 const bool=value=>value===true||value===1||value==='1'?true:value===false||value===0||value==='0'?false:null;
 const estimate=d.installs_estimated===true||Number(d.installs_estimated)===1;
 const count=d.installs??null;
 const has=key=>Object.prototype.hasOwnProperty.call(d,key),legacy=d.apk||{};
 const iap=has('iap')?bool(d.iap):isSteam?(Array.isArray(steam.categories)?steam.categories.includes('In-App Purchases'):null):legacy.iap_range?true:null;
 const range=has('iap_range')?d.iap_range:has('iap')?null:legacy.iap_range;
 const commerce={...legacy,is_free:has('is_free')?bool(d.is_free):bool(isSteam?steam.is_free:legacy.is_free),ads_supported:has('ads_supported')?bool(d.ads_supported):bool(legacy.ads_supported),iap_supported:iap,iap_range:iap===true?(typeof range==='string'&&range.trim()?range:'Available'):null};
 const countDisplay=count==null?'Not available yet':estimate?'Estimated owners: '+num(count)+(d.installs_max==null?'':'–'+num(d.installs_max))+(d.installs_source?' · '+d.installs_source:'')+'; not measured downloads':num(count)+' installs';
 return {isSteam,release:detailReleaseInfo(d),estimatedOwners:estimate,platformLabel:isSteam?'PC GAME':'ANDROID GAME',copyId:isSteam?String(steam.appid||d.package.replace('steam:','')):d.package,category:isSteam?(d.tags?categoryLabels(d).slice(0,5).join(' · '):(steam.genres||[]).join(' · ')||category(d.category)):d.play?.category||String(d.category||'Game').replace(/^game_/,'').replaceAll('_',' '),apk:commerce,fields:isSteam?{screenshots:steam.screenshots||[],install_count:count,install_display:countDisplay,rating_count:d.rating_count??null,rating_positive_percent:d.rating!=null&&Number.isFinite(Number(d.rating))?Number(d.rating)*20:null,release_date:d.status==='upcoming'?'Coming soon':d.release_ts?date(new Date(d.release_ts*1000).toISOString()):steam.release_label,checked_at:steam.checked_at,description:d.description??'',video:steam.trailers?.[0]||null,publisher_url:'https://store.steampowered.com/developer/'+encodeURIComponent(d.developer||'')}:{...d.play,rating_count:d.rating_count??null,install_count:count,install_display:count==null?null:(d.play?.install_display&&Number(d.play.checked_at||0)>=Number(d.installs_checked_at??d.metrics_checked_at??0)?d.play.install_display:'Last saved total'+(d.play_error?' · Google Play unavailable':'')),screenshots:Array.isArray(d.play?.screenshots)?d.play.screenshots:d.apk?.screenshots||[],release_date:d.play?.release_date&&Number(d.play.release_ts)===Number(d.release_ts)?d.play.release_date:d.release_ts?date(new Date(d.release_ts*1000).toISOString()):(d.play?.release_date||null)}};
}
function detailBadges(d,model){const apk=model.apk;return `<div class="app-badges"><span class="app-badge ads-badge ${apk.ads_supported===true?'badge-active':'badge-inactive'}" title="${apk.ads_supported===true?'Contains ads · '+(d.listing_source==='google_play'?'Google Play':'Catalog'):apk.ads_supported===false?'No ads reported · '+(d.listing_source==='google_play'?'Google Play':'Catalog'):'Ads status unavailable'}" aria-label="${apk.ads_supported===true?'Ads present':apk.ads_supported===false?'No ads reported':'Ads status unknown'}">ADS</span><span class="app-badge iap-badge ${apk.iap_range?'badge-active':'badge-inactive'}" title="${apk.iap_supported===true?esc('In-app purchases: '+apk.iap_range):apk.iap_supported===false?'No in-app purchases reported':'In-app purchase status unavailable'}" aria-label="${apk.iap_supported===true?'In-app purchases present':apk.iap_supported===false?'No in-app purchases reported':'In-app purchase status unknown'}">IAP</span>${architectureTags(d)}</div>`;}
function detailHeaderAside(d,model){return installHistoryChart(model.isSteam?'reviews':'installs');}
function detailFirstSeen(d){
 if(d.platform==='windows'||!d.first_seen)return '';
 const at=new Date(d.first_seen);if(!Number.isFinite(at.getTime()))return '';
 const label=new Intl.DateTimeFormat('en-US',{day:'numeric',timeZone:'UTC'}).format(at);
 const full=new Intl.DateTimeFormat('en-US',{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'}).format(at);
 return ` <span class="release-first-seen" title="${esc('First recorded in our catalog: '+full+' (UTC)')}">First seen <b>${esc(label)}</b></span>`;
}
function detailStats(d,model){const a=d.steam||{},p=model.fields,release=model.release||detailReleaseInfo(d);const installs=d.status==='upcoming'?'Coming soon':p.install_count==null?'Unavailable':model.estimatedOwners&&Number(p.install_count)===0&&Number(d.installs_max)>0?'0–'+num(d.installs_max):num(p.install_count);return `<div class="game-stats"><div title="${esc(p.install_display||'Install count unavailable')}"><small>${model.estimatedOwners?'ESTIMATED OWNERS':'INSTALLS'}</small><strong>${installs}</strong><span class="${!model.isSteam&&/^\s*[\d.,\s]+[KMB]?\+\s*$/i.test(p.install_display||'')?'install-threshold':''}">${esc(p.install_display||'Google Play unavailable')}</span></div><div><small>RATING</small>${marketRatingMarkup(d,true)}<span>${model.isSteam?(d.rating_source==='apkpure'?'Catalog rating':p.rating_count==null?'No public rating':Number(p.rating_count)===0?'0 reviews':num(p.rating_count)+' reviews'+(p.rating_positive_percent==null?'':' · '+Number(p.rating_positive_percent).toFixed(1)+'% positive')):(d.rating_source==='apkpure'?'Catalog rating':p.rating_count==null?'Hover or tap for country scores':num(p.rating_count)+' reported ratings · compare countries')}</span></div><div><small>${esc(release.label)}</small><strong class="release-value">${esc(p.release_date||'Unavailable')}${detailFirstSeen(d)}</strong><span>${esc(release.note)}</span></div></div>`;}
function detailPlatformContent(d,model,versions,initialVersions){if(d.listing_source==='google_play')return '';const apk=model.apk;return `<section class="game-section"><h3>Available versions <span>${(d.version_history?.versions||[]).length} files</span></h3><div class="version-list">${versions.map((v,i)=>`<article class="version-row${initialVersions.has(i)?'':' hidden'}${(v.architectures||[]).includes('arm64-v8a')?((v.architectures||[]).includes('armeabi-v7a')?' row-arm-both':' row-arm-v8'):(v.architectures||[]).includes('armeabi-v7a')?' row-arm-v7':''}" data-version-row="${i}"><div class="version-main"><div class="version-name"><strong>${esc(v.version||'Unknown version')}</strong><span>Build ${esc(v.code||'—')}</span>${i===0?'<em>Latest listed</em>':''}</div><div class="version-tags">${(v.architectures||[]).length?(v.architectures||[]).map(arch=>`<b class="version-arch ${arch==='arm64-v8a'?'arch-v8':arch==='armeabi-v7a'?'arch-v7':''}">${esc(arch)}</b>`).join(''):'<b class="version-arch">Arch unavailable</b>'}<span class="file-tag">${esc(v.type||'APK')}</span><span>${size(v.size)}</span><span>${esc(date(v.updated))}</span><span>API ${esc(v.min_sdk||'—')}+</span></div>${v.sha256?`<details class="file-checksum"><summary title="Show SHA-256 checksum">SHA-256</summary><code>${esc(v.sha256)}</code></details>`:''}</div>${v.whats_new?`<div class="version-notes"><small>WHAT’S NEW</small><p id="version-note-${i}" class="note-preview">${esc(v.whats_new)}</p>${v.whats_new.length>100?`<button class="notes-expand" data-notes="${i}" aria-controls="version-note-${i}" aria-expanded="false">More</button>`:''}</div>`:'<div class="version-notes no-notes">No release notes provided</div>'}${safeUrl(v.download_url)?`<a class="button version-download" href="${esc(safeUrl(v.download_url))}" rel="noreferrer">↓ Download</a>`:'<span class="muted">Download unavailable</span>'}</article>`).join('')||`<p class="muted">${esc(d.version_history_error||(model.isSteam?'Version history not collected yet.':'No version history returned.'))}</p>`}</div>${versions.length>initialVersions.size?`<button class="button small versions-toggle" id="versions-toggle" aria-expanded="false">Show more versions (${versions.length-initialVersions.size})</button>`:''}${model.isSteam?'':'<p class="game-source">File history · Download links are temporary. Reopen details to refresh expired links.</p>'}${(apk.permissions||[]).length?`<details class="apk-permissions"><summary>Permissions for current file (${apk.permissions.length})</summary><ul>${apk.permissions.map(v=>`<li>${esc(v)}</li>`).join('')}</ul></details>`:''}</section>`;}
function detailRecord(d,model){const p=model.fields;
 if(d.listing_source==='google_play')return `<div class="game-record"><div><small>STORE</small><b><a href="https://play.google.com/store/apps/details?id=${encodeURIComponent(d.package)}" target="_blank" rel="noopener noreferrer">Google Play ↗</a></b></div><div><small>VERSION</small><b>${esc(d.version||'Unavailable')}</b></div><div><small>PACKAGE</small><b class="package">${esc(d.package)}</b></div></div>`;
 if(!model.isSteam)return `<div class="game-record"><div><small>CATALOG RECORD CREATED</small><b>${esc(date(d.create_date))} ${ageBadge(d.create_date,'Created')}</b></div><div><small>VERSION</small><b>${esc(d.version||'Unavailable')}</b></div><div><small>PACKAGE</small><b class="package">${esc(d.package)}</b></div></div><p class="game-source">${p.checked_at?'Google Play · US · checked '+esc(new Date(p.checked_at*1000).toLocaleString())+(p.stale?' · saved data':''): 'Google Play information unavailable'} · Catalog record creation is not the original release date.</p>`;const a=d.steam||{};return `<div class="game-record"><div><small>APP ID</small><b>${esc(model.copyId)}</b></div><div><small>PUBLISHER</small><b>${esc((a.publishers||[]).join(', ')||d.developer||'Not provided')}</b></div><div><small>ACHIEVEMENTS</small><b>${a.achievements==null?'—':num(a.achievements)}</b></div></div><p class="game-source">Saved public snapshot · ${a.checked_at?esc(new Date(a.checked_at*1000).toLocaleString()):'Not checked'}</p>`;}

// Steam embeds may list a static poster and two encodings of the same clip.
function steamDescriptionParts(text, appid) {
 const parts = [];
 const root = 'https://shared.akamai.steamstatic.com/store_item_assets/steam/apps/' + appid + '/';
 function asset(value) {
  if (!value) return '';
  try {
   const url = new URL(value.replace(/^\{STEAM_APP_IMAGE\}\//, root));
   return url.protocol === 'https:' && /(?:^|\.)steamstatic\.com$/.test(url.hostname)
    && !url.username && !url.password && !url.port ? url.href : '';
  } catch { return ''; }
 }
 const tags = /\[img\s+([^\]]+)\](?:\[\/img\])?|\[img\]([^\[]+)\[\/img\]/gi;
 let end = 0;
 for (const match of text.matchAll(tags)) {
  parts.push(text.slice(end, match.index));
  const attrs = {};
  for (const attr of (match[1] || '').matchAll(/(?:^|\s)(src|poster|webm|mp4|width|height)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s]+))/gi)) {
   attrs[attr[1].toLowerCase()] = attr[2] ?? attr[3] ?? attr[4];
  }
  const poster = asset(attrs.poster) || asset(attrs.src || match[2]);
  const sources = ['webm','mp4'].map(type => ({type, url:asset(attrs[type])})).filter(file => file.url);
  if (poster || sources.length) parts.push({poster, sources, width:Number(attrs.width), height:Number(attrs.height)});
  end = match.index + match[0].length;
 }
 parts.push(text.slice(end));
 return parts;
}

function mountGameDescription(node, button, text, steamId) {
 const parts = /^\d+$/.test(steamId || '') ? steamDescriptionParts(text, steamId) : [text];
 const hasMedia = parts.some(part => typeof part !== 'string');
 const plain = parts.filter(part => typeof part === 'string').join(' ');
 const expandable = plain.length > 300 || (hasMedia && plain.trim().length > 0);
 function paint(expanded) {
  node.replaceChildren();
  node.classList.toggle('collapsed', expandable && !expanded);
  if (expandable && !expanded) node.textContent = plain.trim();
  else for (const part of parts) {
   if (typeof part === 'string') { node.append(part); continue; }
   const media = document.createElement(part.sources.length ? 'video' : 'img');
   media.className = 'description-media';
   if (part.width > 0 && part.height > 0 && part.width <= 8192 && part.height <= 8192) {
    media.width = part.width; media.height = part.height;
   }
   if (part.sources.length) {
    media.controls = true; media.playsInline = true; media.preload = 'none';
    if (part.poster) media.poster = part.poster;
    for (const file of part.sources) {
     const source = document.createElement('source');
     source.type = 'video/' + file.type; source.src = file.url; media.append(source);
    }
   } else { media.loading = 'lazy'; media.alt = 'Game description image'; media.dataset.lazySrc = part.poster; }
   node.append(media);
  }
  button.hidden = !expandable;
  button.textContent = expanded ? 'Show less' : 'Show more';
  button.setAttribute('aria-expanded', String(expanded));
 }
 button.onclick = () => paint(button.getAttribute('aria-expanded') !== 'true');
 paint(false);
}
