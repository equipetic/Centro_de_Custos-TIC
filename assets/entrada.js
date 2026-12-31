(() => {
'use strict';
const $=id=>document.getElementById(id);
const cfg=JSON.parse($('entryData').textContent);
const form=$('formEntrada'), container=$('itens'), dialog=$('reviewDialog');
const produtos=new Map(cfg.produtos.map(p=>[String(p.id),p]));
const max=BigInt(cfg.maxCentavos);
const money=n=>new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'}).format(Number(n)/100);
const integer=n=>new Intl.NumberFormat('pt-BR').format(n);
let next=0, loading=false, approved=false;
const rows=()=>Array.from(container.querySelectorAll('.entry-item'));
const field=(row,key)=>row.querySelector('[data-field="'+key+'"]');
const role=(row,key)=>row.querySelector('[data-role="'+key+'"]');
const option=(val,text)=>{const o=document.createElement('option');o.value=val;o.textContent=text;return o;};
const el=(tag,text,cls)=>{const x=document.createElement(tag);if(text!==undefined)x.textContent=text;if(cls)x.className=cls;return x;};
const normalize=s=>String(s??'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().trim();
function cents(v,optional=false){
    v=String(v).trim().replace(/^R\$\s*/, '');
    if(v===''&&optional)return 0n;
    if(/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/.test(v))v=v.replace(/\./g,'').replace(',','.');
    else if(!/^[0-9]+(?:\.[0-9]{1,2})?$/.test(v))return null;
    const [a,b='']=v.split('.');const n=BigInt(a)*100n+BigInt(b.padEnd(2,'0'));
    return n<=max?n:null;
}
function realsText(c){return (c/100n).toString()+','+(c%100n).toString().padStart(2,'0');}
function qty(v){return /^[0-9]+$/.test(v)&&Number(v)>0&&Number(v)<=2147483647?Number(v):null;}
function seriesList(v){return v.split(/[\r\n,;]+/).map(x=>x.trim()).filter(Boolean);}
function fillProducts(row,selected){
    const input=row.querySelector('.entry-search'), select=field(row,'id_produto'), term=normalize(input.value);
    const current=String(selected??select.value??'');
    const matches=cfg.produtos.filter(p=>String(p.id)===current||!term||normalize([p.codigo,p.nome,p.marca,p.modelo,p.barras,p.id].join(' ')).includes(term));
    select.replaceChildren(option('',matches.length?'Selecione um produto':'Nenhum produto encontrado'));
    for(const p of matches)select.append(option(String(p.id),p.codigo+' · '+p.nome+(p.barras?' · '+p.barras:'')));
    select.value=produtos.has(current)?current:'';
    if(!select.value&&matches.length===1&&term!==''&&[matches[0].codigo,matches[0].barras].some(x=>normalize(x)===term)) {
        select.value=String(matches[0].id);syncProduct(row,true);
    }
}
function syncProduct(row,clear=false){
    const p=produtos.get(field(row,'id_produto').value),series=field(row,'series'),q=field(row,'quantidade');
    if(clear&&series.value.trim()) {series.value='';q.value='';}
    row.querySelector('.entry-series').hidden=!p?.serie;
    series.disabled=!p?.serie;series.required=!!p?.serie;q.readOnly=!!p?.serie;
    if(p?.serie) {
        const n=seriesList(series.value).length;
        q.value=n?String(n):'';
        role(row,'seriesCount').textContent=n+' informado(s). A quantidade acompanha os IMEIs / séries.';
    }
    calculate();
}
function renumber(){
    rows().forEach((row,i)=>{role(row,'linha').textContent='Item '+(i+1);row.querySelector('.entry-remove').disabled=rows().length===1;});
    $('adicionar').disabled=rows().length>=cfg.maxItens;
}
function addItem(data={}){
    if(rows().length>=cfg.maxItens)return;
    const row=$('itemTemplate').content.firstElementChild.cloneNode(true),index=next++;
    for(const input of row.querySelectorAll('[data-field]')){
        const k=input.dataset.field;input.name='itens['+index+']['+k+']';input.id='item_'+index+'_'+k;
        if(input.tagName!=='SELECT')input.value=data[k]??'';
        const p=input.closest('div');const label=p?.querySelector('label');if(label)label.htmlFor=input.id;
    }
    if(data.xml_nome){const x=row.querySelector('.entry-xml-item');x.hidden=false;x.textContent=data.xml_nome;}
    container.append(row);fillProducts(row,data.id_produto??'');syncProduct(row);
    row.querySelector('.entry-search').addEventListener('input',()=>{fillProducts(row);calculate();});
    field(row,'id_produto').addEventListener('change',()=>syncProduct(row,true));
    field(row,'series').addEventListener('input',()=>syncProduct(row));
    row.querySelector('.entry-remove').addEventListener('click',()=>{if(rows().length>1){row.remove();renumber();calculate();}});
    renumber();calculate();
}
function allocate(f,subs){
    const total=subs.reduce((a,b)=>a+b,0n);
    if(total<=0n)return subs.map(()=>0n);
    const vals=subs.map((s,i)=>({i,q:f*s/total,r:f*s%total}));
    const rest=f-vals.reduce((a,b)=>a+b.q,0n);
    const order=[...vals].sort((a,b)=>a.r===b.r?a.i-b.i:a.r>b.r?-1:1);
    for(let i=0;i<Number(rest);i++)order[i].q++;
    return vals.map(v=>v.q);
}
function calculate(){
    const list=rows(),subs=[];let units=0,valid=true;
    for(const row of list){
        const q=qty(field(row,'quantidade').value),p=cents(field(row,'valor_unitario').value);
        if(!q||p===null||p<=0n)valid=false;
        const sub=q&&p!==null?BigInt(q)*p:0n;
        subs.push(sub);units+=q??0;role(row,'subtotal').textContent=sub<=max?money(sub):'Acima do limite';
    }
    const f=cents($('frete').value,true),subtotal=subs.reduce((a,b)=>a+b,0n);
    if(f===null||subtotal+(f??0n)>max||!valid){
        for(const row of list)role(row,'frete').textContent='Frete: —';
    }else{
        const a=allocate(f,subs);
        list.forEach((r,i)=>role(r,'frete').textContent='Frete: '+money(a[i]));
    }
    $('totalItens').textContent=integer(list.length);
    $('totalUnidades').textContent=integer(units);
    $('subtotalGeral').textContent=subtotal<=max?money(subtotal):'Acima do limite';
    $('totalGeral').textContent=f!==null&&subtotal+f<=max?money(subtotal+f):'Valor inválido';
}
function error(msg){$('entryError').textContent=msg;$('entryError').hidden=!msg;if(msg)$('entryError').scrollIntoView({block:'center',behavior:'smooth'});}
function syncConfirm(){
    $('confirmarEntrada').disabled=(!$('confirmarPreco').disabled&&!$('confirmarPreco').checked)||(!$('confirmarDuplicidade').disabled&&!$('confirmarDuplicidade').checked);
}
function resetReview(){
    $('reviewSignature').value='';$('confirmado').value='0';approved=false;
    for(const key of ['confirmarPreco','confirmarDuplicidade']){$(key).checked=false;$(key).disabled=true;}
    $('priceWarning').hidden=true;$('duplicateWarning').hidden=true;syncConfirm();
}
function displayReview(data){
    const ctx=[$('empresa').selectedOptions[0]?.textContent,$('fornecedor').selectedOptions[0]?.textContent,$('dataEntrada').value];
    if(data.numero_nf!==null)ctx.push('NF '+data.numero_nf+' / série '+data.serie_nf);else ctx.push('Sem identificação fiscal');
    if($('nf').files.length)ctx.push('Anexo: '+$('nf').files[0].name);
    $('reviewContext').textContent=ctx.join(' · ');
    $('reviewLines').replaceChildren();$('priceMessages').replaceChildren();
    data.linhas.forEach((l,i)=>{
        const x=el('div',undefined,'entry-review-line');x.append(el('strong',(i+1)+'. '+l.codigo+' · '+l.nome));
        x.append(el('div',integer(l.quantidade)+' un. × '+money(l.preco)+'  |  Subtotal: '+money(l.subtotal)+'  |  Frete: '+money(l.frete)+'  |  Total: '+money(l.total),'entry-review-detail'));
        if(l.series.length)x.append(el('p','IMEIs / séries: '+l.series.join(', '),'cat-muted cat-pre'));
        if(l.compras.length){
            const ultima=l.compras[0].valor;
            const variacao=ultima>0?(Number(l.preco)/100/ultima-1)*100:null;
            const comparacao='Compras recentes: '+l.compras.map(c=>money(Math.round(c.valor*100))+(c.data?' em '+c.data:'')).join(' · ');
            x.append(el('p',comparacao+(variacao!==null?' | Variação vs. última: '+(variacao>0?'+':'')+variacao.toLocaleString('pt-BR',{maximumFractionDigits:1})+'%':''),'cat-muted'));
        }else x.append(el('p','Sem histórico de compra com preço válido.','cat-muted'));
        $('reviewLines').append(x);
        if(l.aviso)$('priceMessages').append(el('p','Item '+(i+1)+' — '+l.aviso));
    });
    $('reviewTotal').textContent='Subtotal: '+money(data.subtotal)+'   |   Frete: '+money(data.frete)+'\nTotal do recebimento: '+money(data.total);
    $('priceWarning').hidden=$('priceMessages').childElementCount===0;
    $('confirmarPreco').disabled=$('priceWarning').hidden;
    $('duplicateWarning').hidden=!data.duplicidade;
    $('confirmarDuplicidade').disabled=!data.duplicidade;
    $('duplicateMessage').textContent=data.duplicidade??'';
    $('reviewSignature').value=data.signature;
    syncConfirm();dialog.showModal();
}
async function review(){
    if(loading||approved||!cfg.ready)return;
    error('');resetReview();
    if(!form.reportValidity())return;
    for(const row of rows()){
        if(!qty(field(row,'quantidade').value)||!(cents(field(row,'valor_unitario').value)>0n)){error('Preencha quantidade inteira e valor unitário maior que zero em todos os itens.');return;}
    }
    if(cents($('frete').value,true)===null){error('Informe um frete válido.');return;}
    loading=true;$('revisar').disabled=true;
    try{
        const fd=new FormData(form);
        const response=await fetch('ajax/preview_entry.php',{method:'POST',body:fd,credentials:'same-origin',cache:'no-store'});
        const data=await response.json();
        if(!response.ok||data.error)throw new Error(data.error??'Não foi possível conferir a entrada.');
        // Formulário pode ter sido editado durante a consulta: não use uma prévia de dados diferentes.
        const now=new FormData(form);
        const plain=f=>Array.from(f.entries()).map(([k,v])=>[k,v instanceof File?[v.name,v.size,v.name?v.lastModified:0]:v]);
        if(JSON.stringify(plain(fd))!==JSON.stringify(plain(now)))throw new Error('Os dados foram alterados durante a conferência. Revise novamente.');
        displayReview(data);
    }catch(e){error(e instanceof SyntaxError?'O servidor não retornou uma conferência válida. Verifique sua sessão e o limite de upload.':e.message);}
    finally{loading=false;$('revisar').disabled=false;}
}
$('revisar').addEventListener('click',review);
$('adicionar').addEventListener('click',()=>{addItem();rows().at(-1)?.querySelector('.entry-search').focus();});
form.addEventListener('input',e=>{if(!dialog.contains(e.target))calculate();});
form.addEventListener('submit',e=>{if(!approved){e.preventDefault();if(!dialog.open)review();}else{$('confirmarEntrada').disabled=true;$('revisar').disabled=true;}});
$('confirmarPreco').addEventListener('change',syncConfirm);$('confirmarDuplicidade').addEventListener('change',syncConfirm);
dialog.querySelectorAll('.entry-close').forEach(b=>b.addEventListener('click',()=>dialog.close()));
dialog.addEventListener('close',()=>{if(!approved)resetReview();});
$('confirmarEntrada').addEventListener('click',()=>{
    if($('confirmarEntrada').disabled||!$('reviewSignature').value)return;
    if(!form.reportValidity()){dialog.close();return;}
    approved=true;$('confirmado').value='1';form.requestSubmit();
});
// O XML é lido localmente no navegador. Nenhuma importação lança estoque sem conferência.
const first=(node,tag)=>node?.getElementsByTagNameNS('*',tag)[0]??null;
const value=(node,tag)=>first(node,tag)?.textContent?.trim()??'';
function xmlCents(s){
    if(!/^\d+(?:\.\d+)?$/.test(s))return null;
    const [a,b='']=s.split('.');
    const f=b.replace(/0+$/,'');if(f.length>2)return null;
    const n=BigInt(a)*100n+BigInt(f.padEnd(2,'0'));return n<=max?n:null;
}
$('importXml').addEventListener('click',()=>$('xmlFile').click());
$('xmlFile').addEventListener('change',async()=>{
    const file=$('xmlFile').files[0];if(!file)return;
    const status=$('xmlStatus');status.hidden=false;status.classList.remove('alert-danger');
    try{
        if(file.size>2*1024*1024)throw new Error('XML acima de 2 MB.');
        const text=await file.text();
        if(/<!DOCTYPE|<!ENTITY/i.test(text))throw new Error('XML com declarações não permitidas.');
        const doc=new DOMParser().parseFromString(text,'application/xml');
        if(doc.getElementsByTagName('parsererror').length)throw new Error('XML inválido.');
        const notas=doc.getElementsByTagNameNS('*','infNFe');
        if(notas.length!==1)throw new Error('Selecione um XML de uma única NF-e ou NFC-e.');
        const nf=notas[0],ide=first(nf,'ide'),emit=first(nf,'emit'),dest=first(nf,'dest'),tot=first(nf,'ICMSTot');
        const dets=Array.from(nf.getElementsByTagNameNS('*','det'));
        if(!dets.length||dets.length>cfg.maxItens)throw new Error('O XML deve conter de 1 a '+cfg.maxItens+' itens.');
        const n=value(ide,'nNF'),s=value(ide,'serie');
        if(!/^\d+$/.test(n)||!/^\d+$/.test(s))throw new Error('Número ou série da nota ausente.');
        const key=(nf.getAttribute('Id')??'').replace(/^NFe/,'')||value(doc,'chNFe');
        if(key&&!/^\d{44}$/.test(key))throw new Error('Chave de acesso inválida no XML.');
        const f=xmlCents(value(tot,'vFrete')||'0');
        let expected=0n,pendencias=0;
        const itens=dets.map((det,i)=>{
            const prod=first(det,'prod');
            const nome=value(prod,'xProd'),ean=value(prod,'cEAN'),cod=value(prod,'cProd'),un=value(prod,'uCom');
            const q=Number(value(prod,'qCom')),qOk=Number.isInteger(q)&&q>=1&&q<=2147483647;
            const unit=xmlCents(value(prod,'vUnCom')),sub=xmlCents(value(prod,'vProd'));
            const precoOk=qOk&&unit!==null&&unit>0n&&sub!==null&&BigInt(q)*unit===sub;
            if(!qOk||!precoOk)pendencias++;
            if(sub!==null)expected+=sub;
            const match=ean&&ean!=='SEM GTIN'?cfg.produtos.filter(p=>p.barras===ean):[];
            const label='XML item '+(i+1)+': '+nome+(cod?' · ref. fornecedor '+cod:'')+(ean&&ean!=='SEM GTIN'?' · GTIN '+ean:'')+' · unidade comercial '+(un||'não informada')+(!qOk||!precoOk?' · quantidade ou preço exige revisão manual':'');
            return {id_produto:match.length===1?String(match[0].id):'',quantidade:qOk?String(q):'',valor_unitario:precoOk?realsText(unit):'',series:'',xml_nome:label.slice(0,200)};
        });
        if(rows().some(r=>field(r,'id_produto').value||field(r,'quantidade').value||field(r,'valor_unitario').value||field(r,'xml_nome').value)||$('numeroNF').value||$('chaveNFe').value){
            if(!window.confirm('Importar este XML substituirá os itens, número, série, chave e frete já digitados. Continuar?')){status.textContent='Importação cancelada.';return;}
        }
        container.replaceChildren();$('numeroNF').value=n;$('serieNF').value=s;$('chaveNFe').value=key;$('frete').value=f!==null?realsText(f):'';
        itens.forEach(addItem);
        const vnf=xmlCents(value(tot,'vNF'));
        status.textContent='XML NF '+n+' / série '+s+' · emissão: '+(value(ide,'dhEmi')||value(ide,'dEmi')||'não informada')+
          '\nEmitente: '+(value(emit,'xNome')||'—')+' · '+(value(emit,'CNPJ')||value(emit,'CPF')||'—')+
          '\nDestinatário: '+(value(dest,'xNome')||'—')+' · '+(value(dest,'CNPJ')||value(dest,'CPF')||'—')+
          '\n'+itens.length+' item(ns) carregado(s). '+(pendencias?pendencias+' linha(s) exigem conferência de quantidade/preço. ':'')+
          'Confirme empresa, fornecedor, vínculo do produto, unidade comercial e IMEIs. A data de entrada não foi alterada.'+
          '\nTotal informado no XML: '+(vnf!==null?money(vnf):'—')+'; produtos + frete: '+(f!==null?money(expected+f):'—')+'. Descontos, impostos e outros valores não são rateados automaticamente; confira os custos antes de registrar.';
        renumber();calculate();
    }catch(e){status.classList.add('alert-danger');status.textContent=e.message;}finally{$('xmlFile').value='';}
});
if(cfg.itens.length)cfg.itens.forEach(addItem);else addItem();
calculate();
})();
