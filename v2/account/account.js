const API="/api";
const $=id=>document.getElementById(id);
async function api(path,method="GET",data){
 const response=await fetch(API+path,{method,credentials:"include",headers:{"Content-Type":"application/json"},...(data?{body:JSON.stringify(data)}:{})});
 const result=await response.json().catch(()=>({ok:false,error:"invalid_response"}));
 if(!response.ok||!result.ok)throw new Error(result.message||result.error||"Request failed");
 return result;
}
function status(id,message){const node=$(id);if(node)node.textContent=message;}
function formData(form){const data=Object.fromEntries(new FormData(form).entries());for(const key of ["marketing_consent","is_default"])data[key]=form.elements[key]?.checked===true;return data;}
function showDashboard(visible){$("authPanel").classList.toggle("account-hidden",visible);$("dashboard").classList.toggle("account-hidden",!visible);}
async function loadAccount(){
 const me=await api("/auth/me");showDashboard(true);$("welcome").textContent="Welcome, "+me.customer.first_name;$("accountEmail").textContent=me.customer.email;
 const profile=await api("/account/profile");for(const key of ["first_name","last_name","phone"])$("profileForm").elements[key].value=profile.customer[key]||"";
 const addresses=await api("/account/addresses");$("addresses").innerHTML=addresses.addresses.length?addresses.addresses.map(a=>'<article><strong>'+escapeText(a.recipient_name)+'</strong> '+(a.is_default?'(Default)':'')+'<p>'+[a.address_line1,a.address_line2,a.suburb,a.city,a.province,a.postal_code].filter(Boolean).map(escapeText).join(", ")+'</p><button data-delete-address="'+a.id+'" class="button button-outline">Delete</button></article>').join(""):"No saved addresses yet.";
 const orderData=await api("/account/orders");$("orders").innerHTML=orderData.orders.map(o=>"<article><strong>"+escapeText(o.order_number)+"</strong> · "+escapeText(o.status)+" · R"+(Number(o.total_cents)/100).toFixed(2)+"<p>"+o.items.map(i=>escapeText(i.product_name)+" × "+i.quantity).join(", ")+"</p></article>").join("")||"No orders yet.";
 const rewards=await api("/account/rewards");$("rewardBalance").textContent="Balance: R"+(Number(rewards.balance_cents)/100).toFixed(2);$("rewardHistory").textContent=rewards.history.map(h=>h.entry_type+" R"+(Math.abs(Number(h.amount_cents))/100).toFixed(2)).join(" · ")||"No rewards earned yet.";
 try{const partner=await api("/account/referrals");$("referralInfo").textContent="Status: "+partner.partner.status+" · Code: "+partner.partner.referral_code+" · Commission: R"+(Number(partner.stats.commission_cents)/100).toFixed(2);$("applyReferral").hidden=true;}catch(e){$("referralInfo").textContent="No partner application yet.";}
 try{const reseller=await api("/account/reseller");$("resellerStatus").textContent="Wholesale application: "+reseller.reseller.status+"."; $("resellerForm").classList.add("account-hidden");}catch(e){$("resellerStatus").textContent="No wholesale application yet.";}
}
function escapeText(value){return String(value??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));}
$("resendForm").addEventListener("submit",async e=>{e.preventDefault();try{const result=await api("/auth/resend-verification","POST",formData(e.currentTarget));status("authStatus",result.message);}catch(err){status("authStatus",err.message);}});
$("passwordForm").addEventListener("submit",async e=>{e.preventDefault();try{const result=await api("/account/password","POST",formData(e.currentTarget));status("passwordStatus",result.message);e.currentTarget.reset();}catch(err){status("passwordStatus",err.message);}});
$("loginForm").addEventListener("submit",async e=>{e.preventDefault();status("authStatus","Signing in…");try{await api("/auth/login","POST",formData(e.currentTarget));await loadAccount();status("authStatus","");}catch(err){status("authStatus",err.message);}});
$("registerForm").addEventListener("submit",async e=>{e.preventDefault();status("authStatus","Creating your account…");try{const data=formData(e.currentTarget);await api("/auth/register","POST",data);status("authStatus","Account created. Check your email and verify your address before signing in.");e.currentTarget.reset();}catch(err){status("authStatus",err.message);}});
$("profileForm").addEventListener("submit",async e=>{e.preventDefault();try{await api("/account/profile","PATCH",formData(e.currentTarget));status("profileStatus","Profile saved.");}catch(err){status("profileStatus",err.message);}});
$("addressForm").addEventListener("submit",async e=>{e.preventDefault();try{await api("/account/addresses","POST",formData(e.currentTarget));e.currentTarget.reset();status("addressStatus","Address saved.");await loadAccount();}catch(err){status("addressStatus",err.message);}});
$("addresses").addEventListener("click",async e=>{const button=e.target.closest("[data-delete-address]");if(!button)return;try{await api("/account/addresses?id="+encodeURIComponent(button.dataset.deleteAddress),"DELETE");await loadAccount();}catch(err){status("pageStatus",err.message);}});
$("applyReferral").addEventListener("click",async()=>{try{const result=await api("/account/referrals","POST",{});$("referralInfo").textContent="Application: "+result.partner.status+" · Code: "+result.partner.referral_code;$("applyReferral").hidden=true;}catch(err){status("referralStatus",err.message);}});
$("resellerForm").addEventListener("submit",async e=>{e.preventDefault();try{const result=await api("/account/reseller","POST",formData(e.currentTarget));status("resellerStatus","Application submitted: "+result.reseller.status);e.currentTarget.classList.add("account-hidden");}catch(err){status("resellerStatus",err.message);}});
$("logoutButton").addEventListener("click",async()=>{try{await api("/auth/logout","POST",{});}finally{showDashboard(false);}});
loadAccount().catch(()=>showDashboard(false));
