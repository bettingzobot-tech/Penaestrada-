const C='pne-v128b';
const A=['app.html','index.html','entrar.html','cadastro.html','pne-sb.js','leitor.js?v=128b','exemplo.jpg','icon-192.png','icon-512.png','apple-touch-icon.png','manifest.webmanifest'];
self.addEventListener('install',e=>{e.waitUntil(caches.open(C).then(c=>c.addAll(A)).then(()=>self.skipWaiting()))});
self.addEventListener('activate',e=>{e.waitUntil(caches.keys().then(k=>Promise.all(k.filter(x=>x!==C).map(x=>caches.delete(x)))).then(()=>self.clients.claim()))});
self.addEventListener('fetch',e=>{const r=e.request;if(r.method!=='GET'||new URL(r.url).origin!==location.origin||new URL(r.url).pathname.indexOf('/api/')===0||r.headers.has('range')||/\.(?:mp4|webm|mov)$/i.test(new URL(r.url).pathname))return;e.respondWith(fetch(r).then(res=>{if(res.status===200){const cp=res.clone();caches.open(C).then(c=>c.put(r,cp))}return res}).catch(()=>caches.match(r).then(m=>m||(r.mode==='navigate'?caches.match('app.html'):Response.error()))))});
