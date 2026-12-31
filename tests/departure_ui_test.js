// Teste das funções de cálculo que o navegador usa; não grava nem acessa o banco.
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const s=fs.readFileSync(path.join(__dirname,'../assets/saida.js'),'utf8');
const calc=s.slice(s.indexOf('function calculate(r)'),s.indexOf('function update(r)'));
const norm=s.match(/const normalize=.*;/)[0];
const state=new WeakMap(),q=(r,sel)=>r.fields[sel]||null;
const ctx=vm.createContext({state,q,Number,Math,Object,Array,String});
vm.runInContext(norm+'\n'+calc+'\nthis.calc=calculate;this.normalize=normalize;',ctx);
const r={fields:{'.qty':{value:'2'},'.mode':{value:'peps'},'tr[data-lot="1"] .lot-qty':{value:'0'},'tr[data-lot="2"] .lot-qty':{value:'0'}}};
state.set(r,{data:{saldo:4,lotes:[{id:1,saldo:1,preco:3000,series:{}},{id:2,saldo:3,preco:5000,series:{}}]}});
let a=ctx.calc(r);assert.equal(a.valid,true);assert.equal(a.cents,8000);assert.equal(r.fields['tr[data-lot="1"] .lot-qty'].value,1);assert.equal(r.fields['tr[data-lot="2"] .lot-qty'].value,1);
r.fields['.qty'].value='5';assert.equal(ctx.calc(r).valid,false);
r.fields['.qty'].value='1';r.fields['.mode'].value='manual';r.fields['tr[data-lot="1"] .lot-qty'].value='1';r.fields['tr[data-lot="2"] .lot-qty'].value='0';
state.set(r,{data:{saldo:4,lotes:[{id:1,saldo:1,preco:3000,series:{'7':'IMEI'}},{id:2,saldo:3,preco:5000,series:{}}]}});
assert.equal(ctx.calc(r).valid,false);r.fields['.departure-series[data-lot="1"]']={querySelectorAll:()=>[{value:'7'}]};a=ctx.calc(r);assert.equal(a.valid,true);assert.equal(a.cents,3000);assert.equal(a.aparelhos[1][0],'7');
assert.equal(ctx.normalize('  SÉRIE  '),'serie');
console.log('PEPS, saldo insuficiente, seleção manual/IMEI e normalização: OK.');
