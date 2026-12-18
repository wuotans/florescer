"""End-to-end tests against a disposable MySQL database (no real data)."""
import json, os, urllib.request, urllib.error, http.cookiejar, uuid, subprocess, re
BASE=os.environ.get("TEST_BASE_URL","http://127.0.0.1:8080")+"/api/index.php?action="
def client(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(c,action,method="GET",data=None,csrf=None,expected=200):
    headers={"Accept":"application/json"}
    if method!="GET": headers["Content-Type"]="application/json"
    if csrf: headers["X-CSRF-Token"]=csrf
    req=urllib.request.Request(BASE+action,data=json.dumps(data).encode() if data is not None else None,headers=headers,method=method)
    try:
        with c.open(req) as resp: status=resp.status;result=json.load(resp)
    except urllib.error.HTTPError as e: status=e.code;result=json.load(e)
    assert status==expected,(action,status,expected,result)
    return result
def login(c,email,password):
    token=request(c,"session")["csrf"]
    return request(c,"login","POST",{"email":email,"password":password},token)
def change(c,info,password,new):
    return request(c,"change-password","POST",{"current_password":password,"new_password":new},info["csrf"])
identity=uuid.uuid4().hex
def clinic(suffix):
    email=identity+suffix+"@example.test"
    out=subprocess.check_output(["php","tools/create-clinic.php","Clínica fictícia "+suffix,email],text=True)
    pw=re.search(r"Senha temporária \(exibida uma vez\): ([a-f0-9]+)",out).group(1)
    c=client();info=login(c,email,pw)
    assert info["role"]=="clinic" and info["must_change_password"]
    request(c,"clinic-patients",expected=403)
    info=change(c,info,pw,"clinic-test-password-2026-"+suffix)
    assert not info["must_change_password"]
    return c,info["csrf"]
a,ca=clinic("a");b,cb=clinic("b")
email=identity+"patient@example.test"
request(client(),"register","POST",{},expected=403)
created=request(a,"clinic-create-patient","POST",{"name":"Paciente fictícia","email":email},ca,201)
pid=created["id"];pw=created["temporary_password"];endpoint="clinic-plan&patient_id="+str(pid)
assert len(request(a,"clinic-patients")["patients"])==1
assert request(b,"clinic-patients")["patients"]==[]
request(b,endpoint,expected=404)
request(a,"state",expected=403)
patient=client();info=login(patient,email,pw);assert info["role"]=="patient" and info["must_change_password"]
request(patient,"state",expected=403)
cp=change(patient,info,pw,"patient-test-password-2026")["csrf"]
request(patient,"clinic-patients",expected=403)
request(patient,endpoint,expected=403)
plan=request(a,endpoint);p=plan["plan"];assert "notes" not in p and "moods" not in p and not p["planAssigned"]
p.update(planAssigned=True,stage=2,journeyStart="2026-12-10",stageStart="2026-12-18",clinicNote="Orientação fictícia")
p["events"]=[{"id":"us1","title":"Ultrassom fictício","type":"Ultrassom","date":"2026-12-20","time":"09:30","details":"Local fictício","done":False}]
p["meds"]=[{"id":"med1","name":"Medicamento de teste","details":"Orientação fictícia","time":"18:00","start":"2026-12-18","end":"2026-12-22","taken":[]}]
request(b,endpoint,"PUT",{"plan":p,"revision":plan["revision"]},cb,404)
request(patient,endpoint,"PUT",{"plan":p,"revision":plan["revision"]},cp,403)
request(a,endpoint,"PUT",{"plan":p,"revision":plan["revision"]},ca)
s=request(patient,"state");assert s["state"]["stage"]==2 and s["state"]["meds"][0]["name"]=="Medicamento de teste"
record=s["state"];record["stage"]=3
request(patient,"state","PUT",{"state":record,"revision":s["revision"]},cp,403)
record["stage"]=2;record["meds"][0]["details"]="Alteração indevida"
request(patient,"state","PUT",{"state":record,"revision":s["revision"]},cp,403)
record["meds"][0]["details"]="Orientação fictícia";record["events"][0]["time"]="12:00"
request(patient,"state","PUT",{"state":record,"revision":s["revision"]},cp,403)
record["events"][0]["time"]="09:30";record["events"][0]["done"]=True;record["meds"][0]["taken"]=["2026-12-18"];record["notes"]=[{"id":"n1","date":"2026-12-18","text":"Diário privado"}]
request(patient,"state","PUT",{"state":record,"revision":s["revision"]},expected=403)
request(patient,"state","PUT",{"state":record,"revision":s["revision"]},cp)
request(patient,"state","PUT",{"state":record,"revision":s["revision"]},cp,409)
latest=request(a,endpoint);assert "notes" not in latest["plan"] and "moods" not in latest["plan"]
assert latest["plan"]["events"][0]["done"] and latest["plan"]["meds"][0]["taken"]==["2026-12-18"]
latest["plan"]["stage"]=3;latest["plan"]["events"][0]["time"]="10:30"
request(a,endpoint,"PUT",{"plan":latest["plan"],"revision":latest["revision"]},ca)
updated=request(patient,"state")["state"]
assert updated["stage"]==3 and updated["events"][0]["time"]=="10:30" and not updated["events"][0]["done"]
assert updated["meds"][0]["taken"]==["2026-12-18"] and updated["notes"][0]["text"]=="Diário privado"
request(patient,"delete-account","POST",{},cp,403)
request(patient,"logout","POST",{},cp)
request(patient,"state",expected=401)
print("OK: cadastro pela clínica, senha inicial, papéis, isolamento interclínicas, plano publicado, proteção contra edição pela paciente, diário privado, confirmações, CSRF, concorrência e logout")
