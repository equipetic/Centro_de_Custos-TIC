(() => {
'use strict';
const cfg=JSON.parse(document.getElementById('departureData').textContent);
const form=document.getElementById('departureForm'), items=document.getElementById('departureItems');
const $=id=>document.getElementById(id), q=(el,selector)=>el.querySelector(selector);
const rows=()=>Array.from(items.querySelectorAll('.departure-item'));
const state=new WeakMap();
const fmt=n=>Number(n).toLocaleString('pt-BR',{style:'currency',currency:'BRL'});
const day=d=>d&&/^\d{4}-\d{2}-\d{2}/.test(d)?d.slice(0,10).split('-').reverse().join('/'):'—';
const normalize=v=>String(v??'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('pt-BR').trim();
function el(tag,cls,content){const n=document.createElement(tag);if(cls)n.className=cls;if(content!==undefined)n.textContent=content;return n;}
function message(node,msg){node.hidden=!msg;node.textContent=msg||'';}
function products(row,chosen=''){
    const select=q(row,'.product-select'), term=normalize(q(row,'.product-search').value);
    const p=cfg.produtos.filter(p=>String(p.id)===String(chosen)||!term||normalize([p.nome,p.codigo,p.barras].join(' ')).includes(term));
    select.replaceChildren(new Option('Selecione um produto',''));
    p.forEach(p=>select.add(new Option(p.codigo+' · '+p.nome,p.id)));
    select.value=chosen;
}
function transfer(){
    const on=$('transfer').value==='1';$('destBox').hidden=!on;$('dest').disabled=!on;$('dest').required=on;
    if(!on)$('dest').value='';
    $('transferHint').textContent=on?'Transferências geram lotes equivalentes no destino, sem contabilizar consumo.':'Entrega: o custo será registrado na empresa de origem.';
    $('totalLabel').textContent=on?'Valor transferido (sem frete)':'Custo estimado (sem frete)';
}
function renumber(){rows().forEach((r,i)=>{q(r,'[data-role="line"]').textContent='Produto '+(i+1);q(r,'.remove-item').disabled=rows().length===1;});$('addItem').disabled=rows().length>=cfg.maxItens;}
function add(){
    if(rows().length>=cfg.maxItens)return;
    const r=$('departureTemplate').content.firstElementChild.cloneNode(true);items.append(r);state.set(r,{version:0,data:null});
    products(r);
    q(r,'.product-search').addEventListener('input',e=>products(r,q(r,'.product-select').value));
    q(r,'.product-search').addEventListener('keydown',e=>{
        if(e.key!=='Enter')return;e.preventDefault();const t=normalize(e.target.value);
        const hit=cfg.produtos.filter(p=>t&&(normalize(p.codigo)===t||normalize(p.barras)===t));
        if(hit.length===1){products(r,String(hit[0].id));load(r);}
    });
    q(r,'.product-select').addEventListener('change',()=>load(r));
    q(r,'.refresh-lots').addEventListener('click',()=>load(r));
    q(r,'.qty').addEventListener('input',()=>update(r));
    q(r,'.mode').addEventListener('change',()=>{renderLots(r);update(r);});
    q(r,'.remove-item').addEventListener('click',()=>{r.remove();renumber();summary();});
    renumber();summary();
}
async function api(url,body){
    const res=await fetch(url,{method:'POST',body,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});
    let json;try{json=await res.json();}catch(e){throw Error('Sessão expirada ou resposta indisponível. Atualize a página se necessário.');}
    if(!res.ok||!json.ok)throw Error(json.error||'Não foi possível concluir a consulta.');
    return json;
}
async function load(r){
    const s=state.get(r), version=++s.version, prod=q(r,'.product-select').value, origin=$('origin').value, qty=q(r,'.qty'), mode=q(r,'.mode');
    s.data=null;qty.disabled=true;mode.disabled=true;q(r,'.lots-box').hidden=true;q(r,'.lots').replaceChildren();q(r,'.amount').textContent='—';
    q(r,'.available').textContent=prod&&origin?'Consultando saldo…':'Selecione empresa e produto.';message(q(r,'.lot-error'),'');summary();
    if(!prod||!origin)return;
    const body=new FormData();body.set('csrf_token',form.elements.csrf_token.value);body.set('empresa',origin);body.set('produto',prod);
    try{
        const data=await api('ajax/saida_lotes.php',body);
        if(s.version!==version||!r.isConnected)return;
        s.data=data;qty.disabled=false;qty.max=data.saldo;if(!qty.value)qty.value='1';
        mode.disabled=false;mode.options[0].disabled=data.manual;mode.value=data.manual?'manual':'peps';
        q(r,'.available').textContent='Disponível: '+data.saldo+' un.';
        q(r,'.mode-hint').textContent=data.manual?'Seleção manual obrigatória.':'Lotes mais antigos primeiro.';
        renderLots(r);update(r);
    }catch(e){if(s.version!==version||!r.isConnected)return;q(r,'.available').textContent='Saldo indisponível.';message(q(r,'.lot-error'),e.message);summary();}
}
function renderLots(r){
    const s=state.get(r);if(!s.data)return;
    const manual=q(r,'.mode').value==='manual', body=q(r,'.lots');body.replaceChildren();
    s.data.lotes.forEach(l=>{
        const tr=el('tr');tr.dataset.lot=l.id;
        [('#'+l.id),day(l.data),String(l.saldo),l.preco===null?'Sem preço válido':fmt(l.preco/100)].forEach(x=>tr.append(el('td','',x)));
        const td=el('td'), qty=el('input','form-control lot-qty');qty.type='number';qty.min='0';qty.max=l.saldo;qty.step='1';qty.value='0';qty.setAttribute('aria-label','Quantidade a retirar do lote '+l.id);qty.readOnly=!manual||Object.keys(l.series).length===l.saldo;
        td.append(qty);tr.append(td);body.append(tr);
        qty.addEventListener('input',()=>update(r));
        const deviceIds=Object.keys(l.series);
        if(deviceIds.length&&manual){
            const tr2=el('tr'),td2=el('td');td2.colSpan=5;
            td2.append(el('p','cat-muted','IMEI / série — marque os aparelhos que serão retirados.'));
            const box=el('div','departure-series');box.dataset.lot=l.id;
            deviceIds.forEach(id=>{
                const lab=el('label'),ck=el('input');ck.type='checkbox';ck.value=id;lab.append(ck,document.createTextNode(l.series[id]));box.append(lab);
                ck.addEventListener('change',()=>{const n=box.querySelectorAll('input:checked').length;if(qty.readOnly||Number(qty.value)<n)qty.value=n;update(r);});
            });td2.append(box);tr2.append(td2);body.append(tr2);
        }
    });q(r,'.lots-box').hidden=false;
}
function calculate(r){
    const s=state.get(r),qty=Number(q(r,'.qty').value),mode=q(r,'.mode').value, data=s.data;
    if(!data||!Number.isInteger(qty)||qty<1||qty>data.saldo)return {valid:false,cents:0,error:'Informe uma quantidade disponível para o produto.'};
    let remaining=qty,count=0,cents=0,lotSelection={},series={},error='';
    for(const lot of data.lotes){
        const input=q(r,'tr[data-lot="'+lot.id+'"] .lot-qty');
        const box=q(r,'.departure-series[data-lot="'+lot.id+'"]');
        const marked=box?Array.from(box.querySelectorAll('input:checked'),x=>x.value):[];
        let n=mode==='peps'?Math.min(remaining,lot.saldo):Number(input.value||0);
        if(mode==='peps'){input.value=n;remaining-=n;}
        if(!Number.isInteger(n)||n<0||n>lot.saldo){error='Quantidade inválida no lote #'+lot.id+'.';continue;}
        if(marked.length>n||lot.saldo-n<Object.keys(lot.series).length-marked.length)error='Confira os aparelhos do lote #'+lot.id+'.';
        if(n){if(lot.preco===null)error='Lote #'+lot.id+' sem preço válido.'; else cents+=n*lot.preco;count+=n;if(mode==='manual')lotSelection[lot.id]=n;}
        if(marked.length)series[lot.id]=marked;
    }
    if(count!==qty)error='A soma dos lotes precisa ser igual à quantidade.';
    if(!Number.isSafeInteger(cents)||cents>9999999999)error='Valor acima do limite.';
    return {valid:!error,cents,error,qty,modo:mode,lotes:lotSelection,aparelhos:series};
}
function update(r){
    if(!state.get(r).data)return;
    const a=calculate(r);q(r,'.amount').textContent=a.valid?fmt(a.cents/100):'—';
    message(q(r,'.lot-error'),a.error||'');summary();
}
function summary(){
    let units=0,cents=0,valid=true,n=0;
    for(const r of rows()){if(q(r,'.product-select').value)n++;const a=calculate(r);if(a.valid){units+=a.qty;cents+=a.cents;}else valid=false;}
    $('productCount').textContent=n;$('unitCount').textContent=units;$('totalValue').textContent=valid&&rows().length&&cents<=9999999999?fmt(cents/100):'—';
}
function payload(){
    if(!form.reportValidity())throw Error('Preencha os campos obrigatórios.');
    if($('transfer').value==='1'&&$('origin').value===$('dest').value)throw Error('Escolha uma empresa de destino diferente da origem.');
    const ids=new Set(), selected=[];
    for(const r of rows()){
        const id=q(r,'.product-select').value,a=calculate(r);
        if(!id||!state.get(r).data||!a.valid)throw Error(a.error||'Consulte e confira os lotes de cada produto.');
        if(ids.has(id))throw Error('Produto repetido. Informe toda a quantidade em uma única linha.');
        ids.add(id);selected.push({id_produto:id,quantidade:a.qty,modo:a.modo,snapshot:state.get(r).data.snapshot,lotes:a.lotes,aparelhos:a.aparelhos});
    }
    const p=new FormData(form);p.set('itens_json',JSON.stringify(selected));return p;
}
let reviewed=null,signature='',busy=false;
function detail(container,label,value,full=false){const d=el('div',full?'full':'');d.append(el('strong','',label+': '),document.createTextNode(value??'—'));container.append(d);}
function showReview(data){
    const review=data.review,h=review.header,n=review.names, header=$('reviewHeader');header.replaceChildren();
    $('reviewContext').textContent='Chamado '+h.ticket+' · '+day(h.data);
    detail(header,'Origem',n.origem);detail(header,'Destino',n.destino||'Entrega / consumo sem transferência');
    detail(header,'Setor',n.setor);detail(header,'Tipo de custo',h.tipo==='MANUTENCAO'?'Manutenção':'Investimento');
    detail(header,'Recebido por',h.responsavel);detail(header,'Entregue por',h.entregue_por);
    detail(header,'Local',n.cidade+' / '+n.estado);detail(header,'Observações',h.observacao||'—',true);
    const lines=$('reviewLines');lines.replaceChildren();
    review.lines.forEach(l=>{const d=el('div','entry-review-line');d.append(el('strong','',l.codigo+' · '+l.nome),
        el('div','entry-review-detail','Lote #'+l.lote+' · '+l.quantidade+' un. × '+fmt(l.valor_unitario)+' = '+fmt(l.subtotal)+' · '+(l.modo==='peps'?'PEPS':'Manual')));
        const series=Object.values(l.series);if(series.length)d.append(el('div','departure-serials','IMEI / série: '+series.join(', ')));lines.append(d);});
    $('reviewTotal').textContent=review.unidades+' unidades · '+(h.destino?'Valor transferido: ':'Custo estimado: ')+fmt(review.total)+(h.destino?' (não é consumo)':'');
    $('dupWarning').hidden=!review.duplicates.length;$('dupConfirm').checked=false;
    $('dupText').textContent=review.duplicates.length?'Possível duplicidade: já existem saídas de produtos deste chamado na mesma empresa. Registros recentes: '+review.duplicates.slice(0,8).map(d=>'#'+d.id_saida).join(', ')+'.':'';
    $('reviewConfirm').checked=false;message($('reviewError'),'');$('confirm').disabled=true;
    $('departureDialog').showModal();
}
async function review(){
    if(busy||!cfg.ready)return;
    message($('departureError'),'');$('review').disabled=true;busy=true;
    try{reviewed=payload();reviewed.set('action','review');const result=await api(form.action,reviewed);signature=result.review.signature;showReview(result);}
    catch(e){message($('departureError'),e.message);$('departureError').scrollIntoView({block:'nearest'});}
    finally{busy=false;$('review').disabled=!cfg.ready;}
}
function confirmEnabled(){$('confirm').disabled=busy||!$('reviewConfirm').checked||(!$('dupWarning').hidden&&!$('dupConfirm').checked);}
async function confirm(){
    if(busy||$('confirm').disabled||!reviewed)return;
    busy=true;confirmEnabled();for(const x of document.querySelectorAll('.close-review'))x.disabled=true;message($('reviewError'),'');
    try{
        reviewed.set('action','confirm');reviewed.set('review_signature',signature);reviewed.set('confirmado','1');reviewed.set('confirmar_duplicidade',$('dupConfirm').checked?'1':'0');
        const result=await api(form.action,reviewed);window.location.assign('product_departure_receipt.php?id='+encodeURIComponent(result.id));
    }catch(e){message($('reviewError'),e.message+' Se os lotes mudaram, volte, atualize-os e confira novamente.');$('reviewConfirm').checked=false;}
    finally{busy=false;for(const x of document.querySelectorAll('.close-review'))x.disabled=false;confirmEnabled();}
}
form.addEventListener('submit',e=>{e.preventDefault();review();});
$('origin').addEventListener('change',()=>rows().forEach(load));
$('transfer').addEventListener('change',transfer);
$('addItem').addEventListener('click',add);$('review').addEventListener('click',review);
$('confirm').addEventListener('click',confirm);$('reviewConfirm').addEventListener('change',confirmEnabled);$('dupConfirm').addEventListener('change',confirmEnabled);
document.querySelectorAll('.close-review').forEach(b=>b.addEventListener('click',()=>{if(!busy)$('departureDialog').close();}));
$('departureDialog').addEventListener('cancel',e=>{if(busy)e.preventDefault();});
transfer();add();
})();
