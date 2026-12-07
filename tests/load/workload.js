import http from 'k6/http';
import { check, fail, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';
import { writeReport } from './report.js';

// This scenario only connects to the API named "api" on the disposable Compose network.
const base = 'http://api:8080/api/v1/';
const mode = __ENV.CCS_SCENARIO || 'smoke';
const vus = Number(__ENV.CCS_VUS || 1);
const seconds = Number(__ENV.CCS_SECONDS || (mode === 'soak' ? 3600 : 10));
const size = Number(__ENV.CCS_BYTES || 1024);
const writePercent = Number(__ENV.CCS_WRITE_PERCENT || 5);
const clientCount = Number(__ENV.CCS_CLIENTS || 0);
const report = __ENV.CCS_REPORT || mode;
if (!/^[a-z0-9-]{1,60}$/.test(report)) throw new Error('Invalid report filename');
if (!['smoke','read','mixed','soak','contention','write'].includes(mode) ||
    !Number.isInteger(vus) || vus < 1 || vus > 1000 || !Number.isInteger(seconds) || seconds < 1 ||
    seconds > (mode === 'soak' ? 86400 : 14400) ||
    !Number.isInteger(size) || size < 1 || size > 1048576 || ![5,20].includes(writePercent) ||
    !Number.isInteger(clientCount) || clientCount < 0 || clientCount > 20) {
    throw new Error('Invalid bounded workload parameters');
}
const accepted = new Counter('ccs_writes_accepted');
const committed = new Counter('ccs_writes_committed');
const conflicts = new Counter('ccs_version_conflicts');
const acceptance = new Trend('ccs_accept_ms', true);
const completion = new Trend('ccs_commit_ms', true);
export const options = {
    vus, duration: seconds + 's', setupTimeout: '90s',
    thresholds: { checks: ['rate==1'] },
    summaryTrendStats: ['avg','p(50)','p(95)','p(99)','max'],
};
function params(token, route) {
    const headers = { 'Content-Type': 'application/json' };
    if (token) headers.Authorization = 'Bearer ' + token;
    return { headers, tags: { name: route }, timeout: '10s' };
}
function post(route, body, token) {
    return http.post(base + route, JSON.stringify(body), params(token, route));
}
function checked(response, status, label) {
    if (!check(response, { [label]: r => r.status === status })) fail(label);
    return response.json();
}
function recordFailure(label) {
    check(false, { [label]: value => value });
    fail(label);
}
function login(identity) {
    return checked(post('auth/token', identity), 200, 'token exchange').accessToken;
}
function create() {
    const registry = {};
    for (let i=0; i<clientCount; i++) registry['client-'+i] = { clientIndex:i };
    const res = checked(post('put', {configuration:{payload:'x'.repeat(size), n:1, clientIds:registry}}), 202, 'registration accepted');
    const identity = { appId: res.appId, ownerId: res.ownerId, credential: res.ownerCredential };
    for (let i=0; i<100; i++) {
        const status = post('operations/' + res.operationId + '/lookup', identity);
        if (status.status === 200 && status.json('status') === 'completed') {
            return {identity, token:login(identity), expires:Date.now()+600000};
        }
        sleep(0.1);
    }
    recordFailure('registration did not commit');
}
export function setup() { return create(); }
let token, expires = 0, privateApp;
export default function (shared) {
    if (mode === 'write' && !privateApp) privateApp = create();
    const app = privateApp || shared;
    if (!token) {
        token = app.token;
        expires = app.expires;
    }
    if (Date.now() >= expires) {
        token = login(app.identity);
        expires = Date.now() + 600000;
    }
    const appId = app.identity.appId;
    const selection = [{}, {path:'/n'}, {paths:['/n','/payload']}][__ITER % 3];
    const client = clientCount && __ITER % 2 ? {mode:'resolved',clientId:'client-'+(__ITER % clientCount)} : {};
    const view = checked(post('get', {appId, ...selection, ...client}, token), 200, 'authorized GET');
    const marker = selection.path ? view.configuration : selection.paths ? view.configuration['/n'] : view.configuration.n;
    if (!check(view, {'consistent envelope': v => v.appId === appId && v.version === marker && v.errors.length === 0})) fail('invalid read');
    if (['write','smoke','contention'].includes(mode) || (['mixed','soak'].includes(mode) && Math.random()*100 < writePercent)) {
        const start = Date.now();
        const res = checked(post('put', {appId, expectedVersion:view.version, writeMode:'partial', configuration:{n:view.version+1}}, token), 202, 'update accepted');
        accepted.add(1);
        acceptance.add(Date.now()-start);
        for (let i=0; i<200; i++) {
            const out = checked(http.get(base + 'operations/' + res.operationId, params(token,'status')), 200, 'operation status');
            if (out.status === 'completed') {
                if (!check(out, {'single version advance': v => v.version === view.version+1})) fail('wrong commit');
                committed.add(1);
                completion.add(Date.now()-start);
                return;
            }
            if (out.status === 'conflict' && ['contention','mixed','smoke','soak'].includes(mode)) {
                conflicts.add(1);
                return;
            }
            if (out.status === 'failed') recordFailure('worker failed');
            sleep(0.05);
        }
        recordFailure('accepted update did not finish');
    }
    if (mode === 'soak') sleep(0.25);
}
export function handleSummary(data) {
    return writeReport(data, report, mode);
}
