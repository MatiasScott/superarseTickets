(() => {
'use strict';
const form=document.querySelector('#createProspectModal form');
const area=document.getElementById('prospectMergeCreateMatches');
if (!form || !area) return;
const base=String(area.dataset.baseUrl || '/').replace(/\/?$/, '/');
const safe=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const val=id=>document.getElementById(id)?.value?.trim() || '';
const url=(path,params)=>base+path+'?'+new URLSearchParams(params);
let candidates=[];
async function scan(){
 const params={correo:val('prospectCorreoPersonal'),celular:val('prospectCelular'),identificacion:val('prospectIdentificacion')};
 if(!Object.values(params).some(Boolean)){area.innerHTML='';return;}
 try{
  const response=await fetch(url('crm/prospectos/duplicados',params),{cache:'no-store'});
  const data=await response.json();if(!response.ok||!data.success)throw Error(data.error||'Error al buscar');
  candidates=data.items||[];
  area.innerHTML=candidates.length?'<div class="alert alert-warning"><strong>Contacto existente: no se creará otro registro.</strong><div class="mt-2">'+candidates.map(x=>`<div class="mb-2">#${Number(x.id)} ${safe(x.nombre)} ${safe(x.apellido)} · ${safe(x.email)} · ${safe(x.telefonos)} · ${x.interesado_id?'Ya es prospecto':'Solo contacto'} ${x.interesado_id?`<a class="btn btn-sm btn-outline-primary" href="${safe(base)}crm/interesados?tab=prospects&amp;open_contact_id=${Number(x.id)}">Abrir ficha CRM</a>`:`<button type="button" class="btn btn-sm btn-primary" data-link-id="${Number(x.id)}">Vincular al CRM</button>`}</div>`).join('')+'</div></div>':'';
 }catch(e){area.textContent='No se pudo verificar duplicados: '+e.message;}
}
['prospectCorreoPersonal','prospectCelular','prospectIdentificacion'].forEach(id=>document.getElementById(id)?.addEventListener('change',scan));
area.addEventListener('click',async e=>{
 const btn=e.target.closest('[data-link-id]'); if(!btn)return;
 const id=Number(btn.dataset.linkId);
 const name=btn.closest('.mb-2')?.textContent?.trim() || ('Contacto #'+id);
 if(!confirm('Se vinculará al CRM el contacto existente: '+name+'\nSe conservarán sus datos, correos, teléfonos, tickets e historial.\n¿Confirmar?'))return;
 btn.disabled=true;
 try {
  const body=new URLSearchParams(new FormData(form)); body.set('contacto_id',String(id));
  const response=await fetch(base+'crm/prospectos/vincular-contacto',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},body});
  const result=await response.json(); if(!response.ok||!result.success)throw Error(result.error||result.message||'No se pudo vincular');
  alert(result.message); location.href=base+'crm/interesados?tab=prospects&open_contact_id='+id;
 } catch(error) {alert('No se pudo vincular: '+error.message);btn.disabled=false;}
});
})();

(() => {
'use strict';
const root=document.getElementById('crmMergeConfig'); if(!root)return;
const base=String(root.dataset.baseUrl||'/').replace(/\/?$/,'/');
const $=id=>document.getElementById(id);
const escape=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const status=(message,error=false)=>{$('crmMergeStatus').textContent=message;$('crmMergeStatus').className=error?'mt-2 text-danger':'mt-2 text-muted';};
let candidates=[],selected=[],comparison=null, searchQuery=null, busy=false;
const eligible=c=>c.interesado_id && Number(c.prospect_count)===1 && !c.prospect_deleted_at && !Number(c.student_count);
const openUrl=id=>base+'crm/interesados?tab=prospects&open_contact_id='+Number(id);
const render=()=>{
 const unique=[...new Map(candidates.map(c=>[Number(c.id),c])).values()];
 const count=unique.filter(eligible).length;
 $('crmMergeMatches').innerHTML=unique.length?unique.map(c=>{
  const id=Number(c.id), multi=Number(c.prospect_count)>1, archived=!!c.prospect_deleted_at, student=Number(c.student_count)>0;
  const label=multi?'Varias fichas CRM':archived?'Ficha archivada':student?'Expediente estudiantil':c.interesado_id?'Prospecto':'Solo contacto';
  const action=multi||archived||student?'<span class="text-muted">Requiere revisión individual.</span>':c.interesado_id?`<a class="btn btn-sm btn-primary" href="${escape(openUrl(id))}">Abrir ficha CRM</a>`:`<button type="button" class="btn btn-sm btn-primary" data-manage-link="${id}">Vincular al CRM</button>`;
  return `<div class="border rounded p-3 mb-2"><div class="d-flex flex-wrap justify-content-between gap-2"><strong>#${id} ${escape(c.nombre)} ${escape(c.apellido)}</strong><span class="badge bg-secondary">${label}</span></div><div class="small mt-2">Correo: ${escape(c.email||'—')} · Celular: ${escape(c.telefonos||'—')} · Identificación: ${escape(c.cedula||'—')}</div><div class="small text-muted">Asesor: ${escape(c.asesor||c.origen||'—')} · Carrera: ${escape(c.carrera||'—')}</div><div class="d-flex flex-wrap gap-2 mt-2">${action}${eligible(c)&&count>=2?`<label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-merge-contact="${id}"> Seleccionar para comparar</label>`:''}</div></div>`;
 }).join('')+(count>=2?'<button type="button" class="btn btn-outline-primary" id="crmMergeCompareBtn" disabled>Comparar seleccionados</button>':'<p class="text-muted small">La combinación requiere dos prospectos distintos y no archivados.</p>'):'<p>No se encontraron coincidencias.</p><button type="button" class="btn btn-primary" id="crmMergeCreate">Crear cliente potencial</button>';
 status(unique.length+' contacto(s) encontrado(s).');
};
$('crmMergeMatches').addEventListener('change',()=>{
 const checks=[...$('crmMergeMatches').querySelectorAll('[data-merge-contact]')];
 const n=checks.filter(x=>x.checked).length;
 checks.forEach(x=>x.disabled=n>=2&&!x.checked);
 const btn=$('crmMergeCompareBtn');if(btn)btn.disabled=n!==2;
 comparison=null;$('crmMergeComparison').replaceChildren();
});
$('crmMergeSearch').addEventListener('click',async()=>{
 const query=new URLSearchParams({correo:$('crmMergeEmail').value.trim(),celular:$('crmMergePhone').value.trim(),identificacion:$('crmMergeIdentity').value.trim()});
 if(![...query.values()].some(Boolean)){status('Ingresa correo, celular o identificación.',true);return;}
 if(busy)return;busy=true;$('crmMergeSearch').disabled=true;
 selected=[];comparison=null;searchQuery=null;candidates=[];$('crmMergeMatches').replaceChildren();$('crmMergeComparison').replaceChildren();status('Buscando…');
 try{
  const response=await fetch(base+'crm/prospectos/duplicados?'+query,{cache:'no-store',headers:{Accept:'application/json'}});
  const data=await response.json();if(!response.ok||!data.success)throw Error(data.error||'No se pudo consultar');
  candidates=data.items||[];
  searchQuery=query;render();
 }catch(e){status(e.message,true);}finally{busy=false;$('crmMergeSearch').disabled=false;}
});
$('crmMergeMatches').addEventListener('click',async event=>{
 if(busy)return;
 const create=event.target.closest('#crmMergeCreate');
 if(create&&searchQuery){
  const modal=$('crmMergeModal');const target=$('createProspectModal');
  if(!window.bootstrap?.Modal||!target)return;
  modal.addEventListener('hidden.bs.modal',()=>{
   $('prospectCorreoPersonal').value=searchQuery.get('correo')||'';
   $('prospectIdentificacion').value=searchQuery.get('identificacion')||'';
   const phone=$('prospectCelular');const value=searchQuery.get('celular')||'';
   if(window.AtlasPhone)window.AtlasPhone.setValue(phone,value);else phone.value=value;
   window.bootstrap.Modal.getOrCreateInstance(target).show();
  },{once:true});window.bootstrap.Modal.getOrCreateInstance(modal).hide();return;
 }
 const link=event.target.closest('[data-manage-link]');
 if(link&&searchQuery){
  const id=Number(link.dataset.manageLink);const c=candidates.find(x=>Number(x.id)===id);
  if(!c||c.interesado_id||Number(c.student_count))return;
  comparison=null;selected=[];
  $('crmMergeComparison').innerHTML=`<div class="border rounded p-3"><h6>Vincular contacto #${id} al CRM</h6><p>Se conservarán sus datos e historial.</p><label for="crmMergeAdvisor" class="form-label">Asesor</label><select id="crmMergeAdvisor" class="form-select mb-2"></select><button type="button" id="crmMergeLinkConfirm" class="btn btn-primary">Confirmar vinculación</button></div>`;
  $('crmMergeAdvisor').append($('crmMergeAdvisorOptions').content.cloneNode(true));
  $('crmMergeLinkConfirm').addEventListener('click',async()=>{
   const advisor=$('crmMergeAdvisor').value;if(!advisor){status('Selecciona un asesor.',true);return;}
   if(!confirm('¿Vincular el contacto #'+id+' al CRM sin reemplazar sus datos?'))return;
   busy=true;const btn=$('crmMergeLinkConfirm');btn.disabled=true;$('crmMergeSearch').disabled=true;
   try{const body=new URLSearchParams({_token:$('crmMergeCsrf').value,contacto_id:id,origen:advisor,correo_personal:searchQuery.get('correo'),celular:searchQuery.get('celular'),identificacion:searchQuery.get('identificacion')});
    const response=await fetch(base+'crm/prospectos/vincular-contacto',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded',Accept:'application/json'},body});const data=await response.json();if(!response.ok||!data.success)throw Error(data.error||data.message||'No se pudo vincular');location.href=openUrl(id);
   }catch(e){status(e.message,true);}finally{busy=false;btn.disabled=false;$('crmMergeSearch').disabled=false;}
  });return;
 }
 if(!event.target.closest('#crmMergeCompareBtn'))return;
 const ids=[...$('crmMergeMatches').querySelectorAll('[data-merge-contact]:checked')].map(e=>Number(e.dataset.mergeContact));
 if(ids.length!==2){status('Selecciona exactamente dos prospectos.',true);return;}
 selected=ids;comparison=null;$('crmMergeComparison').replaceChildren();busy=true;$('crmMergeSearch').disabled=true;
 try{
  const response=await fetch(base+'crm/prospectos/comparar?'+new URLSearchParams({principal:ids[0],secundario:ids[1]}),{headers:{Accept:'application/json'}});
  const data=await response.json();if(!response.ok||!data.success)throw Error(data.error||'Error');comparison=data.data;
  const p=comparison.principal,s=comparison.secundario;
  if(p.tiene_expediente||s.tiene_expediente)throw Error('No se permite combinar expedientes estudiantiles.');
  const fields=['nombre','apellido','cedula','email'];
  $('crmMergeComparison').innerHTML='<h6>Comparación: principal #'+ids[0]+' / secundario #'+ids[1]+'</h6><p class="text-muted">La primera ficha se conserva; la segunda quedará archivada. Selecciona los valores:</p><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Campo</th><th>Principal</th><th>Secundario</th><th>Conservar</th></tr></thead><tbody>'+fields.map(f=>`<tr><th>${f}</th><td>${escape(p[f])}</td><td>${escape(s[f])}</td><td><select class="form-select form-select-sm" data-merge-field="${f}"><option value="principal">Principal</option><option value="secundario">Secundario</option></select></td></tr>`).join('')+'</tbody></table></div><p>Teléfonos principal: '+escape((p.telefonos||[]).join(', '))+' | secundario: '+escape((s.telefonos||[]).join(', '))+'</p><button id="crmMergeConfirm" class="btn btn-danger" type="button">Confirmar combinación</button>';
  status('Compara los datos antes de confirmar.');
 }catch(e){comparison=null;status(e.message,true);}finally{busy=false;$('crmMergeSearch').disabled=false;}
});
$('crmMergeComparison').addEventListener('click',async event=>{
 if(busy||!event.target.closest('#crmMergeConfirm')||!comparison)return;
 const choices={};$('crmMergeComparison').querySelectorAll('[data-merge-field]').forEach(el=>choices[el.dataset.mergeField]=el.value);
 if(!confirm('¿Combinar #'+selected[1]+' dentro de #'+selected[0]+'? El secundario se archivará y no existe deshacer automático. Solo confirma si son la misma persona.'))return;
 const btn=$('crmMergeConfirm');btn.disabled=true;busy=true;$('crmMergeSearch').disabled=true;
 try{
  const body=new URLSearchParams({_token:$('crmMergeCsrf').value,principal:selected[0],secundario:selected[1],choices:JSON.stringify(choices)});
  const response=await fetch(base+'crm/prospectos/combinar',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded',Accept:'application/json'},body});
  const data=await response.json();if(!response.ok||!data.success)throw Error(data.error||data.message||'No se pudo combinar');
  location.href=openUrl(selected[0]);
 }catch(e){status(e.message,true);btn.disabled=false;}finally{busy=false;$('crmMergeSearch').disabled=false;}
});
})();
