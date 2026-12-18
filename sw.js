"use strict";
// Cache apenas um documento público e neutro para queda de conexão.
// API, autenticação, registros, páginas autenticadas e scripts nunca são gravados no Cache Storage.
const CACHE_PREFIX="florescer-offline:"+self.registration.scope+":";
const CACHE_NAME=CACHE_PREFIX+"v1";
const fallbackURL=new URL("offline.html",self.registration.scope).href;
const scopedPath=new URL(self.registration.scope).pathname;
self.addEventListener("install",event=>{
  event.waitUntil((async()=>{
    const cache=await caches.open(CACHE_NAME);
    const response=await fetch(fallbackURL,{cache:"no-store",credentials:"omit"});
    if(!response.ok)throw new Error("Offline fallback unavailable");
    await cache.put(fallbackURL,response);
    await self.skipWaiting();
  })());
});
self.addEventListener("activate",event=>{
  event.waitUntil((async()=>{
    for(const key of await caches.keys())if(key.startsWith(CACHE_PREFIX)&&key!==CACHE_NAME)await caches.delete(key);
    await self.clients.claim();
  })());
});
self.addEventListener("fetch",event=>{
  const {request}=event,url=new URL(request.url);
  // Não interceptar requisições clínicas, autenticação, recursos de API ou outras rotas.
  if(request.method!=="GET"||request.mode!=="navigate"||url.origin!==self.location.origin||
      (url.pathname!==scopedPath&&url.pathname!==scopedPath+"index.html"))return;
  event.respondWith((async()=>{
    try{return await fetch(request,{cache:"no-store"})}
    catch{
      const offline=await caches.match(fallbackURL,{cacheName:CACHE_NAME});
      return offline||new Response("Florescer: conecte-se à internet para acessar sua jornada.",{status:503,headers:{"Content-Type":"text/plain; charset=utf-8","Cache-Control":"no-store"}});
    }
  })());
});
