"""Run against an isolated, disposable Florescer test database only."""
import json, os, urllib.request, urllib.error, http.cookiejar, uuid

BASE = os.environ.get("TEST_BASE_URL", "http://127.0.0.1:8080") + "/api/index.php?action="
def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(c, action, method="GET", data=None, csrf=None, expected=200):
    headers = {"Accept":"application/json"}
    if method != "GET":
        headers["Content-Type"]="application/json"
    if csrf:
        headers["X-CSRF-Token"]=csrf
    req=urllib.request.Request(BASE+action, data=json.dumps(data).encode() if data is not None else None, headers=headers, method=method)
    try:
        with c.open(req) as response:
            status=response.status; result=json.load(response)
    except urllib.error.HTTPError as e:
        status=e.code; result=json.load(e)
    assert status==expected, (action,status,expected,result)
    return result
a,b=client(),client()
password="long-demo-password-2026"
identity=uuid.uuid4().hex
def register(c,suffix):
    token=request(c,"session")["csrf"]
    return request(c,"register","POST",{"email":identity+suffix+"@example.test","password":password,"acknowledge":True},token)["csrf"]
csrf_a=register(a,"a")
csrf_b=register(b,"b")
assert request(client(),"state",expected=401)
state_a=request(a,"state")
assert state_a["state"]["events"]==[]
record=state_a["state"]
record["name"]="Paciente fictícia A"
record["notes"]=[{"id":"demo1","date":"2026-12-18","text":"Anotação fictícia de teste"}]
request(a,"state","PUT",{"state":record,"revision":state_a["revision"]},expected=403)
saved=request(a,"state","PUT",{"state":record,"revision":state_a["revision"]},csrf_a)
assert saved["revision"]==state_a["revision"]+1
assert request(a,"state")["state"]["notes"]==record["notes"]
assert request(b,"state")["state"]["notes"]==[]
request(a,"state","PUT",{"state":record,"revision":state_a["revision"]},csrf_a,409)
request(a,"logout","POST",{},csrf_a)
request(a,"state",expected=401)
csrf_a=request(a,"session")["csrf"]
request(a,"login","POST",{"email":identity+"a@example.test","password":"invalid"},csrf_a,401)
csrf_a=request(a,"login","POST",{"email":identity+"a@example.test","password":password},csrf_a)["csrf"]
assert request(a,"state")["state"]["name"]=="Paciente fictícia A"
request(a,"delete-account","POST",{"password":password},csrf_a)
request(a,"state",expected=401)
request(b,"delete-account","POST",{"password":password},csrf_b)
print("OK: cadastro, CSRF, isolamento, persistência, conflito, login, logout e exclusão")
