/* Shared niche-card layout for Trends and the current catalog page. */
window.catalogGroupCard=function(group,{tile,open}){
 const el=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!=null)n.textContent=text;return n};
 const identity=String(group.id??group.name??'group'),prefix=identity.slice(0,4);
 let hue;if(/^[a-f0-9]{4}$/i.test(prefix))hue=parseInt(prefix,16)%360;else{let hash=0;for(const ch of identity)hash=(Math.imul(hash,31)+ch.codePointAt(0))>>>0;hue=hash%360;}
 const card=el('section','tf-related');card.style.setProperty('--group-hue',hue);
 const head=el('div','tf-related-head'),labels=el('div'),title=el('h3','',group.name+' ');
 title.append(el('span','tf-group-count','('+Number(group.matching).toLocaleString()+')'));labels.append(title,el('small','tf-group-scope',[group.scope,group.category_label].filter(Boolean).join(' · ')));head.append(labels);card.append(head);
 const grid=el('div','tf-tiles');grid.append(...group.preview.map(tile));card.append(grid);
 card.tabIndex=0;card.setAttribute('role','button');card.setAttribute('aria-haspopup','dialog');card.setAttribute('aria-label','Open '+group.name+' group, '+group.matching+' games');
 card.onclick=open;card.onkeydown=e=>{if(e.target===card&&['Enter',' '].includes(e.key)){e.preventDefault();open()}};return card;
};
