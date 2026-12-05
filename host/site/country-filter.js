/* Multi-select over saved rating countries. All includes games without observations. */
(()=>{
 const trigger=document.getElementById('country-toggle'),value=document.getElementById('country-value');
 if(!trigger||!value)return;
 let countries=[],selected=null,menu=null;
 const flag=code=>String.fromCodePoint(...[...code].map(c=>127397+c.charCodeAt(0)));
 function summary(){
  if(selected===null)return 'All';
  if(selected.size===1){const code=[...selected][0];return code==='none'?'None':countries.find(c=>c.code===code)?.name||code;}
  const count=[...selected].filter(c=>c!=='none').length;
  return count+' countries'+(selected.has('none')?' + None':'');
 }
 function sync(){
  value.textContent=summary();trigger.title=selected===null?'All games, including those without country ratings':selected.has('none')&&selected.size===1?'Games with no saved country-rating observations':countries.filter(c=>selected.has(c.code)).map(c=>c.name).concat(selected.has('none')?['No saved country ratings']:[]).join(', ');
  if(menu)for(const input of menu.querySelectorAll('input'))input.checked=input.value==='all'?selected===null:selected?.has(input.value)||false;
 }
 function close(focus=false){if(!menu||menu.hidden)return;menu.hidden=true;trigger.setAttribute('aria-expanded','false');if(focus)trigger.focus();}
 function position(){
  if(!menu||menu.hidden)return;const r=trigger.getBoundingClientRect();menu.style.width=Math.min(280,innerWidth-24)+'px';menu.style.maxHeight=Math.max(120,innerHeight-24)+'px';
  menu.style.left=Math.max(12,Math.min(r.left,innerWidth-menu.offsetWidth-12))+'px';
  menu.style.top=Math.max(12,Math.min(r.bottom+6,innerHeight-menu.offsetHeight-12))+'px';
 }
 function row(code,name,note){
  const label=document.createElement('label');label.className='country-choice';
  const input=document.createElement('input');input.type='checkbox';input.value=code;
  const icon=document.createElement('span');icon.className='country-flag';icon.textContent=code==='all'?'◎':code==='none'?'—':flag(code);icon.setAttribute('aria-hidden','true');
  const copy=document.createElement('span');copy.className='country-choice-copy';const title=document.createElement('span');title.textContent=name;copy.append(title);
  if(note){const detail=document.createElement('small');detail.textContent=note;copy.append(detail);}
  input.addEventListener('change',()=>{
   if(code==='all')selected=null;
   else{if(selected===null)selected=new Set();if(input.checked)selected.add(code);else selected.delete(code);if(!selected.size)selected=null;}
   sync();document.dispatchEvent(new Event('catalog-country-change'));
  });label.append(icon,copy,input);return label;
 }
 function build(){
  if(!menu){menu=document.createElement('div');menu.id='country-menu';menu.className='country-menu';menu.hidden=true;menu.setAttribute('role','dialog');menu.setAttribute('aria-label','Filter by saved rating countries');document.body.append(menu);}
  menu.replaceChildren();const heading=document.createElement('p');heading.className='country-menu-heading';heading.textContent='Saved rating countries';menu.append(heading,row('all','All','Every game'),row('none','None','No saved country ratings'));
  const list=document.createElement('div');list.className='country-options';for(const country of countries)list.append(row(country.code,country.name));menu.append(list);
  const done=document.createElement('button');done.type='button';done.className='country-done';done.textContent='Done';done.onclick=()=>close(true);menu.append(done);sync();
 }
 trigger.addEventListener('click',()=>{if(menu&&!menu.hidden){close();return;}build();menu.hidden=false;trigger.setAttribute('aria-expanded','true');position();menu.querySelector('input')?.focus({preventScroll:true});});
 document.addEventListener('keydown',e=>{if(menu&&!menu.hidden&&e.key==='Escape'){e.preventDefault();e.stopPropagation();close(true);}},true);
 document.addEventListener('pointerdown',e=>{if(menu&&!menu.contains(e.target)&&!trigger.contains(e.target))close();});
 document.addEventListener('focusin',e=>{if(menu&&!menu.hidden&&!menu.contains(e.target)&&!trigger.contains(e.target))close();});
 document.addEventListener('click',e=>{if(e.target.closest?.('.custom-select-trigger,#date-range-toggle'))close();});
 addEventListener('resize',()=>close(),{passive:true});addEventListener('scroll',e=>{if(menu&&!menu.contains(e.target))close();},{passive:true,capture:true});
 window.catalogCountries={
  value:()=>selected===null?'':[...selected].sort().join(','),
  reset(){selected=null;sync();close();},
  setOptions(rows){countries=rows.filter(c=>/^[A-Z]{2}$/.test(c.code)&&typeof c.name==='string');if(selected){selected=new Set([...selected].filter(c=>c==='none'||countries.some(r=>r.code===c)));if(!selected.size)selected=null;}if(menu)build();sync();}
 };
 sync();
})();
