import http from 'k6/http';
import {check, sleep} from 'k6';
import {writeReport} from './report.js';

const api = 'http://api:8080/api/v1/';
export const options = { vus:1, iterations:1, batch:100, batchPerHost:100, thresholds:{ checks:['rate==1'] } };
const params = (token, name) => ({headers:{'Content-Type':'application/json', ...(token ? {Authorization:'Bearer '+token} : {})},tags:{name},timeout:'45s'});
function uuid() {
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=> {
        const n=Math.floor(Math.random()*16);
        return (c==='x'?n:((n&3)|8)).toString(16);
    });
}
function ok(bool,label) {
    if (!check(bool,{[label]:v=>v})) throw new Error(label);
}
function waitFor(id, identity) {
    for (let i=0;i<120;i++) {
        const r=http.post(api+'operations/'+id+'/lookup',JSON.stringify(identity),params(null,'lookup'));
        if (r.status===200 && r.json('status')==='completed') return;
        sleep(0.1);
    }
    ok(false,'registration committed');
}
export default function () {
    let identity, token;
    for (const n of [2,10,100]) {
        const key=uuid();
        const body=JSON.stringify({configuration:{n:0},idempotencyKey:key});
        const responses=http.batch(Array.from({length:n},()=>['POST',api+'put',body,params(null,'duplicate put')]));
        ok(responses.every(r=>r.status===202),'all duplicate requests accepted at '+n);
        const ops=responses.map(r=>r.json());
        ok(new Set(ops.map(o=>o.operationId)).size===1,'single registration at '+n);
        const secrets=ops.filter(o=>typeof o.ownerCredential==='string');
        ok(secrets.length===1,'single bootstrap credential at '+n);
        const op=secrets[0];
        identity={appId:op.appId,ownerId:op.ownerId,credential:op.ownerCredential};
        waitFor(op.operationId,identity);
    }
    const login=http.post(api+'auth/token',JSON.stringify(identity),params(null,'token'));
    ok(login.status===200,'owner can authenticate');
    token=login.json('accessToken');
    const writes=http.batch(Array.from({length:100},(_,n)=>['POST',api+'put',JSON.stringify({
        appId:identity.appId,expectedVersion:1,writeMode:'partial',configuration:{n}
    }),params(token,'competing put')]));
    ok(writes.every(r=>r.status===202),'100 competing writes accepted');
    const ids=writes.map(r=>r.json('operationId'));
    let pending=ids.slice(),complete=0,conflict=0;
    for (let i=0;i<120 && pending.length;i++) {
        sleep(0.1);
        const res=http.batch(pending.map(id=>['GET',api+'operations/'+id,null,params(token,'status')]));
        const next=[];
        res.forEach((r,j)=>{
            ok(r.status===200,'operation remains visible');
            if(r.json('status')==='completed') complete++;
            else if(r.json('status')==='conflict') conflict++;
            else next.push(pending[j]);
        });
        pending=next;
    }
    ok(complete===1 && conflict===99 && !pending.length,'one winner and 99 conflicts');
}
export function handleSummary(data) {
    return writeReport(data, 'races');
}
