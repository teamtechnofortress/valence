(function(){
  var sb=document.getElementById('sidebar');
  document.querySelectorAll('[data-toggle-sidebar]').forEach(function(b){b.addEventListener('click',function(){
    if(window.innerWidth<=900){sb.classList.toggle('open')}else{sb.classList.toggle('collapsed')}
  })});
  // On a phone the menu slides over the page: tapping anywhere outside it (or pressing Esc) puts it away again,
  // without also pressing whatever was underneath.
  document.addEventListener('click',function(e){
    if(!sb||window.innerWidth>900||!sb.classList.contains('open'))return;
    if(sb.contains(e.target)||e.target.closest('[data-toggle-sidebar]'))return;
    e.preventDefault();e.stopPropagation();sb.classList.remove('open');
  },true);
  document.addEventListener('keydown',function(e){if(e.key==='Escape'&&sb)sb.classList.remove('open')});
  document.querySelectorAll('.dropdown>button').forEach(function(b){b.addEventListener('click',function(e){e.stopPropagation();b.parentNode.classList.toggle('open')})});
  document.addEventListener('click',function(){document.querySelectorAll('.dropdown.open').forEach(function(d){d.classList.remove('open')})});
  // Select-all for permission grids
  document.querySelectorAll('[data-select-all]').forEach(function(box){box.addEventListener('change',function(){
    var scope=document.querySelector(box.getAttribute('data-select-all'));
    scope.querySelectorAll('input[type=checkbox]:not(:disabled)').forEach(function(c){c.checked=box.checked})
  })});
  document.querySelectorAll('[data-group-all]').forEach(function(box){box.addEventListener('change',function(){
    box.closest('.perm-group').querySelectorAll('input[name="permissions[]"]:not(:disabled)').forEach(function(c){c.checked=box.checked})
  })});
  // Command palette (Ctrl+K)
  var bg=document.getElementById('palette'); if(!bg) return;
  var input=bg.querySelector('input'), list=bg.querySelector('ul'), items=window.PALETTE_ITEMS||[], sel=0;
  function render(){var q=input.value.toLowerCase();var shown=items.filter(function(i){return i.label.toLowerCase().indexOf(q)>-1});
    list.innerHTML='';shown.forEach(function(i,n){var li=document.createElement('li');var a=document.createElement('a');a.href=i.url;a.className=n===sel?'sel':'';
      a.innerHTML='<span></span><span class="muted small"></span>';a.children[0].textContent=i.label;a.children[1].textContent=i.group;li.appendChild(a);list.appendChild(li)});
    return shown}
  function open(){bg.classList.add('open');input.value='';sel=0;render();input.focus()}
  function close(){bg.classList.remove('open')}
  document.querySelectorAll('[data-open-palette]').forEach(function(b){b.addEventListener('click',open)});
  document.addEventListener('keydown',function(e){
    if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();open()}
    else if(e.key==='Escape'){close()}
    else if(bg.classList.contains('open')&&(e.key==='ArrowDown'||e.key==='ArrowUp')){e.preventDefault();var s=render();sel=(sel+(e.key==='ArrowDown'?1:-1)+s.length)%s.length;render()}
    else if(bg.classList.contains('open')&&e.key==='Enter'){var s2=render();if(s2[sel]){location.href=s2[sel].url}}
  });
  input.addEventListener('input',function(){sel=0;render()});
  bg.addEventListener('click',function(e){if(e.target===bg)close()});
})();

/* Mark as Paid: shows where the money typed in will go. The server does the real sums. */
(function(){
  var form=document.querySelector('[data-pay]');if(!form)return;
  var total=Number(form.getAttribute('data-pay')),amount=form.querySelector('[name=amount]');
  function naira(kobo){return '₦'+(kobo/100).toLocaleString('en-NG',{minimumFractionDigits:2,maximumFractionDigits:2})}
  function show(){
    var got=Math.round(Number(amount.value.replace(/,/g,''))*100)||0;
    var set=function(name,v){form.querySelector('[data-pay-'+name+']').textContent=naira(v)};
    set('invoice',Math.min(got,total));set('owed',Math.max(0,total-got));set('extra',Math.max(0,got-total));set('received',got);
  }
  form.querySelectorAll('[name=type]').forEach(function(r){r.addEventListener('change',function(){
    if(r.value==='part'){amount.value='';amount.focus()}else{amount.value=(total/100).toFixed(2)}
    show();
  })});
  amount.addEventListener('input',show);show();
})();

/* Product form: typing a cost fills the selling price with it (the price can still be changed by hand). */
document.addEventListener('input',function(e){
  var cost=e.target,name=cost&&cost.name;
  if(!name||!/cost\]?$/.test(name)||!cost.closest('#product-form,form[action*="products"]'))return;
  var field=cost.form.querySelector('[name="'+name.replace(/cost(\]?)$/,'selling_price$1')+'"]');
  if(field)field.value=cost.value;
});
