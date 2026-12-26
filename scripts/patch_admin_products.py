#!/usr/bin/env python3
"""Add the Store page to the web admin: one place for everything the store shows.

The store (website and app) shows banners, digital products (Apple IDs, gift
cards, servers, ...: app/Services/ProductOrderService.php) and apps to
download (app/Services/StoreCatalog.php). See docs/digital-products.md.
This adds to both prebuilt admin bundles:

  * the "Store" menu entry and its /store route (the shared placeholder
    component, like the other injected pages). The earlier "app store" menu
    entry is turned into it, so there is one entry; old /products and
    /app-store addresses lead to the new page;
  * the page, in tabs: products with their stock (create/edit form with a
    field editor and presets, bulk stock import, units), orders waiting to be
    delivered by hand and delivered ones, banners (title, colour, image, and
    where they lead: a product, a category, a web address or a panel page),
    apps to download by platform, and the agent that brings such apps (drawn
    by the music page, patch_admin_music.py).

Everything the API returns goes into the page through textContent or an
escaping helper, never as markup. All other bytes, including local operator
edits, are preserved. A missing or repeated anchor aborts BEFORE writing
either file. Re-running is idempotent; --check verifies without writing.

Usage:
  python scripts/patch_admin_products.py [--check] [bundle ...]
"""

import argparse
import hashlib
import json
import re
import sys
from pathlib import Path

ADMIN = Path(__file__).resolve().parent.parent / "public" / "assets" / "admin"

MENU_ANCHOR = (
    'title: "سفارشات کارت به کارت",\n'
    '                        type: "item",\n'
    '                        href: "/card-orders",\n'
    '                        icon: o.a.createElement("i", {\n'
    '                            className: "nav-main-link-icon si si-credit-card"\n'
    '                        })\n'
    '                    }'
)
ROUTE_ANCHOR = (
    'path: "/card-orders",\n'
    '            exact: !0,\n'
    '            component: n("pi3A").default\n'
    '        }'
)

MENU = (
    '/*__DPR_MENU_START__*/, {title: "فروشگاه", type: "item", href: "/store", '
    'icon: o.a.createElement("i", {className: "nav-main-link-icon si si-bag"})}/*__DPR_MENU_END__*/'
)
ROUTE = (
    '/*__DPR_ROUTE_START__*/, {path: "/store", exact: !0, component: n("pi3A").default}/*__DPR_ROUTE_END__*/'
)
# The earlier app-store page's menu entry. Where a bundle has it, it becomes
# the Store entry (and no second entry is added); otherwise MENU is added.
OLD_MENU = (
    'title: "مدیریت فروشگاه اپ",\n'
    '                        type: "item",\n'
    '                        href: "/app-store",'
)
OLD_MENU_AS_STORE = (
    'title: /*__DPR_STORE_MENU__*/"فروشگاه",\n'
    '                        type: "item",\n'
    '                        href: "/store",'
)

PAGE = r"""/*__DPR_PAGE_START__*/
;(function(){
var injected=false,tab="products",products=[],catalog=null;
function api(){return "/api/v1/"+window.settings.secure_path+"/product/"}
function sapi(){return "/api/v1/"+window.settings.secure_path+"/appstore/"}
function tok(){return localStorage.getItem("authorization")||""}
function esc(v){return String(v==null?"":v).replace(/[&<>"']/g,function(c){return {"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]})}
function money(v){return Number(v||0).toLocaleString("fa-IR")+" تومان"}
function when(t){return t?new Date(t*1000).toLocaleString("fa-IR",{timeZone:"Asia/Tehran"}):"—"}
function get(path){return fetch(api()+path,{headers:{"Authorization":tok()}}).then(function(r){return r.json()})}
function post(path,body){return fetch(api()+path,{method:"POST",headers:{"Authorization":tok(),"Content-Type":"application/json"},body:JSON.stringify(body)}).then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j&&j.message||"خطا");return j})})}
var DELIVERY={stock:"از موجودی (خودکار)",manual:"دستی توسط ادمین",unlimited:"نامحدود (محتوای ثابت)"};
var TYPES={text:"متن",secret:"محرمانه",date:"تاریخ",link:"لینک",note:"یادداشت"};
var PRESETS={
 "اپل آیدی":{category:"apple-id",delivery:"stock",fields:[["email","ایمیل","text"],["password","رمز عبور","secret"],["birthday","تاریخ تولد","date"],["questions","سؤال‌های امنیتی","secret"],["country","کشور","text"]]},
 "گیفت کارت":{category:"gift-card",delivery:"stock",fields:[["code","کد","secret"],["amount","مبلغ","text"],["region","منطقه","text"]]},
 "سرور مجازی":{category:"vps",delivery:"manual",fields:[["ip","آی‌پی","text"],["username","نام کاربری","text"],["password","رمز عبور","secret"],["port","پورت","text"],["os","سیستم‌عامل","text"],["expires","تاریخ انقضا","date"]]},
 "سرور اختصاصی":{category:"dedicated",delivery:"manual",fields:[["ip","آی‌پی","text"],["panel","پنل مدیریت","link"],["username","نام کاربری","text"],["password","رمز عبور","secret"],["expires","تاریخ انقضا","date"]]},
 "فایل / لینک":{category:"file",delivery:"unlimited",fields:[["link","لینک دانلود","link"],["note","توضیح","note"]]}
};
function css(){if(document.getElementById("dpr-style"))return;var s=document.createElement("style");s.id="dpr-style";
s.textContent=".dpr{direction:rtl}.dpr-tabs{display:flex;gap:4px;border-bottom:1px solid #eee;margin-bottom:14px;flex-wrap:wrap}.dpr-tab{padding:10px 14px;cursor:pointer;color:#888;border-bottom:2px solid transparent}.dpr-tab.on{color:#6c5ce7;border-bottom-color:#6c5ce7;font-weight:600}.dpr-card{border:1px solid #eee;border-radius:10px;padding:14px;margin-bottom:10px;background:#fafafa}.dpr-head{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}.dpr-row{display:flex;justify-content:space-between;font-size:13px;color:#555;padding:3px 0;gap:8px}.dpr-chip{display:inline-block;padding:2px 9px;border-radius:12px;font-size:11px;background:#eef;color:#446;margin-left:4px}.dpr-chip.low{background:#fde2e2;color:#a33}.dpr-chip.off{background:#eee;color:#888}.dpr-btn{padding:7px 12px;border:none;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;background:#6c5ce7;color:#fff;margin:2px}.dpr-btn.g{background:#27ae60}.dpr-btn.r{background:#e74c3c}.dpr-btn.l{background:#eee;color:#333}.dpr-modal{position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.55);display:flex;align-items:flex-start;justify-content:center;padding:24px 12px;overflow:auto}.dpr-box{background:#fff;border-radius:12px;max-width:760px;width:100%;padding:18px;direction:rtl}.dpr-box label{display:block;font-size:12px;color:#666;margin:8px 0 3px}.dpr-box input,.dpr-box select,.dpr-box textarea{width:100%;padding:7px 9px;border:1px solid #ddd;border-radius:7px;font-size:13px}.dpr-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}.dpr-f{display:grid;grid-template-columns:1.4fr 1fr 1fr auto;gap:6px;margin-bottom:6px}.dpr-mono{direction:ltr;font-family:monospace;font-size:12px;white-space:pre-wrap;word-break:break-all}.dpr-empty{text-align:center;color:#999;padding:30px}@media(max-width:600px){.dpr-grid,.dpr-f{grid-template-columns:1fr}}";
document.head.appendChild(s)}
function modal(title){var o=document.createElement("div");o.className="dpr-modal";var b=document.createElement("div");b.className="dpr-box";var h=document.createElement("h4");h.textContent=title;b.appendChild(h);o.appendChild(b);o.onclick=function(e){if(e.target===o)o.remove()};document.body.appendChild(o);return {o:o,b:b}}
function note(el,msg,ok){var p=document.createElement("div");p.style.cssText="padding:8px;border-radius:7px;margin:8px 0;font-size:13px;background:"+(ok?"#e7f7ec;color:#1e7b3a":"#fdecea;color:#a33");p.textContent=msg;el.appendChild(p);setTimeout(function(){p.remove()},6000)}

// Old addresses of the two pages this one replaced.
function onStore(){
 var h=location.hash||"";
 if(/^#\/(products|app-store)(\b|$)/.test(h)){location.hash="#/store";return false}
 return /^#\/store(\b|$)/.test(h);
}
var NEW_LABEL={products:"+ محصول جدید",banners:"+ بنر جدید",apps:"+ برنامهٔ جدید"};
function inject(){
 if(injected||!onStore())return;
 var area=document.getElementById("main-container");if(!area)return;
 injected=true;css();area.innerHTML="";
 var box=document.createElement("div");box.className="block block-rounded dpr";box.style.marginTop="20px";
 box.innerHTML='<div class="block-header block-header-default" style="background:linear-gradient(135deg,#6c5ce7,#a855f7);border-radius:5px 5px 0 0"><h3 class="block-title" style="color:#fff">🛍 فروشگاه</h3><button class="dpr-btn g" id="dprNew" type="button">+ محصول جدید</button></div><div class="block-content"><div style="font-size:12px;color:#888;margin-bottom:8px">هرچه این‌جا تعریف شود، هم در سایت و هم در تب «فروشگاه» اپلیکیشن نمایش داده می‌شود.</div><div class="dpr-tabs" id="dprTabs"><div class="dpr-tab" data-t="products">محصولات</div><div class="dpr-tab" data-t="waiting">منتظر تحویل</div><div class="dpr-tab" data-t="delivered">تحویل‌شده</div><div class="dpr-tab" data-t="banners">بنرها</div><div class="dpr-tab" data-t="apps">برنامه‌ها</div><div class="dpr-tab" data-t="agent">ایجنت برنامه‌ها</div></div><div id="dprBody"></div></div>';
 area.appendChild(box);
 document.getElementById("dprNew").onclick=function(){if(tab==="banners")editBanner(null);else if(tab==="apps")editApp(null);else editProduct(null)};
 Array.prototype.forEach.call(document.querySelectorAll("#dprTabs .dpr-tab"),function(t){t.onclick=function(){tab=t.dataset.t;show()}});
 show();
}
function show(){
 Array.prototype.forEach.call(document.querySelectorAll("#dprTabs .dpr-tab"),function(t){t.classList.toggle("on",t.dataset.t===tab)});
 var old=body();if(old)old.replaceWith(old.cloneNode(false)); // a late answer for the tab before draws nowhere
 var nb=document.getElementById("dprNew");if(nb){nb.style.display=NEW_LABEL[tab]?"":"none";nb.textContent=NEW_LABEL[tab]||""}
 if(tab==="products")listProducts();else if(tab==="banners")listBanners();else if(tab==="apps")listApps();else if(tab==="agent")appsAgent();else listDeliveries(tab==="waiting"?0:1);
}
function body(){return document.getElementById("dprBody")}
// The agent that fetches apps and follows their versions: scripts/admin_music.js.
function appsAgent(){
 var el=body();if(!el)return;el.innerHTML="";
 if(window.irboardAppsAgent)window.irboardAppsAgent(el);else el.innerHTML='<div class="dpr-empty">این بخش در این نسخهٔ پنل نیست</div>';
}

function listProducts(){
 var el=body();if(!el)return;el.innerHTML='<div class="dpr-empty">در حال بارگذاری…</div>';
 get("fetch").then(function(j){
  products=j.data||[];el.innerHTML="";
  if(!products.length){el.innerHTML='<div class="dpr-empty">هنوز محصولی نیست. با «محصول جدید» شروع کنید.</div>';return}
  products.forEach(function(p){
   var c=document.createElement("div");c.className="dpr-card";
   var st=p.stock||{};
   var stock=p.delivery==="stock"?('موجود: <b>'+st.available+'</b> · رزرو: '+st.reserved+' · فروخته: '+st.sold):esc(DELIVERY[p.delivery]||p.delivery);
   c.innerHTML='<div class="dpr-head"><div><b>'+esc(p.name)+'</b> '+(p.category?'<span class="dpr-chip">'+esc(p.category)+'</span>':'')+(p.show?'':'<span class="dpr-chip off">مخفی</span>')+(p.low?'<span class="dpr-chip low">موجودی کم</span>':'')+(p.waiting?'<span class="dpr-chip low">'+Number(p.waiting)+' منتظر تحویل</span>':'')+'</div><b>'+money(p.price)+'</b></div>'+
    '<div class="dpr-row"><span>تحویل</span><span>'+esc(DELIVERY[p.delivery]||p.delivery)+'</span></div><div class="dpr-row"><span>موجودی</span><span>'+stock+'</span></div>'+
    '<div class="dpr-row"><span>فیلدها</span><span>'+esc((p.fields||[]).map(function(f){return f.label}).join("، "))+'</span></div>';
   var a=document.createElement("div");a.style.marginTop="8px";
   var e=document.createElement("button");e.className="dpr-btn";e.type="button";e.textContent="ویرایش";e.onclick=function(){editProduct(p)};a.appendChild(e);
   if(p.delivery==="stock"){var s=document.createElement("button");s.className="dpr-btn g";s.type="button";s.textContent="موجودی";s.onclick=function(){stockOf(p)};a.appendChild(s)}
   var d=document.createElement("button");d.className="dpr-btn r";d.type="button";d.textContent="حذف";d.onclick=function(){if(!confirm("حذف «"+p.name+"»؟ اگر فروش داشته باشد فقط مخفی می‌شود."))return;post("drop",{id:p.id}).then(function(j){if(j.message)alert(j.message);listProducts()}).catch(function(err){alert(err.message)})};a.appendChild(d);
   c.appendChild(a);el.appendChild(c);
  });
 }).catch(function(){el.innerHTML='<div class="dpr-empty">دریافت ناموفق بود (آیا دستور به‌روزرسانی پنل اجرا شده؟)</div>'});
}

function fieldRow(wrap,f){
 var r=document.createElement("div");r.className="dpr-f";
 var lb=document.createElement("input");lb.placeholder="عنوان (مثلاً ایمیل)";lb.value=f?f.label:"";lb.className="dpr-label";
 var ky=document.createElement("input");ky.placeholder="کلید (email)";ky.value=f?f.key:"";ky.className="dpr-key";ky.style.direction="ltr";
 var tp=document.createElement("select");tp.className="dpr-type";Object.keys(TYPES).forEach(function(k){var o=document.createElement("option");o.value=k;o.textContent=TYPES[k];tp.appendChild(o)});tp.value=f?f.type:"text";
 var rm=document.createElement("button");rm.className="dpr-btn r";rm.type="button";rm.textContent="✕";rm.onclick=function(){r.remove()};
 r.appendChild(lb);r.appendChild(ky);r.appendChild(tp);r.appendChild(rm);wrap.appendChild(r);
}
function readFields(wrap){var out=[];Array.prototype.forEach.call(wrap.querySelectorAll(".dpr-f"),function(r){var l=r.querySelector(".dpr-label").value.trim();if(!l)return;out.push({label:l,key:r.querySelector(".dpr-key").value.trim(),type:r.querySelector(".dpr-type").value})});return out}

function editProduct(p){
 var m=modal(p?"ویرایش محصول":"محصول جدید"),b=m.b;
 var pre=document.createElement("div");pre.style.margin="4px 0 8px";var pt=document.createElement("span");pt.textContent="الگوی آماده: ";pt.style.fontSize="12px";pre.appendChild(pt);
 var form=document.createElement("div");
 form.innerHTML='<div class="dpr-grid"><div><label>نام</label><input id="dpN"></div><div><label>دسته (مثلاً apple-id)</label><input id="dpC" style="direction:ltr"></div><div><label>قیمت (تومان)</label><input id="dpP" type="number" min="0" style="direction:ltr"></div><div><label>نوع تحویل</label><select id="dpD"></select></div><div><label>تصویر (https)</label><input id="dpI" style="direction:ltr"></div><div><label>ترتیب نمایش</label><input id="dpS" type="number" style="direction:ltr"></div><div><label>سقف خرید هر کاربر (خالی = نامحدود)</label><input id="dpL" type="number" min="0" style="direction:ltr"></div><div><label>هشدار موجودی کم در</label><input id="dpW" type="number" min="0" style="direction:ltr"></div></div><label>توضیحات</label><textarea id="dpX" rows="3"></textarea><label><input type="checkbox" id="dpV" style="width:auto"> نمایش در فروشگاه</label><label>فیلدهای هر واحد</label><div id="dpF"></div><button class="dpr-btn l" type="button" id="dpFA">+ فیلد</button><div id="dpU" style="display:none"><label>محتوای تحویل (برای همه خریداران)</label><div id="dpUC"></div></div>';
 b.appendChild(pre);b.appendChild(form);
 var D=form.querySelector("#dpD");Object.keys(DELIVERY).forEach(function(k){var o=document.createElement("option");o.value=k;o.textContent=DELIVERY[k];D.appendChild(o)});
 var F=form.querySelector("#dpF");
 function contentInputs(){var w=form.querySelector("#dpU"),c=form.querySelector("#dpUC");w.style.display=D.value==="unlimited"?"block":"none";var old={};Array.prototype.forEach.call(c.querySelectorAll("input"),function(i){old[i.dataset.k]=i.value});c.innerHTML="";readFields(F).forEach(function(f){var l=document.createElement("label");l.textContent=f.label;var i=document.createElement("input");i.dataset.k=f.key||f.label;i.value=old[i.dataset.k]||((p&&p.content&&p.content[f.key])||"");c.appendChild(l);c.appendChild(i)})}
 Object.keys(PRESETS).forEach(function(name){var x=document.createElement("button");x.type="button";x.className="dpr-btn l";x.textContent=name;x.onclick=function(){var s=PRESETS[name];if(!form.querySelector("#dpN").value)form.querySelector("#dpN").value=name;form.querySelector("#dpC").value=s.category;D.value=s.delivery;F.innerHTML="";s.fields.forEach(function(f){fieldRow(F,{key:f[0],label:f[1],type:f[2]})});contentInputs()};pre.appendChild(x)});
 form.querySelector("#dpN").value=p?p.name:"";form.querySelector("#dpC").value=p&&p.category||"";form.querySelector("#dpP").value=p?p.price:"";D.value=p?p.delivery:"stock";
 form.querySelector("#dpI").value=p&&p.image||"";form.querySelector("#dpS").value=p?p.sort:0;form.querySelector("#dpL").value=p&&p.per_user_limit||"";form.querySelector("#dpW").value=p?p.low_stock:3;
 form.querySelector("#dpX").value=p&&p.description||"";form.querySelector("#dpV").checked=p?!!p.show:true;
 (p?p.fields:[]).forEach(function(f){fieldRow(F,f)});if(!p)fieldRow(F,null);
 form.querySelector("#dpFA").onclick=function(){fieldRow(F,null)};D.onchange=contentInputs;F.addEventListener("input",function(){if(D.value==="unlimited")contentInputs()});contentInputs();
 var act=document.createElement("div");act.style.marginTop="12px";
 var sv=document.createElement("button");sv.className="dpr-btn g";sv.type="button";sv.textContent="ذخیره";
 var cn=document.createElement("button");cn.className="dpr-btn l";cn.type="button";cn.textContent="انصراف";cn.onclick=function(){m.o.remove()};
 sv.onclick=function(){
  var fields=readFields(F),content={};Array.prototype.forEach.call(form.querySelectorAll("#dpUC input"),function(i){content[i.dataset.k]=i.value});
  var bodyData={name:form.querySelector("#dpN").value,category:form.querySelector("#dpC").value,price:form.querySelector("#dpP").value,delivery:D.value,image:form.querySelector("#dpI").value,description:form.querySelector("#dpX").value,show:form.querySelector("#dpV").checked,sort:form.querySelector("#dpS").value||0,per_user_limit:form.querySelector("#dpL").value,low_stock:form.querySelector("#dpW").value||0,fields:fields,content:content};
  if(p)bodyData.id=p.id;sv.disabled=true;
  post("save",bodyData).then(function(){m.o.remove();products=[];listProducts()}).catch(function(err){sv.disabled=false;note(b,err.message,false)});
 };
 act.appendChild(sv);act.appendChild(cn);b.appendChild(act);
}

var STATUS={0:"موجود",1:"رزرو",2:"فروخته",3:"کنار گذاشته"};
function stockOf(p){
 var m=modal("موجودی: "+p.name),b=m.b,page=1,filter="";
 var hint=document.createElement("div");hint.style.cssText="font-size:12px;color:#666";hint.textContent="هر خط یک واحد. مقدارها به ترتیب فیلدها با | یا Tab جدا شوند: "+(p.fields||[]).map(function(f){return f.label}).join(" | ");
 var ta=document.createElement("textarea");ta.rows=6;ta.className="dpr-mono";ta.placeholder=(p.fields||[]).map(function(f){return f.key}).join("|");
 var imp=document.createElement("button");imp.className="dpr-btn g";imp.type="button";imp.textContent="افزودن به موجودی";
 var sel=document.createElement("select");sel.style.cssText="width:auto;margin-top:10px";[["","همه"],["0","موجود"],["1","رزرو"],["2","فروخته"],["3","کنار گذاشته"]].forEach(function(x){var o=document.createElement("option");o.value=x[0];o.textContent=x[1];sel.appendChild(o)});
 var list=document.createElement("div");list.style.marginTop="8px";var more=document.createElement("div");
 b.appendChild(hint);b.appendChild(ta);b.appendChild(imp);b.appendChild(sel);b.appendChild(list);b.appendChild(more);
 imp.onclick=function(){if(!ta.value.trim())return;imp.disabled=true;post("import",{product_id:p.id,text:ta.value}).then(function(j){imp.disabled=false;var d=j.data||{};note(b,"افزوده شد: "+d.added+(d.rejected&&d.rejected.length?" · رد شد (خط): "+d.rejected.join("، "):""),true);ta.value="";page=1;load()}).catch(function(err){imp.disabled=false;note(b,err.message,false)})};
 sel.onchange=function(){filter=sel.value;page=1;load()};
 function load(){
  get("items?product_id="+p.id+"&current="+page+"&pageSize=20"+(filter!==""?"&status="+filter:"")).then(function(j){
   if(page===1)list.innerHTML="";var items=j.data||[];
   if(!items.length&&page===1){list.innerHTML='<div class="dpr-empty">واحدی نیست</div>'}
   items.forEach(function(it){
    var c=document.createElement("div");c.className="dpr-card";
    var h=document.createElement("div");h.className="dpr-head";var t=document.createElement("b");t.textContent="#"+it.id+" · "+(STATUS[it.status]||it.status);h.appendChild(t);
    if(it.email){var e=document.createElement("span");e.style.fontSize="12px";e.textContent=it.email+" · "+(it.trade_no||"");h.appendChild(e)}
    c.appendChild(h);
    var pre=document.createElement("div");pre.className="dpr-mono";pre.textContent=Object.keys(it.data||{}).map(function(k){return k+": "+it.data[k]}).join("\n");c.appendChild(pre);
    if(it.status===0||it.status===3){
     var w=document.createElement("button");w.className="dpr-btn l";w.type="button";w.textContent=it.status===3?"بازگرداندن":"کنار گذاشتن";w.onclick=function(){post("item/update",{id:it.id,withdrawn:it.status!==3}).then(function(){page=1;load()}).catch(function(err){alert(err.message)})};
     var x=document.createElement("button");x.className="dpr-btn r";x.type="button";x.textContent="حذف";x.onclick=function(){if(!confirm("حذف این واحد؟"))return;post("item/drop",{id:it.id}).then(function(){page=1;load()}).catch(function(err){alert(err.message)})};
     c.appendChild(w);c.appendChild(x);
    }
    list.appendChild(c);
   });
   more.innerHTML="";if(page*20<(j.total||0)){var mb=document.createElement("button");mb.className="dpr-btn l";mb.type="button";mb.textContent="بیشتر";mb.onclick=function(){page++;load()};more.appendChild(mb)}
  }).catch(function(){list.innerHTML='<div class="dpr-empty">دریافت ناموفق بود</div>'});
 }
 load();
}

function listDeliveries(status){
 var el=body();if(!el)return;el.innerHTML='<div class="dpr-empty">در حال بارگذاری…</div>';
 get("deliveries?status="+status+"&pageSize=50").then(function(j){
  var rows=j.data||[];el.innerHTML="";
  if(!rows.length){el.innerHTML='<div class="dpr-empty">'+(status===0?"سفارشی منتظر تحویل نیست":"تحویلی ثبت نشده")+'</div>';return}
  rows.forEach(function(d){
   var c=document.createElement("div");c.className="dpr-card";
   c.innerHTML='<div class="dpr-head"><b>'+esc(d.product)+'</b><span class="dpr-chip'+(status===0?' low':'')+'">'+(status===0?"منتظر تحویل":"تحویل‌شده")+'</span></div>'+
    '<div class="dpr-row"><span>کاربر</span><span>'+esc(d.email||d.user_id)+'</span></div><div class="dpr-row"><span>سفارش</span><span style="direction:ltr">'+esc(d.trade_no)+'</span></div>'+
    '<div class="dpr-row"><span>مبلغ</span><span>'+money(d.amount)+'</span></div><div class="dpr-row"><span>پرداخت</span><span>'+esc(when(d.paid_at))+'</span></div>';
   if(status===1){var pre=document.createElement("div");pre.className="dpr-mono";pre.textContent=Object.keys(d.data||{}).map(function(k){return k+": "+d.data[k]}).join("\n");c.appendChild(pre)}
   var btn=document.createElement("button");btn.className="dpr-btn "+(status===0?"g":"l");btn.type="button";btn.textContent=status===0?"تحویل":"ویرایش تحویل";btn.onclick=function(){deliver(d)};c.appendChild(btn);
   el.appendChild(c);
  });
 }).catch(function(){el.innerHTML='<div class="dpr-empty">دریافت ناموفق بود</div>'});
}

function deliver(d){
 var m=modal("تحویل: "+d.product),b=m.b,inputs={};
 (d.fields||[]).forEach(function(f){var l=document.createElement("label");l.textContent=f.label;var i=document.createElement(f.type==="note"?"textarea":"input");i.value=(d.data&&d.data[f.key])||"";if(f.type!=="note")i.style.direction="ltr";inputs[f.key]=i;b.appendChild(l);b.appendChild(i)});
 var nl=document.createElement("label");nl.textContent="پیام برای خریدار (اختیاری)";var nt=document.createElement("textarea");nt.rows=2;nt.value=d.note||"";b.appendChild(nl);b.appendChild(nt);
 var sv=document.createElement("button");sv.className="dpr-btn g";sv.type="button";sv.textContent="ثبت و تحویل";sv.style.marginTop="10px";
 sv.onclick=function(){var data={};Object.keys(inputs).forEach(function(k){data[k]=inputs[k].value});sv.disabled=true;post("deliver",{id:d.id,data:data,note:nt.value}).then(function(){m.o.remove();show()}).catch(function(err){sv.disabled=false;note(b,err.message,false)})};
 b.appendChild(sv);
}


// ── Banners and apps (StoreCatalog) ─────────────────────────────────────────
function sget(path){return fetch(sapi()+path,{headers:{"Authorization":tok()}}).then(function(r){return r.json()})}
function spost(path,body){return fetch(sapi()+path,{method:"POST",headers:{"Authorization":tok(),"Content-Type":"application/json"},body:JSON.stringify(body)}).then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j&&j.message||"خطا");return j})})}
function loadCatalog(){return sget("list").then(function(j){catalog=j.data||{banners:[],categories:[]};return catalog})}
function loadProducts(){return products.length?Promise.resolve(products):get("fetch").then(function(j){products=j.data||[];return products}).catch(function(){return []})}
var LINKS={"":"بدون لینک",product:"خرید یک محصول",category:"محصولات یک دسته",url:"نشانی وب (https)",page:"صفحه‌ای از سایت"};
function linkKind(l){l=String(l||"");if(/^product:/.test(l))return "product";if(/^category:/.test(l))return "category";if(/^#?\//.test(l))return "page";return l?"url":""}
function linkText(l){var k=linkKind(l);if(!k)return "بدون لینک";if(k==="product"){var id=+l.split(":")[1];var p=products.find(function(x){return +x.id===id});return "خرید: "+(p?p.name:"محصول #"+id)}if(k==="category")return "دستهٔ "+l.split(":")[1];return l}
function listBanners(){
 var el=body();if(!el)return;el.innerHTML='<div class="dpr-empty">در حال بارگذاری…</div>';
 Promise.all([loadCatalog(),loadProducts()]).then(function(){
  var list=catalog.banners||[];el.innerHTML="";
  if(!list.length){el.innerHTML='<div class="dpr-empty">بنری نیست. با «بنر جدید» یکی بسازید؛ می‌تواند مستقیم به خرید یک محصول برود.</div>';return}
  list.forEach(function(bn){
   var c=document.createElement("div");c.className="dpr-card";
   var sw=document.createElement("div");sw.style.cssText="height:54px;border-radius:8px;margin-bottom:8px;display:flex;align-items:center;padding:0 12px;color:#fff;font-weight:700;background:"+(/^#[0-9a-f]{6}$/i.test(bn.color||"")?bn.color:"#6366f1");
   if(bn.image){sw.style.backgroundImage="url(\""+String(bn.image).replace(/["\\]/g,"")+"\")";sw.style.backgroundSize="cover"}
   sw.textContent=bn.title||"";c.appendChild(sw);
   var r=document.createElement("div");r.className="dpr-row";var a=document.createElement("span");a.textContent="مقصد";var b2=document.createElement("span");b2.textContent=linkText(bn.link);r.appendChild(a);r.appendChild(b2);c.appendChild(r);
   if(bn.enabled===false){var off=document.createElement("span");off.className="dpr-chip off";off.textContent="غیرفعال";c.appendChild(off)}
   var e=document.createElement("button");e.className="dpr-btn";e.type="button";e.textContent="ویرایش";e.onclick=function(){editBanner(bn)};
   var d=document.createElement("button");d.className="dpr-btn r";d.type="button";d.textContent="حذف";d.onclick=function(){if(!confirm("این بنر حذف شود؟"))return;spost("delete-banner",{id:bn.id}).then(listBanners).catch(function(err){alert(err.message)})};
   var act=document.createElement("div");act.style.marginTop="6px";act.appendChild(e);act.appendChild(d);c.appendChild(act);el.appendChild(c);
  });
 }).catch(function(){el.innerHTML='<div class="dpr-empty">دریافت ناموفق بود</div>'});
}
function editBanner(bn){
 loadProducts().then(function(){
 var m=modal(bn?"ویرایش بنر":"بنر جدید"),b=m.b;
 var f=document.createElement("div");
 f.innerHTML='<div class="dpr-grid"><div><label>عنوان</label><input id="bnT"></div><div><label>برچسب کوچک (مثلاً «جدید»)</label><input id="bnB"></div><div><label>رنگ</label><input id="bnC" type="color" style="height:36px"></div><div><label>تصویر (https، اختیاری)</label><input id="bnI" style="direction:ltr"></div></div><label>توضیح</label><input id="bnD"><label>با کلیک روی بنر</label><select id="bnK"></select><div id="bnV"></div><label><input type="checkbox" id="bnE" style="width:auto"> فعال</label>';
 b.appendChild(f);
 var K=f.querySelector("#bnK");Object.keys(LINKS).forEach(function(k){var o=document.createElement("option");o.value=k;o.textContent=LINKS[k];K.appendChild(o)});
 var V=f.querySelector("#bnV"),link=bn&&bn.link||"";
 function valueInput(){
  V.innerHTML="";var k=K.value;if(!k)return;
  if(k==="product"){var sel=document.createElement("select");sel.id="bnVal";products.forEach(function(p){var o=document.createElement("option");o.value="product:"+p.id;o.textContent=p.name+" ("+money(p.price)+")";sel.appendChild(o)});if(!products.length){var o=document.createElement("option");o.value="";o.textContent="اول یک محصول بسازید";sel.appendChild(o)}if(linkKind(link)==="product")sel.value=link;V.appendChild(sel);return}
  var i=document.createElement("input");i.id="bnVal";i.style.direction="ltr";
  i.placeholder=k==="category"?"apple-id":k==="url"?"https://...":"#/dashboard/store";
  i.value=linkKind(link)===k?(k==="category"?link.slice(9):link):"";V.appendChild(i);
 }
 f.querySelector("#bnT").value=bn&&bn.title||"";f.querySelector("#bnB").value=bn&&bn.badge||"";f.querySelector("#bnC").value=bn&&/^#[0-9a-f]{6}$/i.test(bn.color||"")?bn.color:"#6366f1";
 f.querySelector("#bnI").value=bn&&bn.image||"";f.querySelector("#bnD").value=bn&&bn.description||"";f.querySelector("#bnE").checked=!bn||bn.enabled!==false;
 K.value=linkKind(link);K.onchange=valueInput;valueInput();
 var sv=document.createElement("button");sv.className="dpr-btn g";sv.type="button";sv.textContent="ذخیره";sv.style.marginTop="12px";
 sv.onclick=function(){
  var k=K.value,v=(f.querySelector("#bnVal")||{}).value||"";
  var l=!k?"":k==="category"?(v?"category:"+v.trim():""):v.trim();
  var data={title:f.querySelector("#bnT").value,badge:f.querySelector("#bnB").value,color:f.querySelector("#bnC").value,image:f.querySelector("#bnI").value,description:f.querySelector("#bnD").value,link:l,enabled:f.querySelector("#bnE").checked};
  if(bn&&bn.id)data.id=bn.id;sv.disabled=true;
  spost("save-banner",data).then(function(){m.o.remove();listBanners()}).catch(function(err){sv.disabled=false;note(b,err.message,false)});
 };
 b.appendChild(sv);
 });
}
var PLATFORM={android:"🤖 اندروید",windows:"💻 ویندوز",ios:"🍎 iOS",macos:"🖥️ مک",linux:"🐧 لینوکس"};
function listApps(){
 var el=body();if(!el)return;el.innerHTML='<div class="dpr-empty">در حال بارگذاری…</div>';
 loadCatalog().then(function(){
  var cats=catalog.categories||[];el.innerHTML="";
  if(!cats.length){el.innerHTML='<div class="dpr-empty">برنامه‌ای نیست. با «برنامهٔ جدید» اضافه کنید.</div>';return}
  cats.forEach(function(cat){
   var h=document.createElement("h5");h.style.margin="12px 0 6px";h.textContent=(PLATFORM[cat.id]||((cat.icon||"📦")+" "+(cat.title||cat.id)));el.appendChild(h);
   (cat.apps||[]).forEach(function(app){
    var c=document.createElement("div");c.className="dpr-card";
    var hd=document.createElement("div");hd.className="dpr-head";var t=document.createElement("b");t.textContent=app.name||app.id;hd.appendChild(t);
    var meta=document.createElement("span");meta.style.fontSize="12px";
    var isExt=app.external===true||(app.downloadUrl&&app.downloadUrl.indexOf("/app-files/")<0);
    if(isExt&&app.downloadUrl){var ch=document.createElement("span");ch.className="dpr-chip";ch.textContent="🌐 لینک مستقیم";meta.appendChild(ch)}
    var v=document.createElement("span");v.textContent=[app.version?"v"+app.version:"",app.size||""].filter(Boolean).join(" · ");meta.appendChild(v);hd.appendChild(meta);c.appendChild(hd);
    if(app.description){var d=document.createElement("div");d.style.cssText="font-size:12px;color:#666";d.textContent=app.description;c.appendChild(d)}
    var u=document.createElement("div");u.className="dpr-mono";u.textContent=app.downloadUrl||"";c.appendChild(u);
    var e=document.createElement("button");e.className="dpr-btn";e.type="button";e.textContent="ویرایش";e.onclick=function(){editApp(app,cat)};
    var x=document.createElement("button");x.className="dpr-btn r";x.type="button";x.textContent="حذف";x.onclick=function(){if(!confirm("«"+(app.name||app.id)+"» حذف شود؟"))return;spost("delete-app",{category:cat.id,app_id:app.id}).then(listApps).catch(function(err){alert(err.message)})};
    var act=document.createElement("div");act.style.marginTop="6px";act.appendChild(e);act.appendChild(x);c.appendChild(act);el.appendChild(c);
   });
  });
 }).catch(function(){el.innerHTML='<div class="dpr-empty">دریافت ناموفق بود</div>'});
}
function editApp(app,cat){
 var m=modal(app?"ویرایش برنامه":"برنامهٔ جدید"),b=m.b;
 var f=document.createElement("div");
 f.innerHTML='<div class="dpr-grid"><div><label>سیستم‌عامل</label><select id="apC"></select></div><div><label>نام</label><input id="apN"></div><div><label>نسخه (بعد از آپلود خودکار به‌روز می‌شود)</label><input id="apV" style="direction:ltr"></div><div><label>حجم (مثلاً 38 MB)</label><input id="apS" style="direction:ltr"></div><div><label>آیکون (https)</label><input id="apI" style="direction:ltr"></div><div><label>ترتیب</label><input id="apO" type="number" style="direction:ltr"></div></div><label>لینک دانلود (فایل روی سرور یا لینک مستقیم خارجی)</label><input id="apU" style="direction:ltr" placeholder="https://..."><div style="margin:6px 0 8px;display:flex;flex-wrap:wrap;gap:6px;align-items:center"><input type="file" id="apF" accept=".apk,.exe,.msi" style="display:none"><button type="button" class="dpr-btn l" id="apUp">⬆️ آپلود فایل نصبی (APK/EXE/MSI)</button><button type="button" class="dpr-btn l" id="apPr">🌐 بررسی لینک مستقیم (بدون آپلود)</button><span id="apSt" style="font-size:12px;color:#555"></span></div><label>توضیح</label><input id="apD">';
 b.appendChild(f);
 var C=f.querySelector("#apC"),N=f.querySelector("#apN"),V=f.querySelector("#apV"),S=f.querySelector("#apS"),I=f.querySelector("#apI"),O=f.querySelector("#apO"),U=f.querySelector("#apU"),D=f.querySelector("#apD"),F=f.querySelector("#apF"),Up=f.querySelector("#apUp"),Pr=f.querySelector("#apPr"),St=f.querySelector("#apSt");
 Object.keys(PLATFORM).forEach(function(k){var o=document.createElement("option");o.value=k;o.textContent=PLATFORM[k];C.appendChild(o)});
 if(cat&&!PLATFORM[cat.id]){var o=document.createElement("option");o.value=cat.id;o.textContent=cat.title||cat.id;C.appendChild(o)}
 C.value=cat?cat.id:"android";
 N.value=app&&app.name||"";V.value=app&&app.version||"";S.value=app&&app.size||"";
 I.value=app&&app.icon||"";O.value=app&&app.order||"";U.value=app&&app.downloadUrl||"";D.value=app&&app.description||"";
 Up.onclick=function(){F.click()};
 F.onchange=function(){
  if(!F.files||!F.files[0])return;
  var fd=new FormData();fd.append("file",F.files[0]);if(app&&app.id)fd.append("app_id",app.id);
  Up.disabled=true;St.textContent="در حال بارگذاری و خواندن نسخه…";
  fetch(sapi()+"upload-app",{method:"POST",headers:{"Authorization":tok()},body:fd}).then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j&&j.message||"خطا در بارگذاری");return j.data})}).then(function(got){
   Up.disabled=false;F.value="";
   if(got.platform&&PLATFORM[got.platform])C.value=got.platform;
   if(got.name&&!N.value.trim())N.value=got.name;
   if(got.version)V.value=got.version;
   if(got.size)S.value=got.size;
   if(got.downloadUrl)U.value=got.downloadUrl;
   if(got.icon&&!I.value.trim())I.value=got.icon;
   St.textContent="✓ آپلود شد"+(got.version?" · نسخهٔ جدید: "+got.version:"")+(got.size?" ("+got.size+")":"");
  }).catch(function(err){Up.disabled=false;F.value="";St.textContent="";note(b,err.message,false)});
 };
 Pr.onclick=function(){
  if(!U.value.trim()){note(b,"اول نشانی لینک مستقیم یا صفحهٔ برنامه را وارد کنید",false);return}
  Pr.disabled=true;St.textContent="در حال بررسی لینک مستقیم…";
  spost("probe-url",{url:U.value,category:C.value}).then(function(res){
   var got=res.data||{};Pr.disabled=false;
   if(got.platform&&PLATFORM[got.platform])C.value=got.platform;
   if(got.name&&!N.value.trim())N.value=got.name;
   if(got.version)V.value=got.version;
   if(got.size)S.value=got.size;
   if(got.downloadUrl)U.value=got.downloadUrl;
   if(got.icon&&!I.value.trim())I.value=got.icon;
   if(got.description&&!D.value.trim())D.value=got.description;
   St.textContent="✓ لینک مستقیم معتبر"+(got.version?" · نسخه: "+got.version:"")+(got.size?" ("+got.size+")":"")+(got.https_ok===false?" · ⚠️ لینک http است":"")+(got.ephemeral?" · ⚠️ لینک موقتی APKMirror (برای پایداری روی سرور آپلود کنید)":"");
  }).catch(function(err){Pr.disabled=false;St.textContent="";note(b,err.message,false)});
 };
 var sv=document.createElement("button");sv.className="dpr-btn g";sv.type="button";sv.textContent="ذخیره";sv.style.marginTop="12px";
 sv.onclick=function(){
  var data={category:C.value,category_title:C.options[C.selectedIndex].textContent,name:N.value,version:V.value,size:S.value,icon:I.value,order:O.value||null,downloadUrl:U.value,description:D.value};
  if(app&&app.id)data.id=app.id;sv.disabled=true;
  spost("save-app",data).then(function(){m.o.remove();listApps()}).catch(function(err){sv.disabled=false;note(b,err.message,false)});
 };
 b.appendChild(sv);
}

new MutationObserver(function(){if(onStore()){inject()}else{injected=false}}).observe(document.body,{childList:true,subtree:true});
window.addEventListener("hashchange",function(){injected=false;setTimeout(inject,120)});
setTimeout(inject,600);
console.log("\u{1F6CD} Store Admin v2");
})();
/*__DPR_PAGE_END__*/
"""

FENCES = [
    ("__DPR_MENU_START__", "__DPR_MENU_END__", ""),
    ("__DPR_ROUTE_START__", "__DPR_ROUTE_END__", ""),
    ("__DPR_PAGE_START__", "__DPR_PAGE_END__", "\n"),
]


class PatchError(ValueError):
    pass


def remove_owned(source: str) -> str:
    for start, end, tail in FENCES:
        if source.count(start) != source.count(end) or source.count(start) > 1:
            raise PatchError(f"ambiguous or incomplete {start} fence")
        source = re.sub(
            r"/\*" + start + r"\*/.*?/\*" + end + r"\*/" + re.escape(tail), "", source, count=1, flags=re.DOTALL
        )
    return source


def patch(source: str) -> str:
    for start, end, _ in FENCES:
        if source.count(start) != source.count(end) or source.count(start) > 1:
            raise PatchError(f"ambiguous or incomplete {start} fence")
    # The page: replaced where it is (later patches may have appended after
    # it), appended the first time.
    begin, finish = "/*__DPR_PAGE_START__*/", "/*__DPR_PAGE_END__*/\n"
    if begin in source:
        a = source.find(begin)
        b = source.find(finish, a)
        if b < 0:
            raise PatchError("page fence has no end marker")
        source = source[:a] + PAGE + source[b + len(finish):]
    else:
        if not source.endswith("\n"):
            source += "\n"
        source = source + PAGE
    # Menu entry and route: removed and put back right after their anchors.
    base = remove_owned_inline(source)
    for anchor, name in ((MENU_ANCHOR, "menu"), (ROUTE_ANCHOR, "route")):
        if base.count(anchor) != 1:
            raise PatchError(f"{name} anchor occurs {base.count(anchor)} times; expected exactly one")
    if base.count(OLD_MENU) + base.count(OLD_MENU_AS_STORE) > 1:
        raise PatchError("the app-store menu entry occurs more than once")
    base = base.replace(OLD_MENU, OLD_MENU_AS_STORE, 1)
    if OLD_MENU_AS_STORE not in base:
        base = base.replace(MENU_ANCHOR, MENU_ANCHOR + MENU, 1)
    return base.replace(ROUTE_ANCHOR, ROUTE_ANCHOR + ROUTE, 1)


def remove_owned_inline(source: str) -> str:
    for start, end, tail in FENCES[:2]:
        source = re.sub(r"/\*" + start + r"\*/.*?/\*" + end + r"\*/", "", source, count=1, flags=re.DOTALL)
    return source


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--check", action="store_true", help="verify the bundles already have the page; do not write")
    parser.add_argument("bundles", nargs="*", type=Path)
    args = parser.parse_args()
    bundles = args.bundles or [ADMIN / "umi.js", ADMIN / "umi-fa.js"]

    planned = []
    for bundle in bundles:
        original = bundle.read_bytes()
        try:
            output = patch(original.decode("utf-8")).encode("utf-8")
        except (UnicodeDecodeError, PatchError) as error:
            print(f"{bundle}: {error}", file=sys.stderr)
            return 1
        planned.append((bundle, original, output))

    report = []
    for bundle, original, output in planned:
        changed = original != output
        if args.check and changed:
            print(f"{bundle}: store page missing or out of date", file=sys.stderr)
            return 1
        if changed and not args.check:
            bundle.write_bytes(output)
        report.append({"bundle": str(bundle), "changed": changed,
                       "before_sha256": hashlib.sha256(original).hexdigest(),
                       "after_sha256": hashlib.sha256(output).hexdigest(),
                       "added_bytes": len(output) - len(original)})
    print(json.dumps(report, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
