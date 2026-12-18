const {test}=require("node:test"),assert=require("node:assert/strict"),fs=require("node:fs"),path=require("node:path"),vm=require("node:vm");
const root=path.resolve(__dirname,"..");
test("manifest supports installable Android and Apple home-screen assets",()=>{
 const m=JSON.parse(fs.readFileSync(path.join(root,"manifest.webmanifest"),"utf8"));
 assert.equal(m.display,"standalone");assert.equal(m.scope,"./");assert.equal(m.start_url,"./");
 for(const icon of m.icons){const b=fs.readFileSync(path.join(root,icon.src));assert.equal(b.subarray(1,4).toString(),"PNG");const [w,h]=icon.sizes.split("x").map(Number);assert.equal(b.readUInt32BE(16),w);assert.equal(b.readUInt32BE(20),h)}
 assert(m.icons.some(x=>x.sizes==="192x192"&&x.purpose==="any"));
 assert(m.icons.some(x=>x.sizes==="512x512"&&x.purpose==="any"));
 assert(m.icons.some(x=>x.sizes==="512x512"&&x.purpose==="maskable"));
 const apple=fs.readFileSync(path.join(root,"icons/icon-180.png"));assert.equal(apple.readUInt32BE(16),180);assert.equal(apple.readUInt32BE(20),180);
 const html=fs.readFileSync(path.join(root,"index.html"),"utf8");assert(html.includes('rel="apple-touch-icon"'));assert(html.includes('rel="manifest"'));assert(html.includes('data-install-app'));
});
test("service worker caches only the offline page, not any API request",async()=>{
 const handlers={},put=[],fetches=[];
 const scope="https://example.test/florescer/",offline=scope+"offline.html";
 let failNetwork=false;
 const fallback={ok:true,body:"offline"};
 const context={URL,Response,fetch:async(req,opts)=>{fetches.push([req,opts]);if(failNetwork)throw Error("offline");return fallback},
 caches:{open:async()=>({put:async(url)=>put.push(url)}),keys:async()=>[],match:async url=>url===offline?fallback:undefined},
 self:{registration:{scope},location:{origin:"https://example.test"},addEventListener:(type,cb)=>{handlers[type]=cb},skipWaiting:async()=>{},clients:{claim:async()=>{}}}};
 vm.runInNewContext(fs.readFileSync(path.join(root,"sw.js"),"utf8"),context);
 let pending;
 handlers.install({waitUntil:p=>pending=p});await pending;assert.deepEqual(put,[offline]);assert.equal(fetches[0][1].credentials,"omit");
 function route(url,method="GET",mode="cors"){let response;handlers.fetch({request:{url,method,mode},respondWith:p=>response=p});return response}
 assert.equal(route(scope+"api/index.php?action=state"),undefined);
 assert.equal(route(scope+"api/index.php?action=login","POST"),undefined);
 assert.equal(route(scope+"api/index.php?action=state","GET","navigate"),undefined);
 assert.equal(route(scope+"app.js"),undefined);
 assert.equal(route("https://other.test/florescer/","GET","navigate"),undefined);
 assert.equal(await route(scope,"GET","navigate"),fallback);
 failNetwork=true;assert.equal(await route(scope+"index.html","GET","navigate"),fallback);
 assert.deepEqual(put,[offline]);
});
