(function () {
'use strict';
const qs=(s,r=document)=>r.querySelector(s), qsa=(s,r=document)=>Array.from(r.querySelectorAll(s));

function setupSidebar(){
 const sidebar=qs('#sidebar'); if(!sidebar)return;
 const overlay=qs('.sidebar-overlay');

 qsa('[data-sidebar-open]').forEach(b=>b.addEventListener('click',()=>{
   const shell=qs('.app-shell');
   if(window.matchMedia('(max-width: 991.98px)').matches){
     sidebar.classList.add('open'); overlay?.classList.add('show');
   } else if(shell){
     shell.classList.toggle('sidebar-hidden');
     b.setAttribute('aria-expanded', shell.classList.contains('sidebar-hidden') ? 'false' : 'true');
   }
 }));
 qsa('[data-sidebar-close]').forEach(b=>b.addEventListener('click',()=>{
   sidebar.classList.remove('open');
   overlay?.classList.remove('show');
 }));
 overlay?.addEventListener('click',()=>{
   sidebar.classList.remove('open');
   overlay.classList.remove('show');
 });

 /*
  * Sidebar navigation is deliberately independent of Bootstrap Collapse.
  * A parent menu is a simple two-state control:
  *   closed -> click -> open
  *   open   -> click -> closed
  * There is no transition, height animation or Bootstrap data API involved.
  */
 const nav=qs('.sidebar-nav');
 if(!nav)return;

 nav.addEventListener('click',function(e){
  const toggle=e.target.closest('a[data-sidebar-toggle]');
  if(!toggle || !nav.contains(toggle))return;
  e.preventDefault(); e.stopPropagation();
  const selector=toggle.getAttribute('href');
  if(!selector || !selector.startsWith('#'))return;
  const menu=qs(selector); if(!menu)return;

  const activeLink=qsa('a.active:not([data-sidebar-toggle])',nav).sort((a,b)=>{
    const depth=x=>{let n=0;while(x&&x!==nav){n++;x=x.parentElement;}return n;};
    return depth(b)-depth(a);
  })[0] || null;
  const menuContainsActive=!!(activeLink && menu.contains(activeLink));
  const isOpen=menu.classList.contains('show');

  // Clicking any expanded parent explicitly collapses it and all expanded descendants.
  // The active page remains highlighted; its hierarchy is restored on the next page load.
  if(isOpen){
    [menu, ...qsa('.collapse.show',menu)].forEach(branch=>{
      branch.classList.remove('show');
      const branchToggle=nav.querySelector(`a[data-sidebar-toggle][href="#${branch.id}"]`);
      if(branchToggle){branchToggle.classList.add('collapsed');branchToggle.setAttribute('aria-expanded','false');}
    });
    return;
  }

  // Keep only this branch and its ancestors open; close unrelated branches and descendants.
  const keepOpen=[menu]; let node=menu.parentElement;
  while(node && node!==nav){if(node.classList.contains('collapse'))keepOpen.push(node);node=node.parentElement;}
  qsa('.collapse.show',nav).forEach(branch=>{
    if(keepOpen.includes(branch))return;
    branch.classList.remove('show');
    const branchToggle=nav.querySelector(`a[data-sidebar-toggle][href="#${branch.id}"]`);
    if(branchToggle){branchToggle.classList.add('collapsed');branchToggle.setAttribute('aria-expanded','false');}
  });
  menu.classList.add('show');
  toggle.classList.remove('collapsed');
  toggle.setAttribute('aria-expanded','true');
});

// Restore the deepest active page link's complete hierarchy after every page load.
 // Parent toggles may also carry .active, so never use them to identify the current page.
 const activeLinks=qsa('.sidebar-nav a.active:not([data-sidebar-toggle])');
 const depthOf=element=>{let depth=0,node=element;while(node&&node!==nav){depth++;node=node.parentElement;}return depth;};
 const active=activeLinks.sort((a,b)=>depthOf(b)-depthOf(a))[0]||null;
 if(active){
   let parent=active.parentElement;
   while(parent && parent!==nav){
     if(parent.classList.contains('collapse')){
       parent.classList.add('show');
       const parentToggle=nav.querySelector(`a[data-sidebar-toggle][href="#${parent.id}"]`);
       if(parentToggle){parentToggle.classList.remove('collapsed');parentToggle.setAttribute('aria-expanded','true');}
     }
     parent=parent.parentElement;
   }
 }
 // Preserve the clicked link's hierarchy during navigation and close unrelated branches.
 nav.addEventListener('click',function(e){
   const link=e.target.closest('a[href]');
   if(!link || link.hasAttribute('data-sidebar-toggle') || !nav.contains(link))return;
   const ancestors=[]; let node=link.parentElement;
   while(node && node!==nav){
     if(node.classList.contains('collapse')){
       ancestors.push(node);
       node.classList.add('show');
       const ancestorToggle=nav.querySelector(`a[data-sidebar-toggle][href="#${node.id}"]`);
       if(ancestorToggle){ancestorToggle.classList.remove('collapsed');ancestorToggle.setAttribute('aria-expanded','true');}
     }
     node=node.parentElement;
   }
   qsa('.collapse.show',nav).forEach(menu=>{
     if(ancestors.includes(menu))return;
     menu.classList.remove('show');
     const t=nav.querySelector(`a[data-sidebar-toggle][href="#${menu.id}"]`);
     if(t){t.classList.add('collapsed');t.setAttribute('aria-expanded','false');}
   });
 });
}

function setupPasswordToggles(){/* handled by assets/js/password.js (delegated, works inside AJAX modals) */}
function bootstrapModal(el){return el ? bootstrap.Modal.getOrCreateInstance(el,{backdrop:true,keyboard:true}) : null;}
function setupAjaxModals(){
 document.addEventListener('submit',async e=>{const form=e.target.closest('[data-modal-form]');if(!form)return;e.preventDefault();const modalContent=qs('#globalModalContent');try{const r=await fetch(form.action,{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});modalContent.innerHTML=await r.text();}catch(_){modalContent.innerHTML='<div class="modal-body"><div class="alert alert-danger">Unable to process the request.</div></div>';}});
 // one listener for the whole page, so links that arrive later (e.g. inside an open pop-up) work too
 document.addEventListener('click',async e=>{
  const link=e.target.closest('[data-ajax-modal]'); if(!link)return;
  e.preventDefault(); const modalEl=qs('#globalModal'), content=qs('#globalModalContent'); if(!modalEl||!content)return;
  // data-modal-size="xl" on the link opens a wider window (e.g. the profile); every other link keeps the usual size
  const dlg=modalEl.querySelector('.modal-dialog'); if(dlg){dlg.classList.remove('modal-lg','modal-xl');dlg.classList.add(link.dataset.modalSize==='xl'?'modal-xl':'modal-lg');}
  content.innerHTML='<div class="modal-body text-center py-5"><div class="spinner-border text-primary" role="status"></div><div class="mt-3 text-muted">Loading...</div></div>';
  bootstrapModal(modalEl).show();
  try{const r=await fetch(link.dataset.ajaxModal,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}); if(!r.ok)throw new Error(); content.innerHTML=await r.text();}
  catch(_){content.innerHTML='<div class="modal-header"><h2 class="modal-title fs-5">Unable to load</h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><div class="alert alert-danger mb-0">Unable to load this form. Please try again.</div></div>';}
 });
}
function setupTicketModals(){
 qsa('[data-modal-open]').forEach(b=>b.addEventListener('click',()=>{const m=qs(b.dataset.modalOpen);bootstrapModal(m)?.show();}));
 document.addEventListener('click',e=>{const action=e.target.closest('[data-ticket-modal]');if(action){e.preventDefault();loadTicketModal(action.dataset.ticketModal,action.dataset.ticketId);return;}});
}
async function loadTicketModal(mode,id){
 const modal=qs('#ticketModal'),content=qs('#ticketModalContent');if(!modal||!content)return;window.currentTicketId=id;
 content.innerHTML='<div class="modal-body text-center py-5"><div class="spinner-border text-primary" role="status"></div><div class="mt-3 text-muted">Loading ticket...</div></div>';bootstrapModal(modal)?.show();
 try{const r=await fetch(`api/ticket-modal.php?id=${encodeURIComponent(id)}&mode=${encodeURIComponent(mode)}`,{credentials:'same-origin'});if(!r.ok)throw new Error();content.innerHTML=await r.text();bindDynamicTicketModal();if(mode==='view')window.dispatchEvent(new Event('primis:records-changed'));/* opening a cancelled ticket clears its bell notification: refresh the bell now */}
 catch(_){content.innerHTML='<div class="modal-header"><h2 class="modal-title fs-5">Unable to load ticket</h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><div class="alert alert-danger mb-0">Unable to load the ticket.</div></div>';}
}
function bindDynamicTicketModal(){
 const form=qs('#updateTicketForm');
 const statusField=form?.querySelector('[name=\"status\"]');
 const commentField=form?.querySelector('#ticketCommentField');
 const commentHelp=form?.querySelector('#ticketCommentHelp');
 const managerRole=['Help Desk Manager/HICT','HICT','HICT Officer'].includes(commentHelp?.dataset.role||'');
 const managerStatus=form?.querySelector('#managerTicketStatus');
 const assignedField=form?.querySelector('#managerAssignedHelpdeskAgent, #managerAssignedTechnician');
 const managerOpen=managerRole && ['Open','Assigned'].includes(commentHelp?.dataset.currentStatus||'');
 // Identify the manager's Resolved-ticket form from its original status and its two permitted options.
 const managerResolved=managerRole && commentHelp?.dataset.currentStatus==='Resolved' && !!managerStatus?.querySelector('option[value="Resolved"]') && !!managerStatus?.querySelector('option[value="Assigned"]');
 const syncCommentField=()=>{
   if(!form)return;
   const role=commentHelp?.dataset.role||'';
   const oldStatus=commentHelp?.dataset.currentStatus||'';
   const newStatus=statusField?.value||'';
   if(managerResolved){
     const assigning=newStatus==='Assigned';
     const commentSection=form.querySelector('.update-comment-section');
     if(assignedField){
       if(!assigning)assignedField.value=assignedField.dataset.originalValue||'';
       assignedField.disabled=!assigning;
       assignedField.required=assigning;
     }
     commentSection?.classList.toggle('d-none',!assigning);
     if(commentField){commentField.disabled=!assigning;if(!assigning)commentField.value='';}
     if(commentHelp)commentHelp.textContent=assigning?'You may optionally add a comment/update for the technician when changing Resolved to Assigned.':'Comments and reassignment are disabled while the status remains Resolved.';
     return;
   }
   const agentStatus=form.querySelector('#agentTicketStatus');
   if(agentStatus){
     const needsComment=['Resolved','Cancelled'].includes(newStatus);
     const commentSection=form.querySelector('.update-comment-section');
     commentSection?.classList.toggle('d-none',!needsComment);
     if(commentField){
       commentField.disabled=!needsComment;
       commentField.required=needsComment;
       if(!needsComment)commentField.value='';
     }
     if(commentHelp) commentHelp.textContent=needsComment
       ? 'A comment or update is mandatory for this status.'
       : 'Comments/updates are not available for Pending or In Progress.';
     return;
   }
   if(managerOpen){
     const cancelling=newStatus==='Cancelled';
     if(assignedField){
       // Keep the field visible for both choices. Cancellation clears the assignment
       // and makes the selector read-only, displaying its Unassigned option.
       if(cancelling)assignedField.value='';
       assignedField.required=newStatus==='Assigned';
       assignedField.disabled=cancelling || newStatus!=='Assigned';
       const unassignedOption=assignedField.querySelector('option[value=""]');
       if(unassignedOption)unassignedOption.textContent=cancelling?'Unassigned':'Unassigned — select Helpdesk Agent';
     }
     const categoryField=form.querySelector('#managerTicketCategory');
     const priorityField=form.querySelector('#managerTicketPriority');
     if(categoryField)categoryField.disabled=false;
     if(priorityField)priorityField.disabled=false;
     const commentSection=form.querySelector('.update-comment-section');
     commentSection?.classList.toggle('d-none',!cancelling);
     if(commentField){commentField.disabled=!cancelling;commentField.required=cancelling;if(!cancelling)commentField.value='';}
     if(commentHelp)commentHelp.textContent=cancelling?'A comment or update is mandatory before cancellation. The assignment will be cleared.':'Select an eligible Helpdesk Agent to assign or reassign the ticket. Category and Priority remain editable.';
     return;
   }
   if(!statusField||!commentField)return;
   let allowed=false;
   if(role==='Help Desk Agent/Technician') {
     allowed=(newStatus==='Resolved'||newStatus==='Cancelled');
     const commentSection=form.querySelector('.update-comment-section');
     commentSection?.classList.toggle('d-none',!allowed);
     if(!allowed)commentField.value='';
   }
   else if(role==='Help Desk Manager/HICT') allowed=(oldStatus==='Resolved' && newStatus==='Assigned');
   else allowed=(oldStatus!=='Open');
   commentField.disabled=!allowed;
   if(commentHelp){
     if(role==='Help Desk Agent/Technician') commentHelp.textContent='Comments/updates are available only when Resolved or Cancelled is selected.';
     else commentHelp.textContent='Comments/updates are available only when changing a Resolved ticket back to Assigned.';
   }
 };
 // Bind directly to the manager status control as well as the generic status field. This ensures
 // the resolved-ticket controls update immediately when Resolved/Assigned is changed.
 statusField?.addEventListener('change',syncCommentField);
 // Explicit binding protects this interaction even if the generic status selector changes later.
 if(managerResolved)managerStatus?.addEventListener('change',syncCommentField);
 syncCommentField();
 if(form&&!form.dataset.bound){form.dataset.bound='1';form.addEventListener('submit',async e=>{
   e.preventDefault();
   const agentStatus=form.querySelector('#agentTicketStatus');
   if(agentStatus){
     const selectedStatus=agentStatus.value;
     const needsComment=['Resolved','Cancelled'].includes(selectedStatus);
     const comment=(commentField?.value||'').trim();
     if(needsComment && !comment){
       commentField.required=true;
       commentField.disabled=false;
       commentField.setCustomValidity('A comment or update is required for Resolved or Cancelled.');
       commentField.reportValidity();
       commentField.setCustomValidity('');
       return;
     }
     if(!needsComment && comment){
       const msg='Comments/updates are not available for Pending or In Progress.';
       let alert=form.querySelector('[data-agent-validation]');
       if(!alert){alert=document.createElement('div');alert.dataset.agentValidation='1';alert.className='alert alert-warning mb-3';form.querySelector('.modal-body')?.prepend(alert);}
       alert.textContent=msg;return;
     }
   }
   if(managerResolved){
     const selectedStatus=managerStatus?.value||'Resolved';
     if(!['Resolved','Assigned'].includes(selectedStatus)){managerStatus?.reportValidity();return;}
     if(selectedStatus==='Assigned' && !assignedField?.value){assignedField?.setCustomValidity('Select a technician to assign this ticket.');assignedField?.reportValidity();assignedField?.setCustomValidity('');return;}
   }
   if(managerOpen){
     const selectedStatus=managerStatus?.value||'';
     if(!selectedStatus){managerStatus?.reportValidity();return;}
     if(selectedStatus==='Assigned' && !assignedField?.value){assignedField?.setCustomValidity('Select a technician to assign this ticket.');assignedField?.reportValidity();assignedField?.setCustomValidity('');return;}
     if(selectedStatus==='Cancelled'){
       const comment=(commentField?.value||'').trim();
       const categoryField=form.querySelector('#managerTicketCategory');
       const priorityField=form.querySelector('#managerTicketPriority');
       const categoryChanged=!!categoryField && categoryField.value!==categoryField.dataset.originalValue;
       const priorityChanged=!!priorityField && priorityField.value!==priorityField.dataset.originalValue;
       if(!comment){
         const msg='A comment or update is required before cancelling this ticket.';
         let alert=form.querySelector('[data-manager-validation]');
         if(!alert){alert=document.createElement('div');alert.dataset.managerValidation='1';alert.className='alert alert-warning mb-3';form.querySelector('.modal-body')?.prepend(alert);}
         alert.textContent=msg;return;
       }
     }
   }
   const fd=new FormData(form);const r=await fetch(`api/ticket-modal.php?id=${encodeURIComponent(window.currentTicketId)}&mode=update`,{method:'POST',body:fd,credentials:'same-origin'});const html=await r.text();if(r.ok){qs('#ticketModalContent').innerHTML=html;setTimeout(()=>location.reload(),700)}else{qs('#ticketModalContent').innerHTML='<div class="modal-header"><div><h3>Unable to Update Ticket</h3><p>Please correct the issue below.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-danger mb-0">'+escapeHtml(html)+'</div></div><div class="modal-footer ticket-update-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>';}
 });}
 qsa('[data-ticket-modal]',qs('#ticketModalContent')).forEach(b=>b.addEventListener('click',()=>loadTicketModal(b.dataset.ticketModal,b.dataset.ticketId)));
}
function setupActionMenus(){
 const closeMenus=()=>qsa('.action-menu-floating').forEach(m=>m.remove());
 const openMenu=(dot)=>{
   closeMenus();
   const cell=dot.closest('.action-cell');
   const source=qs('.action-menu',cell);
   if(!source)return;
   const menu=source.cloneNode(true);
   menu.classList.add('action-menu-floating');
   menu.classList.remove('show');
   document.body.appendChild(menu);

   const rect=dot.getBoundingClientRect();
   const gap=7;
   const mw=Math.max(menu.offsetWidth||160,155);
   const mh=menu.offsetHeight||84;
   let left=rect.right-mw;
   let top=rect.bottom+gap;

   if(top+mh>window.innerHeight-8) top=rect.top-mh-gap;
   if(left<8) left=8;
   if(left+mw>window.innerWidth-8) left=window.innerWidth-mw-8;
   if(top<8) top=8;

   menu.style.left=`${Math.round(left)}px`;
   menu.style.top=`${Math.round(top)}px`;
   menu.style.display='block';

   menu.addEventListener('click',ev=>{
     const action=ev.target.closest('[data-ticket-modal]');
     if(action){
       ev.preventDefault();
       closeMenus();
       loadTicketModal(action.dataset.ticketModal,action.dataset.ticketId);
     }
   });
 };
 document.addEventListener('click',e=>{
   const dot=e.target.closest('[data-action-menu]');
   if(dot){
     e.preventDefault();
     e.stopPropagation();
     openMenu(dot);
     return;
   }
   if(!e.target.closest('.action-menu-floating')) closeMenus();
 });
 window.addEventListener('scroll',closeMenus,true);
 window.addEventListener('resize',closeMenus);
}
function escapeHtml(v){return String(v??'').replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c]));}
function setupSearchSelects(){qsa('[data-search-select]').forEach(box=>{const input=qs('.search-select-input',box),hidden=qs('input[type=hidden]',box),results=qs('.search-results',box),url=box.dataset.url;let timer=0,request=0;
 const load=()=>{clearTimeout(timer);const q=input.value.trim();const requestId=++request;results.innerHTML='<div class="search-empty"><span class="spinner-border spinner-border-sm me-2" role="status"></span>Loading...</div>';results.classList.add('show');timer=setTimeout(async()=>{try{const r=await fetch(`${url}&q=${encodeURIComponent(q)}`,{credentials:'same-origin',headers:{'Accept':'application/json'}});const text=await r.text();let data;try{data=JSON.parse(text);}catch(_){throw new Error('Invalid JSON response');}if(requestId!==request)return;if(!r.ok||!Array.isArray(data))throw new Error(data?.error||'Search failed');let html=data.length?data.map(x=>`<button type="button" class="dropdown-item" data-id="${escapeHtml(x.id)}" data-label="${escapeHtml(x.label)}">${escapeHtml(x.label)}${x.check_no && !String(x.label||'').includes('('+x.check_no+')')?` <small class="text-muted">(${escapeHtml(x.check_no)})</small>`:''}</button>`).join(''):'<div class="search-empty">No options found.</div>';if(!q&&data.length>=50)html+='<div class="search-empty border-top mt-1">Showing the first 50 options. Type one character to search.</div>';results.innerHTML=html;results.classList.add('show');}catch(err){if(requestId!==request)return;results.innerHTML='<div class="search-empty text-danger">Unable to load options. Please try again.</div>';results.classList.add('show');}},120)};
 input.addEventListener('input',()=>{hidden.value='';load()});input.addEventListener('focus',()=>{if(!input.value.trim())load()});
 results.addEventListener('click',e=>{const b=e.target.closest('button[data-id]');if(!b)return;input.value=b.dataset.label;hidden.value=box.dataset.valueMode==='label'?b.dataset.label:b.dataset.id;results.classList.remove('show');});
 document.addEventListener('click',e=>{if(!box.contains(e.target))results.classList.remove('show');});
});}
/* Any long dropdown becomes type-to-search. The real <select> stays in the form (visually hidden), so its value, change events,
   validation and the page's own scripts keep working. New selects (ajax modals, lists filled by a script) are picked up too;
   data-no-search opts one out. */
const LONG_SELECT=15;
function enhanceSelect(sel){
 if(sel.dataset.searchReady||sel.multiple||sel.size>1||sel.hasAttribute('data-no-search')||sel.options.length<LONG_SELECT)return;
 sel.dataset.searchReady='1';
 const box=document.createElement('div'),input=document.createElement('input'),results=document.createElement('div');
 box.className='search-select flex-grow-1';if(sel.style.width)box.style.width=sel.style.width;
 input.type='text';input.autocomplete='off';input.className='form-select select-search-input'+(sel.classList.contains('form-select-sm')?' form-select-sm':'');
 results.className='search-results';
 if(sel.id){input.id=sel.id+'__search';const lab=document.querySelector(`label[for="${CSS.escape(sel.id)}"]`);if(lab)lab.htmlFor=input.id;}
 else if(sel.getAttribute('aria-label'))input.setAttribute('aria-label',sel.getAttribute('aria-label'));
 sel.parentNode.insertBefore(box,sel);box.append(input,results,sel);
 sel.classList.add('visually-hidden');sel.tabIndex=-1;
 const blankOption=()=>{const o=sel.options[0];return o&&(o.value===''||o.value==='0')?o:null;};
 const sync=()=>{const o=sel.options[sel.selectedIndex],b=blankOption();input.value=o&&o!==b?o.text.trim():'';input.title=input.value;input.placeholder=b?b.text.trim():'Type to search';input.disabled=sel.disabled;};
 // the page's scripts set select.value / selectedIndex directly (no event): keep the box in step
 ['value','selectedIndex'].forEach(k=>{const p=Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype,k);Object.defineProperty(sel,k,{configurable:true,get(){return p.get.call(this);},set(v){p.set.call(this,v);sync();}});});
 let active=-1;
 /* The list floats above everything (position:fixed), so a scrolling modal body or its footer can never hide it.
    It opens downwards, or upwards when there is clearly more room above (e.g. the last field of a form). */
 const place=()=>{if(!results.classList.contains('show'))return;
  const r=input.getBoundingClientRect(),vh=window.innerHeight,below=vh-r.bottom-10,above=r.top-10,want=280;
  const up=below<Math.min(want,200)&&above>below,h=Math.max(120,Math.min(want,up?above:below));
  Object.assign(results.style,{position:'fixed',left:r.left+'px',right:'auto',width:Math.max(r.width,200)+'px',maxHeight:h+'px',
   top:up?'auto':(r.bottom+4)+'px',bottom:up?(vh-r.top+4)+'px':'auto',zIndex:'1090'});};
 window.addEventListener('scroll',place,true);window.addEventListener('resize',place);
 const close=()=>{results.classList.remove('show');results.removeAttribute('style');active=-1;};
 const mark=()=>{const bs=qsa('button',results);bs.forEach((b,i)=>b.classList.toggle('active',i===active));if(bs[active])bs[active].scrollIntoView({block:'nearest'});};
 const render=q=>{const t=q.trim().toLowerCase(),b=blankOption();
  const rows=[...sel.options].map((o,i)=>[o,i]).filter(([o])=>!o.disabled&&(t?o!==b&&o.text.toLowerCase().includes(t):true));
  results.innerHTML=rows.length?rows.map(([o,i])=>`<button type="button" class="dropdown-item" tabindex="-1" data-i="${i}">${escapeHtml(o.text.trim())}</button>`).join(''):'<div class="search-empty">No options found.</div>';
  active=t&&rows.length?0:-1;results.classList.add('show');place();mark();};
 const pick=i=>{const changed=sel.selectedIndex!==i;sel.selectedIndex=i;close();if(changed)sel.dispatchEvent(new Event('change',{bubbles:true}));};
 input.addEventListener('focus',()=>{input.select();render('');});
 input.addEventListener('input',()=>render(input.value));
 input.addEventListener('keydown',e=>{const n=qsa('button',results).length;
  if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();if(!results.classList.contains('show'))render('');if(n){active=(active+(e.key==='ArrowDown'?1:n-1)+(active<0&&e.key==='ArrowUp'?1:0))%n;mark();}}
  else if(e.key==='Enter'){e.preventDefault();const b=qsa('button',results)[active];if(b&&results.classList.contains('show'))pick(Number(b.dataset.i));}
  else if(e.key==='Escape'&&results.classList.contains('show')){e.preventDefault();e.stopPropagation();close();sync();}});
 results.addEventListener('mousedown',e=>e.preventDefault());   // keep the focus in the box while choosing
 results.addEventListener('click',e=>{const b=e.target.closest('button[data-i]');if(b)pick(Number(b.dataset.i));});
 // text that was typed but not chosen never selects anything: emptied goes back to "All ...", anything else to the current choice
 input.addEventListener('blur',()=>{close();if(input.value.trim()===''&&blankOption()&&sel.selectedIndex!==0)pick(0);sync();});
 sel.addEventListener('change',sync);
 if(sel.form)sel.form.addEventListener('reset',()=>setTimeout(sync));
 new MutationObserver(sync).observe(sel,{childList:true,subtree:true,attributes:true,attributeFilter:['disabled']});
 sync();
}
function setupSearchableSelects(){
 const scan=()=>qsa('select').forEach(enhanceSelect);scan();
 let timer=0;new MutationObserver(()=>{clearTimeout(timer);timer=setTimeout(scan,80);}).observe(document.body,{childList:true,subtree:true});
}
function setupLoginSlideshow(){
 const slides=qsa('.login-slide'), dots=qsa('.login-slide-dots span');
 if(slides.length<2)return;
 let i=slides.findIndex(x=>x.classList.contains('active'));
 if(i<0)i=0;
 let timer=null;
 const show=n=>{
   i=(n+slides.length)%slides.length;
   slides.forEach((x,k)=>x.classList.toggle('active',k===i));
   dots.forEach((x,k)=>x.classList.toggle('active',k===i));
 };
 const start=()=>{
   if(timer)clearInterval(timer);
   timer=setInterval(()=>{ if(!document.hidden)show(i+1); },5000);
 };
 show(i);
 dots.forEach((dot,k)=>dot.addEventListener('click',()=>{show(k);start();}));
 document.addEventListener('visibilitychange',start);
 start();
} 
function setupDataTable(){
 const table=qs('#ticketsTable'); if(!table||table.dataset.ready==='1')return; table.dataset.ready='1';
 const wrapper=table.closest('.table-responsive'); if(!wrapper)return;
 const outer=document.createElement('div'); outer.className='dt-wrapper'; wrapper.parentNode.insertBefore(outer,wrapper); outer.appendChild(wrapper);
 const toolbar=document.createElement('div'); toolbar.className='dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap';
 const buttons=document.createElement('div'); buttons.className='dt-buttons';
 const search=document.createElement('div'); search.className='dt-search d-flex align-items-center gap-2';
 search.innerHTML='<label for="ticketSearch" class="small text-muted mb-0">Search:</label><input id="ticketSearch" class="form-control form-control-sm" type="search" placeholder="Search"><select id="ticketStatusFilter" class="form-select form-select-sm" aria-label="Filter tickets by status"><option value="">All statuses</option></select><select id="ticketPriorityFilter" class="form-select form-select-sm" aria-label="Filter tickets by priority"><option value="">All priorities</option></select>';
 toolbar.append(buttons,search); outer.insertBefore(toolbar,wrapper);
 [['Copy','copy'],['CSV','csv'],['Excel','excel'],['PDF','pdf'],['Print','print']].forEach(([label,action])=>{
   const b=document.createElement('button'); b.type='button'; b.className='dt-btn'; b.textContent=label;
   b.addEventListener('click',()=>action==='copy'?copyTable(table):action==='csv'?exportCsv(table,'helpdesk-tickets.csv'):action==='excel'?exportExcel(table,'helpdesk-tickets.xls'):printTable(table,action==='pdf','ICT Help Desk Tickets'));
   buttons.appendChild(b);
 });
 const tbody=qs('tbody',table),rows=qsa('tr',tbody),noDataRow=qs('tr.no-data-row',tbody),realRows=rows.filter(r=>!r.classList.contains('no-data-row')&&qsa('td',r).length);
 const footer=document.createElement('div'); footer.className='dt-footer d-flex justify-content-between align-items-center gap-3 flex-wrap';
 const left=document.createElement('div'); left.className='dt-length'; left.innerHTML='<label class="mb-0">Show <select class="form-select form-select-sm d-inline-block w-auto"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label>';
 const info=document.createElement('div'),pag=document.createElement('div'); pag.className='dt-pagination d-flex gap-1'; footer.append(info,pag,left); outer.appendChild(footer);
 const sel=qs('select',left),statusFilter=qs('#ticketStatusFilter'),priorityFilter=qs('#ticketPriorityFilter'); let filtered=realRows.slice(),page=1,len=10,sortCol=6,sortDir='asc';
 const statusOrder=table.dataset.statusOrder==='agent'?['Assigned','In Progress','Pending','Resolved','Closed','Cancelled']:['Open','Assigned','In Progress','Pending','Resolved','Closed','Cancelled'];
 const statusRank=value=>{const index=statusOrder.indexOf(value);return index<0?statusOrder.length:index;};
 const fillFilter=(select,col)=>{const vals=[...new Set(realRows.map(r=>qsa('td',r)[col]?.innerText.trim()).filter(Boolean))].sort();vals.forEach(v=>{const o=document.createElement('option');o.value=v;o.textContent=v;select.appendChild(o);});};fillFilter(statusFilter,6);fillFilter(priorityFilter,5);
 function applyTicketFilters(){const term=qs('#ticketSearch').value.toLowerCase().trim(),st=statusFilter.value,pr=priorityFilter.value;filtered=realRows.filter(r=>{const c=qsa('td',r);return r.innerText.toLowerCase().includes(term)&&(!st||c[6]?.innerText.trim()===st)&&(!pr||c[5]?.innerText.trim()===pr)});page=1;render();}
 function render(){
   filtered.sort((a,b)=>{const av=qsa('td',a)[sortCol]?.innerText.trim()||'',bv=qsa('td',b)[sortCol]?.innerText.trim()||'';if(sortCol===6){const diff=statusRank(av)-statusRank(bv);if(diff!==0)return diff*(sortDir==='asc'?1:-1);const ad=qsa('td',a)[8]?.innerText.trim()||'',bd=qsa('td',b)[8]?.innerText.trim()||'';return bd.localeCompare(ad);}return (av.toLowerCase()<bv.toLowerCase()?-1:av.toLowerCase()>bv.toLowerCase()?1:0)*(sortDir==='asc'?1:-1)});
   const total=filtered.length,pages=Math.max(1,Math.ceil(total/len)); if(page>pages)page=pages;
   const pageRows=filtered.slice((page-1)*len,page*len); const visible=new Set(pageRows); realRows.forEach(r=>r.style.display=visible.has(r)?'':'none'); if(noDataRow)noDataRow.style.display=total===0?'':'none'; pageRows.forEach((r,i)=>{const cell=qsa('td',r)[0]; if(cell) cell.textContent=String((page-1)*len+i+1);});
   info.textContent=total?`Showing ${(page-1)*len+1}–${Math.min(page*len,total)} of ${total} tickets`:'No data available in table'; pag.innerHTML='';
   const add=(text,disabled,active,fn)=>{const b=document.createElement('button');b.type='button';b.className='dt-page'+(active?' active':'');b.textContent=text;b.disabled=disabled;b.addEventListener('click',fn);pag.appendChild(b)};
   add('Previous',page===1,false,()=>{page--;render()});
   const max=7,start=Math.max(1,Math.min(page-Math.floor(max/2),pages-max+1)); for(let n=start;n<start+Math.min(max,pages);n++)add(String(n),false,n===page,()=>{page=n;render()});
   add('Next',page===pages,false,()=>{page++;render()});
 }
 qs('#ticketSearch').addEventListener('input',applyTicketFilters);statusFilter.addEventListener('change',applyTicketFilters);priorityFilter.addEventListener('change',applyTicketFilters);
 sel.addEventListener('change',e=>{len=Number(e.target.value);page=1;render()});
 const sortCells=qsa('thead th, tfoot th',table).filter(th=>th.cellIndex!==0&&th.cellIndex!==9);
 const markSort=()=>sortCells.forEach(th=>{const on=th.cellIndex===sortCol;th.classList.toggle('sort-asc',on&&sortDir==='asc');th.classList.toggle('sort-desc',on&&sortDir==='desc');});
 const sortTickets=i=>{sortDir=sortCol===i&&sortDir==='asc'?'desc':'asc';sortCol=i;page=1;markSort();render()};
 sortCells.forEach(th=>{const i=th.cellIndex;th.classList.add('is-sortable');th.tabIndex=0;th.title='Click to sort';th.addEventListener('click',()=>sortTickets(i));th.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();sortTickets(i)}})}); markSort(); render();
}

function setupUnifiedSettingsTables(){
 const tables=qsa('.primis-data-table').filter(t=>!['ticketsTable','userTable','roleTable','targetTable'].includes(t.id)&&t.dataset.unifiedReady!=='1');
 tables.forEach((table,index)=>{
  table.dataset.unifiedReady='1';
  const wrap=table.closest('.table-responsive'); if(!wrap)return;
  const parent=wrap.parentNode;
  const outer=document.createElement('div');outer.className='dt-wrapper unified-dt-wrapper';
  parent.insertBefore(outer,wrap);outer.appendChild(wrap);
  const toolbar=document.createElement('div');toolbar.className='dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap';
  const buttons=document.createElement('div');buttons.className='dt-buttons';
  const tools=[['Copy','copy'],['CSV','csv'],['Excel','excel'],['PDF','pdf'],['Print','print']];
  tools.forEach(([label,kind])=>{const b=document.createElement('button');b.type='button';b.className='dt-btn';b.textContent=label;b.addEventListener('click',()=>{if(kind==='copy')copyTable(table);else if(kind==='csv')exportCsv(table);else if(kind==='excel')exportExcel(table);else printTable(table,kind==='pdf');});buttons.appendChild(b);});
  const filters=document.createElement('div');filters.className='d-flex align-items-center gap-2 flex-wrap';
  const search=document.createElement('input');search.type='search';search.className='form-control form-control-sm';search.placeholder='Search';search.setAttribute('aria-label','Search table');
  filters.appendChild(search);
  const statusIndex=Array.from(table.tHead?.rows[0]?.cells||[]).findIndex(th=>/status|active|locked|priority/i.test(th.textContent));
  let status=null;
  if(statusIndex>=0){status=document.createElement('select');status.className='form-select form-select-sm';status.setAttribute('aria-label','Filter by status');status.innerHTML='<option value="">All statuses</option>';const vals=[...new Set([...table.tBodies[0].rows].filter(r=>r.cells.length>1&&!r.classList.contains('primis-empty-row')).map(r=>r.cells[statusIndex]?.innerText.trim()).filter(Boolean))].sort();vals.forEach(v=>{const o=document.createElement('option');o.value=v;o.textContent=v;status.appendChild(o)});filters.appendChild(status);}
  toolbar.append(buttons,filters);outer.insertBefore(toolbar,wrap);
  const footer=document.createElement('div');footer.className='dt-footer d-flex justify-content-between align-items-center gap-3 flex-wrap';
  const length=document.createElement('div');length.className='dt-length';length.innerHTML='<label class="mb-0">Show <select class="form-select form-select-sm d-inline-block w-auto"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label>';
  const info=document.createElement('div');info.className='dt-info';
  const pag=document.createElement('div');pag.className='dt-pagination d-flex gap-1';
  footer.append(info,pag,length);outer.appendChild(footer);
  const sizeSelect=length.querySelector('select');
  const body=table.tBodies[0];if(!body)return;
  const isEmptyStateRow=r=>r.classList.contains('primis-empty-row')||r.classList.contains('no-data-row')||r.classList.contains('user-no-data')||r.classList.contains('role-no-data')||!!r.querySelector('.primis-empty-state');
  const all=[...body.rows].filter(r=>r.cells.length>1&&!isEmptyStateRow(r));
  let page=1,size=10;
  const emptyMessage=table.dataset.emptyMessage||'No data available in table';
  let empty=[...body.rows].find(isEmptyStateRow);
  if(!empty){empty=document.createElement('tr');body.appendChild(empty);}
  empty.className='primis-empty-row';
  let emptyCell=empty.querySelector('td');
  if(!emptyCell){empty.replaceChildren();emptyCell=document.createElement('td');empty.appendChild(emptyCell);}
  emptyCell.colSpan=Math.max(1,table.tHead?.rows[0]?.cells.length||1);
  emptyCell.className='primis-empty-state';
  emptyCell.textContent=emptyMessage;
  // Remove any legacy/duplicate empty-state rows so only the canonical message can appear.
  [...body.rows].filter(r=>r!==empty&&isEmptyStateRow(r)).forEach(r=>r.remove());
  function render(){
   const q=search.value.trim().toLowerCase(),st=status?.value||'';
   const matched=all.filter(r=>r.innerText.toLowerCase().includes(q)&&(!st||(r.cells[statusIndex]?.innerText.trim()===st)));
   size=Number(sizeSelect.value)||10;const pages=Math.max(1,Math.ceil(matched.length/size));page=Math.min(page,pages);
   all.forEach(r=>r.hidden=true);matched.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;if(r.cells[0]&&/^\d+$/.test(r.cells[0].innerText.trim()))r.cells[0].textContent=String((page-1)*size+i+1);});
   empty.hidden=matched.length!==0;info.textContent=matched.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,matched.length)} of ${matched.length} entries`:emptyMessage;
   pag.innerHTML='';const add=(label,disabled,active,fn)=>{const b=document.createElement('button');b.type='button';b.className='dt-page'+(active?' active':'');b.textContent=label;b.disabled=disabled;b.addEventListener('click',fn);pag.appendChild(b);};
   add('Previous',page===1,false,()=>{page--;render()});
   const max=7,start=Math.max(1,Math.min(page-3,pages-max+1));for(let n=start;n<start+Math.min(max,pages);n++)add(String(n),false,n===page,()=>{page=n;render()});
   add('Next',page===pages,false,()=>{page++;render()});
  }
  search.addEventListener('input',()=>{page=1;render()});status?.addEventListener('change',()=>{page=1;render()});sizeSelect.addEventListener('change',()=>{page=1;render()});render();
  table.addEventListener('primis:table-sorted',()=>{all.sort((a,b)=>a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1);page=1;render()});
 });
}

/* Click-to-sort for every data table: a click (or Enter/Space) on a column head or on the matching foot cell sorts the rows
   ascending, a second click descending. Numbers, money ("Tsh 1,200,000/="), percentages and dates sort by value; empty cells last.
   A cell may set data-sort-value. Tables in modals, with a multi-row head, or marked data-no-sort are left alone.
   Pages that page their rows listen for 'primis:table-sorted' on the table and redraw in the new row order. */
/* every table with a header also repeats it at the bottom. Text only: no ids, checkboxes or buttons from the header. Opt out with data-no-tfoot. */
function addTableFooter(table){
 if(table.tFoot||!table.tHead||table.hasAttribute('data-no-tfoot')||!table.tHead.rows.length||!table.tHead.textContent.trim())return;
 const foot=document.createElement('tfoot');foot.dataset.autoFoot='1';
 [...table.tHead.rows].forEach(row=>{const tr=foot.insertRow();[...row.cells].forEach(cell=>{const th=document.createElement('th');th.className=cell.className;th.colSpan=cell.colSpan;th.rowSpan=cell.rowSpan;th.textContent=cell.textContent.trim();tr.appendChild(th);});});
 table.appendChild(foot);
}
function setupTableFooters(){
 qsa('table').forEach(addTableFooter);
 let queued=false;   // tables that arrive later (AJAX modals, tables built by scripts)
 new MutationObserver(()=>{if(queued)return;queued=true;requestAnimationFrame(()=>{queued=false;qsa('table').forEach(addTableFooter);});}).observe(document.body,{childList:true,subtree:true});
}

function setupTableSorting(){
 const skipHead=/^(s\/?\s*no\.?|#|action|actions)$/i;
 const emptyVal=/^(|—|-|n\/a)$/i;
 const parse=cell=>{
  const raw=(cell?.dataset.sortValue??cell?.innerText??'').trim();
  if(emptyVal.test(raw))return {e:1};
  const n=raw.replace(/tsh|\/=|,|%|\s/gi,'');
  if(/^-?\d+(\.\d+)?$/.test(n))return {e:0,t:0,v:Number(n)};
  let m=raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
  if(m)return {e:0,t:0,v:Date.UTC(+m[1],m[2]-1,+m[3],+(m[4]||0),+(m[5]||0))};
  m=raw.match(/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})/);
  if(m)return {e:0,t:0,v:Date.UTC(+m[3],m[2]-1,+m[1])};
  return {e:0,t:1,v:raw.toLowerCase()};
 };
 const cmp=(a,b)=>a.t!==b.t?a.t-b.t:(a.t?a.v.localeCompare(b.v,undefined,{numeric:true}):a.v-b.v);
 qsa('table').forEach(table=>{
  if(table.dataset.sortReady==='1'||table.id==='ticketsTable'||table.hasAttribute('data-no-sort')||table.closest('.modal'))return;
  const head=table.tHead,body=table.tBodies[0];
  if(!head||!body||head.rows.length!==1)return;
  const headCells=[...head.rows[0].cells];
  if(headCells.some(c=>c.colSpan>1))return;
  table.dataset.sortReady='1';
  const footRow=table.tFoot?.rows[0],footCells=footRow&&footRow.cells.length===headCells.length&&![...footRow.cells].some(c=>c.colSpan>1)?[...footRow.cells]:[];
  let col=-1,dir=1;
  const sortBy=i=>{
   dir=col===i?-dir:1;col=i;
   const isData=r=>r.cells.length>1&&!r.querySelector('.primis-empty-state');
   const rows=[...body.rows],data=rows.filter(isData).map((r,k)=>({r,k,s:parse(r.cells[i])})),rest=rows.filter(r=>!isData(r));
   data.sort((a,b)=>a.s.e!==b.s.e?a.s.e-b.s.e:(a.s.e?0:cmp(a.s,b.s)*dir)||a.k-b.k);
   body.append(...data.map(d=>d.r),...rest);
   [...headCells,...footCells].forEach(c=>{const on=c.cellIndex===i;c.classList.toggle('sort-asc',on&&dir===1);c.classList.toggle('sort-desc',on&&dir===-1);if(c.parentElement===head.rows[0])c.setAttribute('aria-sort',on?(dir===1?'ascending':'descending'):'none');});
   table.dispatchEvent(new CustomEvent('primis:table-sorted',{bubbles:true,detail:{column:i,direction:dir===1?'asc':'desc'}}));
  };
  [...headCells,...footCells].forEach(c=>{
   const label=c.innerText.trim(),i=c.cellIndex;
   if(!label||skipHead.test(label)||c.querySelector('input,select,button'))return;
   c.classList.add('is-sortable');c.tabIndex=0;c.title='Click to sort';
   c.addEventListener('click',e=>{if(e.target.closest('a,input,select,button'))return;sortBy(i);});
   c.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();sortBy(i);}});
  });
 });
}

/* exports: every data row (also rows hidden by paging), without the repeated header at the bottom, the "No data" row
   or the Action column (buttons only). The title comes from data-export on the table, else the page heading. */
const exportTitle=t=>(t.dataset.export||qs('.page-title,.topbar-title,main h1,h1')?.innerText||document.title.split(/[|–]/)[0]||'PRIMIS').trim();
const exportFile=(t,ext)=>(exportTitle(t).toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'')||'primis-table')+'.'+ext;
function exportClone(t){
 const c=t.cloneNode(true);const headTxt=c.tHead?c.tHead.textContent.replace(/\s+/g,' ').trim():null;
 qsa('tfoot',c).forEach(f=>{if(f.dataset.autoFoot||f.textContent.replace(/\s+/g,' ').trim()===headTxt)f.remove();});   // a foot that only repeats the head is not data (totals rows stay)
 const isEmpty=r=>r.matches('.primis-empty-row,.no-data-row,.ss-no-data,.user-no-data,.role-no-data')||!!r.querySelector('.primis-empty-state');
 const rows=[...c.rows],data=rows.filter(r=>!r.closest('thead,tfoot')&&!isEmpty(r));
 if(data.length)rows.filter(isEmpty).forEach(r=>r.remove());
 [...c.rows].forEach(r=>{r.hidden=false;r.style.display='';});
 const head=c.tHead?.rows[0],n=head?head.cells.length:0;
 // a column is left out when it is headed Action(s), or when every data cell holds only buttons / forms (e.g. a Lock column)
 const body=[...c.rows].filter(r=>!r.closest('thead,tfoot')&&r.cells.length===n);
 const ctrlOnly=x=>{const k=x.cloneNode(true);const had=qsa('button,form,select,input,a.btn',k).length>0;qsa('button,form,select,input,a.btn',k).forEach(e=>e.remove());return had&&!k.textContent.trim();};
 const drop=head&&![...head.cells].some(x=>x.colSpan>1)?[...head.cells].filter(x=>/^actions?$/i.test(x.textContent.trim())||(body.length&&body.every(r=>ctrlOnly(r.cells[x.cellIndex])))).map(x=>x.cellIndex).sort((a,b)=>b-a):[];
 if(drop.length)[...c.rows].forEach(r=>{if(r.cells.length===n)drop.forEach(i=>r.deleteCell(i));});
 return c;
}
const cellText=x=>x.textContent.replace(/\s+/g,' ').trim();
const exportRows=t=>[...exportClone(t).rows];
const tableHtml=t=>exportClone(t).outerHTML;
function copyTable(t){const rows=exportRows(t);navigator.clipboard?.writeText(rows.map(r=>[...r.cells].map(cellText).join('\t')).join('\n'));}
function exportCsv(t,name){const rows=exportRows(t);const csv='﻿'+rows.map(r=>[...r.cells].map(c=>'"'+cellText(c).replaceAll('"','""')+'"').join(',')).join('\n');const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));a.download=name||exportFile(t,'csv');a.click();setTimeout(()=>URL.revokeObjectURL(a.href),500);}
function exportExcel(t,name){const html='<html><head><meta charset="UTF-8"></head><body>'+tableHtml(t)+'</body></html>';const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([html],{type:'application/vnd.ms-excel'}));a.download=name||exportFile(t,'xls');a.click();setTimeout(()=>URL.revokeObjectURL(a.href),500);}
function printTable(t,pdf=false,title){const h=(title||exportTitle(t)).replace(/[<>&]/g,ch=>({'<':'&lt;','>':'&gt;','&':'&amp;'}[ch]));const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>'+h+'</title><style>body{font:12px Arial;padding:20px}h2{text-align:center}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>'+h+'</h2>'+tableHtml(t)+'</body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);}

/* Copy / CSV / Excel / PDF / Print above any table marked data-export="Title" that has no toolbar of its own
   (pages with their own search and paging keep them; this adds the export buttons only). */
function setupExportButtons(){
 qsa('table[data-export]').forEach(t=>{
  if(t.dataset.exportReady==='1'||t.closest('.dt-wrapper'))return; t.dataset.exportReady='1';
  const anchor=t.closest('.table-responsive')||t;
  const bar=document.createElement('div');bar.className='dt-buttons export-only-bar';
  [['Copy','copy'],['CSV','csv'],['Excel','excel'],['PDF','pdf'],['Print','print']].forEach(([label,kind])=>{const b=document.createElement('button');b.type='button';b.className='dt-btn';b.textContent=label;b.title=label+' - '+exportTitle(t);
   b.addEventListener('click',()=>{if(kind==='copy')copyTable(t);else if(kind==='csv')exportCsv(t);else if(kind==='excel')exportExcel(t);else printTable(t,kind==='pdf');});bar.appendChild(b);});
  anchor.parentNode.insertBefore(bar,anchor);
 });
}

/* Session timeout colour for a percentage of time left: each stage's own colour is pure at the middle of the stage
   (success 87.5%, primary 62.5%, warning 37.5%, danger 12.5%) and blends evenly into the next one in between.
   line = ring and bar; icon = hourglass (a darker amber, so it stays readable on the light circle). */
function sessionStageColour(pct){
 const stops=[[87.5,[25,135,84],[25,135,84]],[62.5,[13,110,253],[13,110,253]],[37.5,[255,193,7],[184,132,0]],[12.5,[220,53,69],[220,53,69]]];
 const rgb=a=>'rgb('+a.map(v=>Math.round(v)).join(',')+')';
 if(pct>=stops[0][0])return {line:rgb(stops[0][1]),icon:rgb(stops[0][2])};
 if(pct<=stops[3][0])return {line:rgb(stops[3][1]),icon:rgb(stops[3][2])};
 for(let i=0;i<3;i++){const a=stops[i],b=stops[i+1];if(pct<=a[0]&&pct>=b[0]){const t=(a[0]-pct)/(a[0]-b[0]),mix=(x,y)=>x.map((v,k)=>v+(y[k]-v)*t);return {line:rgb(mix(a[1],b[1])),icon:rgb(mix(a[2],b[2]))};}}
 return {line:rgb(stops[3][1]),icon:rgb(stops[3][2])};
}
function setupIdleSession(){
 const cfg=window.PRIMIS_SESSION;if(!cfg||!window.bootstrap?.Modal)return;
 const modalEl=document.getElementById('sessionWarningModal'), countdown=document.getElementById('sessionCountdown'), countdownTrack=document.querySelector('.session-countdown-track span'), countdownRing=document.querySelector('.session-warning-symbol-wrap'), stay=document.getElementById('sessionStayButton'), logoutButton=document.getElementById('sessionLogoutButton');
 if(!modalEl||!countdown||!stay||!logoutButton)return;
 const modal=bootstrap.Modal.getOrCreateInstance(modalEl,{backdrop:'static',keyboard:false,focus:true});
 const idleLimit=Number(cfg.idleMs)||900000, warningMs=Number(cfg.warningMs)||180000, warningAt=idleLimit-warningMs;
 let lastActivity=Date.now(), expired=false, checking=false, interval=null, lastServerSync=Date.now();
 const format=ms=>{const sec=Math.max(0,Math.ceil(ms/1000));return String(Math.floor(sec/60)).padStart(2,'0')+':'+String(sec%60).padStart(2,'0')};
 function goLogin(){if(expired)return;expired=true;clearInterval(interval);window.location.replace(cfg.logoutUrl+'?reason=timeout');}
 async function checkServer(action='check'){
   const body=new URLSearchParams();if(action==='extend')body.set('action','extend');
   const options={method:'POST',credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'},body};
   if(action==='extend')options.headers['X-CSRF-Token']=cfg.csrfToken||'';
   const response=await fetch(cfg.keepaliveUrl,options);
   if(response.status===401){goLogin();return false;}
   if(!response.ok)throw new Error('Session validation failed');
   const data=await response.json();if(data.expired){goLogin();return false;}return data;
 }
 function markActivity(event){
   if(expired||modalEl.classList.contains('show'))return;
   // Ignore synthetic events and events that do not represent real user input.
   if(event&&event.isTrusted===false)return;
   lastActivity=Date.now();
 }
 ['click','keydown','mousemove','mousedown','scroll','touchstart','input','pointerdown'].forEach(type=>document.addEventListener(type,markActivity,{passive:true,capture:true}));
 async function tick(){
   if(expired||checking)return;
   const idle=Date.now()-lastActivity;
   if(idle>=idleLimit){goLogin();return;}
   if(idle>=warningAt){const remaining=Math.max(0,idleLimit-idle),left=Math.max(0,Math.min(1,remaining/warningMs));countdown.textContent=format(remaining);if(countdownTrack)countdownTrack.style.width=(left*100)+'%';
     // the ring around the hourglass shrinks with the time left; ring, hourglass and bar share one colour by stage
     // (100-76% success, 75-51% primary, 50-26% warning, 25-0% danger) and FADE from one stage into the next
     const pct=left*100,level=pct>75?'success':pct>50?'primary':pct>25?'warning':'danger',c=sessionStageColour(pct);
     if(countdownRing){countdownRing.style.setProperty('--session-left',left.toFixed(4));countdownRing.dataset.level=level;countdownRing.style.setProperty('--sw-c',c.line);countdownRing.style.setProperty('--sw-i',c.icon);}
     if(countdownTrack){const tr=countdownTrack.parentElement;tr.dataset.level=level;tr.style.setProperty('--sw-c',c.line);}
     if(!modalEl.classList.contains('show'))modal.show();}
   // Keep the server activity timestamp synchronized only while the user is active.
   if(!modalEl.classList.contains('show') && Date.now()-lastServerSync>=30000){
     checking=true;lastServerSync=Date.now();
     try{await checkServer(idle<30000?'extend':'check');}
     catch(_){/* local timer remains active if the network briefly fails */}
     finally{checking=false;}
   }
 }
 interval=setInterval(tick,250);
 stay.addEventListener('click',async()=>{
   if(expired)return;stay.disabled=true;
   try{const result=await checkServer('extend');if(result===false)return;lastActivity=Date.now();lastServerSync=lastActivity;modal.hide();}
   catch(_){countdown.textContent='Retry';}
   finally{stay.disabled=false;}
 });
 logoutButton.addEventListener('click',()=>{if(expired)return;expired=true;window.location.replace(cfg.logoutUrl);});
 // Back/forward cache can restore old protected HTML. Validate server session before allowing use.
 window.addEventListener('pageshow',async event=>{
   if(!event.persisted||expired)return;
   checking=true;
   try{const result=await checkServer('check');if(result!==false){lastActivity=Date.now();lastServerSync=lastActivity;modal.hide();}}
   catch(_){goLogin();}
   finally{checking=false;}
 });
 modalEl.addEventListener('hide.bs.modal',event=>{if(!expired&&Date.now()-lastActivity>=warningAt)event.preventDefault();});
 window.addEventListener('pagehide',()=>clearInterval(interval));
}

document.addEventListener('DOMContentLoaded',()=>{setupIdleSession();setupSidebar();setupPasswordToggles();setupAjaxModals();setupTicketModals();setupActionMenus();setupSearchSelects();setupSearchableSelects();setupTableFooters();setupDataTable();setupUnifiedSettingsTables();setupExportButtons();setupTableSorting();setupLoginSlideshow();});
})();


/* The system's own message windows, in place of the browser's alert/confirm ("localhost says"). A native <dialog> sits above any open
   Bootstrap window; placed inside that window so its focus trap does not fight the dialog. primisAlert(text), await primisConfirm(text, {...}),
   or data-confirm="text" on a submit button (data-confirm-title, data-confirm-yes, data-confirm-no). */
window.primisDialog=function({title='Please check',message='',yes='OK',no='',danger=false}={}){
 return new Promise(resolve=>{
  const d=document.createElement('dialog');d.className='primis-dialog';
  const icon=danger?'fa-exclamation-triangle text-danger':(no?'fa-question-circle text-primary':'fa-info-circle text-primary');
  d.innerHTML=`<div class="modal-content"><div class="modal-header"><h2 class="modal-title fs-5"><i class="fa ${icon} me-2" aria-hidden="true"></i><span class="pd-title"></span></h2></div><div class="modal-body"><p class="mb-0 pd-text"></p></div><div class="modal-footer">${no?'<button type="button" class="btn btn-light pd-no"></button>':''}<button type="button" class="btn ${danger?'btn-danger':'btn-primary'} pd-yes"></button></div></div>`;
  d.querySelector('.pd-title').textContent=title;d.querySelector('.pd-text').textContent=message;d.querySelector('.pd-yes').textContent=yes;
  if(no)d.querySelector('.pd-no').textContent=no;
  let done=false;
  const finish=answer=>{if(done)return;done=true;if(d.open)d.close();d.remove();resolve(answer);};   // answers at once: the close event can arrive late
  d.querySelector('.pd-yes').addEventListener('click',()=>finish(true));
  d.querySelector('.pd-no')?.addEventListener('click',()=>finish(false));
  d.addEventListener('cancel',e=>{e.preventDefault();e.stopPropagation();finish(false);});   // Esc means no, and leaves any window behind it open
  d.addEventListener('click',e=>e.stopPropagation());
  (document.querySelector('.modal.show')||document.body).appendChild(d);
  d.showModal();(no?d.querySelector('.pd-no'):d.querySelector('.pd-yes')).focus();
 });
};
window.primisAlert=(message,title='Please check')=>window.primisDialog({title,message});
window.primisConfirm=(message,{title='Please confirm',yes='Yes',no='No',danger=true}={})=>window.primisDialog({title,message,yes,no,danger});
document.addEventListener('click',e=>{
 const b=e.target.closest('[data-confirm]');if(!b)return;
 if(b.dataset.confirmed){delete b.dataset.confirmed;return;}   // the second click, after Yes, goes through normally
 e.preventDefault();e.stopImmediatePropagation();
 window.primisConfirm(b.dataset.confirm,{title:b.dataset.confirmTitle||'Please confirm',yes:b.dataset.confirmYes||'Yes',no:b.dataset.confirmNo||'No'}).then(ok=>{if(ok){b.dataset.confirmed='1';b.click();}});
},true);

/* Requester actions on a Resolved ticket: close it, or reopen it with a reason (api/ticket-modal.php, requester_action). */
document.addEventListener('click',e=>{
 const t=e.target.closest('#reopenToggle');if(!t)return;
 const box=document.getElementById('reopenBox'),ok=document.getElementById('reopenConfirm'),msg=document.getElementById('requesterActionMsg');
 const open=box.classList.contains('d-none');box.classList.toggle('d-none',!open);ok.classList.toggle('d-none',!open);t.textContent=open?'Cancel reopen':'Reopen ticket';if(msg)msg.textContent='';
 if(open)document.getElementById('reopenReason')?.focus();
});
document.addEventListener('submit',async e=>{
 const f=e.target.closest('#requesterActionForm');if(!f)return;e.preventDefault();
 const action=e.submitter?.value;if(!action)return;
 const msg=document.getElementById('requesterActionMsg');if(msg)msg.textContent='';
 const reason=(f.querySelector('[name=reason]')?.value||'').trim();
 if(action==='reopen'&&reason.length<5){if(msg)msg.textContent='Please explain briefly why the issue is not resolved (at least 5 characters).';return;}
 if(action==='close'&&!await window.primisConfirm('You will not be able to reopen this ticket afterwards.',{title:'Close this ticket?',yes:'Yes, close it',no:'Keep it open'}))return;
 const fd=new FormData(f);fd.set('requester_action',action);
 f.querySelectorAll('button').forEach(b=>b.disabled=true);
 try{
  const r=await fetch(`api/ticket-modal.php?id=${encodeURIComponent(window.currentTicketId)}&mode=view`,{method:'POST',body:fd,credentials:'same-origin'});const html=await r.text();
  if(r.ok){document.getElementById('ticketModalContent').innerHTML=html;setTimeout(()=>location.reload(),900);}
  else{if(msg)msg.textContent=html||'The action could not be completed.';f.querySelectorAll('button').forEach(b=>b.disabled=false);}
 }catch(_){if(msg)msg.textContent='The action could not be completed. Please try again.';f.querySelectorAll('button').forEach(b=>b.disabled=false);}
});
