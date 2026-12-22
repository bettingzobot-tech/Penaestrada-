/* Pé na Estrada: cliente do servidor próprio (Hostinger). Mantém a mesma interface usada pelo app. */
(function(){
var API='/api/index.php',KEY='sb-pne-auth-token',ouvintes=[];
function ler(){try{var j=JSON.parse(localStorage.getItem(KEY)||'null');if(j&&j.access_token&&j.user&&(!j.expires_at||j.expires_at*1000>Date.now()))return j}catch(e){}return null}
function gravar(s){try{if(s)localStorage.setItem(KEY,JSON.stringify(s));else localStorage.removeItem(KEY)}catch(e){}}
function emite(ev,s){ouvintes.slice().forEach(function(f){try{f(ev,s||null)}catch(e){}})}
async function chama(op,corpo,extra){
  var h={'Content-Type':'application/json'},s=ler();if(s)h['X-PNE-Token']=s.access_token;
  var r;try{r=await fetch(API+'?op='+op,{method:'POST',headers:h,body:JSON.stringify(corpo||{}),credentials:'omit'})}catch(e){return{data:null,error:{message:'Failed to fetch'}}}
  var j=null;try{j=await r.json()}catch(e){}
  if(!r.ok||!j||j.error){
    var m=(j&&j.error&&j.error.message)||('http '+r.status);
    if(r.status===401&&s&&!(extra&&extra.semLogout)){gravar(null);emite('SIGNED_OUT')}
    return{data:null,error:{message:m,status:r.status}}}
  return{data:j,error:null}}
var REC=null;
(function(){var m=/[#&]t=([a-f0-9]{20,})/.exec(location.hash||'');if(/type=recovery/.test(location.hash||'')&&m){REC=m[1];try{sessionStorage.setItem('pne_rec',REC)}catch(e){}}else{try{REC=sessionStorage.getItem('pne_rec')||null}catch(e){}}})();
function Q(t){this.p={t:t,a:'select',eq:{}}}
Q.prototype={
 select:function(c){return this},
 insert:function(r){this.p.a='insert';this.p.row=r;return this},
 update:function(r){this.p.a='update';this.p.row=r;return this},
 delete:function(){this.p.a='delete';return this},
 eq:function(c,v){this.p.eq[c]=v;return this},
 order:function(c,o){this.p.order=[c,!(o&&o.ascending===false)];return this},
 limit:function(n){this.p.limit=n;return this},
 single:function(){this.p.single='one';return this},
 maybeSingle:function(){this.p.single='maybe';return this},
 then:function(ok,no){return chama('q',this.p).then(function(r){return{data:r.data?r.data.data:null,error:r.error}}).then(ok,no)}};
var auth={
 async getSession(){var s=ler();return{data:{session:s},error:null}},
 async getUser(){var s=ler();return{data:{user:s?s.user:null},error:null}},
 onAuthStateChange:function(f){ouvintes.push(f);if(REC)setTimeout(function(){try{f('PASSWORD_RECOVERY',null)}catch(e){}},0);else{var s=ler();setTimeout(function(){try{f('INITIAL_SESSION',s)}catch(e){}},0)}return{data:{subscription:{unsubscribe:function(){var i=ouvintes.indexOf(f);if(i>=0)ouvintes.splice(i,1)}}}}},
 async signUp(a){var o=a.options||{};var r=await chama('signup',{email:a.email,password:a.password,data:o.data,captchaToken:o.captchaToken,redirectTo:o.emailRedirectTo});return{data:r.data?{user:r.data.user,session:null}:null,error:r.error}},
 async signInWithPassword(a){var r=await chama('signin',{email:a.email,password:a.password},{semLogout:1});if(r.error)return{data:null,error:r.error};gravar(r.data.session);emite('SIGNED_IN',r.data.session);return{data:{session:r.data.session,user:r.data.session.user},error:null}},
 async signOut(){var r=await chama('signout',{},{semLogout:1});gravar(null);emite('SIGNED_OUT');return{error:null}},
 async resend(a){var o=a.options||{};var r=await chama('resend',{email:a.email,redirectTo:o.emailRedirectTo});return{data:r.data,error:r.error}},
 async resetPasswordForEmail(e,o){var r=await chama('recover',{email:e,redirectTo:o&&o.redirectTo});return{data:r.data,error:r.error}},
 async updateUser(a){
  if(a&&a.password){var r=await chama('setpass',REC?{recovery:REC,password:a.password}:{password:a.password});if(r.error)return{data:null,error:r.error};
   if(REC){REC=null;try{sessionStorage.removeItem('pne_rec')}catch(e){}if(r.data.session){gravar(r.data.session);emite('SIGNED_IN',r.data.session)}}
   var s=ler();return{data:{user:s&&s.user},error:null}}
  return{data:null,error:{message:'Nada para atualizar.'}}}};
var client={auth:auth,
 from:function(t){return new Q(t)},
 rpc:function(fn,args){return chama('rpc',{fn:fn,args:args||{}}).then(function(r){return{data:r.data?r.data.data:null,error:r.error}})}};
window.supabase={createClient:function(){return client}};
window.PNE_API=chama;
})();
