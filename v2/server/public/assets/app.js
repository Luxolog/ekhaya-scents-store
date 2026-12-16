const CART_KEY="ekhaya_store_cart_v1";
function readCart(){try{const rows=JSON.parse(localStorage.getItem(CART_KEY)||"[]");return new Map(rows.filter(x=>x&&Number(x.product_id)>0&&Number(x.qty)>0).map(x=>{const v={product_id:Number(x.product_id),variant_id:x.variant_id?Number(x.variant_id):null,name:String(x.name||"Product"),qty:Math.min(20,Math.floor(Number(x.qty)))};return [v.product_id+":"+(v.variant_id||"simple"),v];}));}catch{return new Map();}}
const cart=readCart();
function saveCart(){try{localStorage.setItem(CART_KEY,JSON.stringify([...cart.values()]));}catch{}}
const money = n => new Intl.NumberFormat("en-ZA",{style:"currency",currency:"ZAR"}).format(Number(n||0));
const esc = value => String(value ?? "").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
let catalogue=[];
let categories=[];
let activeCategory="all";
let searchTerm="";
let sortMode="featured";
const PAGE_SIZE=9;
const cataloguePages={fragrance:1,home:1,supply:1};
function productPrice(p){return p.sale_price!==null&&p.sale_price!==""?Number(p.sale_price):Number(p.regular_price||0)}
function card(p){
 const image=p.image_path?'<img loading="lazy" src="'+esc(p.image_path)+'" alt="'+esc(p.name)+'">':'<div class="mini-bottle">'+esc(p.name)+'</div>';
 const available=p.stock_status==="in_stock";
 return '<article class="product-card"><a class="product-visual" href="product.html?slug='+encodeURIComponent(p.slug)+'">'+image+'</a><div class="product-info"><div><h3><a href="product.html?slug='+encodeURIComponent(p.slug)+'">'+esc(p.name)+'</a></h3><p>'+esc(p.short_description||"")+'</p><a class="add-button" href="product.html?slug='+encodeURIComponent(p.slug)+'">'+(available?'Choose size & quantity →':'View product details →')+'</a></div><strong class="product-price">'+money(productPrice(p))+'</strong></div></article>';
}
function emptyMessage(){return '<p class="catalogue-empty">No products match your selection. Try another category or search.</p>'}
function hasCategory(p,pattern){return p.categories?.some(c=>pattern.test((c.slug||"")+" "+(c.name||"")));}
function sortProducts(rows){
 const copy=[...rows];
 if(sortMode==="name-asc")copy.sort((a,b)=>a.name.localeCompare(b.name));
 if(sortMode==="price-asc")copy.sort((a,b)=>productPrice(a)-productPrice(b));
 if(sortMode==="price-desc")copy.sort((a,b)=>productPrice(b)-productPrice(a));
 return copy;
}
function renderPaginatedGrid(id,rows,key){
 const grid=document.getElementById(id);if(!grid)return;
 let pager=document.getElementById(id+"Pagination");
 if(!pager){pager=document.createElement("nav");pager.id=id+"Pagination";pager.className="catalogue-pagination";pager.setAttribute("aria-label","Product pages");grid.insertAdjacentElement("afterend",pager);}
 const pageCount=Math.max(1,Math.ceil(rows.length/PAGE_SIZE));
 cataloguePages[key]=Math.min(Math.max(1,cataloguePages[key]||1),pageCount);
 const page=cataloguePages[key],start=(page-1)*PAGE_SIZE;
 const visible=sortProducts(rows).slice(start,start+PAGE_SIZE);
 grid.innerHTML=visible.length?visible.map(card).join(""):emptyMessage();
 if(pageCount<=1){pager.innerHTML="";pager.hidden=true;return;}
 pager.hidden=false;
 const pageButtons=Array.from({length:pageCount},(_,i)=>'<button type="button" class="page-number '+(i+1===page?'is-current':'')+'" data-page-grid="'+key+'" data-page="'+(i+1)+'" '+(i+1===page?'aria-current="page"':'')+'>'+ (i+1) +'</button>').join("");
 pager.innerHTML='<button type="button" class="page-step" data-page-grid="'+key+'" data-page="'+Math.max(1,page-1)+'" '+(page===1?'disabled':'')+' aria-label="Previous page">Previous</button><div class="page-numbers">'+pageButtons+'</div><button type="button" class="page-step" data-page-grid="'+key+'" data-page="'+Math.min(pageCount,page+1)+'" '+(page===pageCount?'disabled':'')+' aria-label="Next page">Next</button><span class="page-summary">Page '+page+' of '+pageCount+'</span>';
}
function resetCataloguePages(){cataloguePages.fragrance=1;cataloguePages.home=1;cataloguePages.supply=1;}
function renderProducts(){
 const query=searchTerm.toLocaleLowerCase();
 const searched=catalogue.filter(p=>!query||[p.name,p.sku,p.short_description,...(p.categories||[]).flatMap(c=>[c.name,c.slug])].some(v=>String(v||"").toLocaleLowerCase().includes(query)));
 const supplies=searched.filter(p=>hasCategory(p,/oil|bottle|atomiser|atomizer|packaging|box|base|accessor|starter|kit|suppl/i));
 const fragrance=searched.filter(p=>!supplies.includes(p)&&hasCategory(p,/origin|fragrance|perfume|him|her|men|women/i));
 const home=searched.filter(p=>hasCategory(p,/home|car|diffuser|linen|air-freshener/i));

 const selected=activeCategory==="all"?fragrance:fragrance.filter(p=>p.categories?.some(c=>c.slug===activeCategory));
 const selectedByGender=selected.filter(p=>{const f=document.querySelector(".filter.active")?.dataset.filter||"all";return f==="all"||(f==="him"?hasCategory(p,/him|men/i):hasCategory(p,/her|women/i));});
 renderPaginatedGrid("fragranceGrid",selectedByGender,"fragrance");
 renderPaginatedGrid("homeGrid",home,"home");
 renderPaginatedGrid("supplyGrid",supplies,"supply");
 const categoryWrap=document.getElementById("dynamicCategoryFilters");
 if(categoryWrap){
  const relevant=categories.filter(c=>fragrance.some(p=>p.categories?.some(pc=>pc.slug===c.slug)));
  categoryWrap.innerHTML='<button class="filter '+(activeCategory==="all"?"active":"")+'" data-category="all">All fragrances</button>'+relevant.map(c=>'<button class="filter '+(activeCategory===c.slug?"active":"")+'" data-category="'+esc(c.slug)+'">'+esc(c.name)+'</button>').join("");
 }
}
async function loadCatalogue(){
 const [p,c]=await Promise.all([fetch("api/products?limit=100",{headers:{Accept:"application/json"}}),fetch("api/categories",{headers:{Accept:"application/json"}})]);
 if(!p.ok||!c.ok)throw new Error("Catalogue is temporarily unavailable");
 const pd=await p.json(),cd=await c.json();
 categories=cd.categories||[];
 catalogue=(pd.products||[]).map(x=>({...x,categories:x.categories||[]}));
 renderProducts();
}
function renderCart(){
 const items=[...cart.values()];
 document.getElementById("cartCount").textContent=items.reduce((s,p)=>s+p.qty,0);document.getElementById("checkoutButton").disabled=items.length===0;
 document.getElementById("cartSubtotal").textContent="Prices confirmed at checkout";
 document.getElementById("cartItems").innerHTML=items.length?items.map(p=>'<div class="cart-line"><span>'+esc(p.name)+' × '+p.qty+'</span><span><button data-remove="'+esc(p.product_id+":"+ (p.variant_id||"simple"))+'" aria-label="Remove '+esc(p.name)+'">×</button></span></div>').join(""):'<p class="empty-cart">Your bag is waiting for something special.</p>';
}
document.addEventListener("click",e=>{
 const add=e.target.closest("[data-add]");
 if(add){const p=catalogue.find(x=>String(x.id)===add.dataset.add);if(p){if(p.stock_status!=="in_stock")return;const current=cart.get(String(p.id))||{id:String(p.id),name:p.name,price:productPrice(p),qty:0};current.qty=Math.min(99,current.qty+1);cart.set(String(p.id),current);saveCart();renderCart();openCart();}}
 const remove=e.target.closest("[data-remove]");if(remove){cart.delete(remove.dataset.remove);saveCart();renderCart();}
});
document.addEventListener("click",e=>{const page=e.target.closest("[data-page-grid]");if(page){cataloguePages[page.dataset.pageGrid]=Number(page.dataset.page)||1;renderProducts();const target=page.dataset.pageGrid==="fragrance"?"fragranceGrid":page.dataset.pageGrid==="home"?"homeGrid":"supplyGrid";document.getElementById(target)?.scrollIntoView({behavior:"smooth",block:"start"});return;}const b=e.target.closest("[data-category]");if(b){activeCategory=b.dataset.category;resetCataloguePages();renderProducts();}const gender=e.target.closest("[data-filter]");if(gender){document.querySelectorAll("[data-filter]").forEach(x=>x.classList.remove("active"));gender.classList.add("active");resetCataloguePages();renderProducts();}});
const searchInput=document.getElementById("catalogueSearch");if(searchInput)searchInput.addEventListener("input",()=>{searchTerm=searchInput.value.trim();resetCataloguePages();renderProducts();});
const sortInput=document.getElementById("catalogueSort");if(sortInput)sortInput.addEventListener("change",()=>{sortMode=sortInput.value;resetCataloguePages();renderProducts();});
const drawer=document.getElementById("cartDrawer"),scrim=document.getElementById("scrim");
function openCart(){drawer.classList.add("open");drawer.setAttribute("aria-hidden","false");scrim.classList.add("show");}
function closeCart(){drawer.classList.remove("open");drawer.setAttribute("aria-hidden","true");scrim.classList.remove("show");}
document.getElementById("checkoutButton").disabled=cart.size===0;document.getElementById("checkoutButton").textContent="Continue to checkout";document.getElementById("checkoutButton").addEventListener("click",()=>{if(cart.size)location.href="checkout.html";});document.getElementById("cartTrigger").addEventListener("click",openCart);document.getElementById("cartClose").addEventListener("click",closeCart);scrim.addEventListener("click",closeCart);
document.getElementById("menuToggle").addEventListener("click",()=>{const nav=document.getElementById("mainNav");const open=nav.classList.toggle("open");document.getElementById("menuToggle").setAttribute("aria-expanded",String(open));});
document.querySelectorAll("#mainNav a").forEach(a=>a.addEventListener("click",()=>document.getElementById("mainNav").classList.remove("open")));
document.getElementById("year").textContent=new Date().getFullYear();
renderCart();
loadCatalogue().catch(()=>{document.getElementById("fragranceGrid").innerHTML=emptyMessage();document.getElementById("homeGrid").innerHTML=emptyMessage();document.getElementById("supplyGrid").innerHTML=emptyMessage();});


/* Newsletter modal: consent is recorded only after the API confirms the subscription. */
(()=>{
 const overlay=document.getElementById("newsletterOverlay");
 const form=document.getElementById("newsletterForm");
 if(!overlay||!form)return;
 const key="ekhaya_newsletter_dismissed_until";
 const open=()=>{overlay.classList.add("is-open");overlay.setAttribute("aria-hidden","false");document.body.style.overflow="hidden";};
 const close=()=>{overlay.classList.remove("is-open");overlay.setAttribute("aria-hidden","true");document.body.style.overflow="";try{localStorage.setItem(key,String(Date.now()+7*24*60*60*1000));}catch{}};
 overlay.querySelectorAll("[data-newsletter-close]").forEach(el=>el.addEventListener("click",close));
 document.addEventListener("keydown",e=>{if(e.key==="Escape"&&overlay.classList.contains("is-open"))close();});
 let dismissed=0;try{dismissed=Number(localStorage.getItem(key)||0);}catch{}
 if(Date.now()>dismissed)setTimeout(open,4200);
 form.addEventListener("submit",async e=>{
  e.preventDefault();const button=form.querySelector("button[type=submit]");const message=document.getElementById("newsletterMessage");const email=document.getElementById("newsletterEmail").value.trim();
  button.disabled=true;message.textContent="Submitting…";
  try{
   const csrfResponse=await fetch("api/auth/csrf",{credentials:"same-origin"});const csrfData=await csrfResponse.json();if(!csrfResponse.ok)throw Error("Please try again shortly.");
   const response=await fetch("api/newsletter/subscribe",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-CSRF-Token":csrfData.csrf_token},body:JSON.stringify({email})});
   const result=await response.json();if(!response.ok)throw Error(result.error==="invalid_email"?"Please enter a valid email address.":"We couldn't complete your subscription. Please try again.");
   message.textContent="Thank you — you're on the Ekhaya Scents mailing list.";form.reset();try{localStorage.setItem(key,String(Date.now()+365*24*60*60*1000));}catch{}
   setTimeout(close,2200);
  }catch(err){message.textContent=err.message||"Something went wrong. Please try again.";}
  finally{button.disabled=false;}
 });
})();
