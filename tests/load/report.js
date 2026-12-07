// k6 summary objects also contain the return value of setup(), including login credentials.
// Publish only named aggregate measurements produced by the CCS workloads.
const metricNames = [
    'checks', 'iterations', 'iteration_duration', 'vus', 'vus_max', 'data_received', 'data_sent',
    'http_reqs', 'http_req_failed', 'http_req_duration', 'http_req_duration{expected_response:true}',
    'http_req_blocked', 'http_req_connecting', 'http_req_tls_handshaking', 'http_req_sending',
    'http_req_waiting', 'http_req_receiving', 'ccs_accept_ms', 'ccs_commit_ms',
    'ccs_writes_accepted', 'ccs_writes_committed', 'ccs_version_conflicts',
];
const statistics = ['count', 'rate', 'passes', 'fails', 'value', 'min', 'max', 'avg', 'med',
    'p(50)', 'p(90)', 'p(95)', 'p(99)'];
const checkNames = new Set([
    'registration accepted', 'registration did not commit', 'registration committed', 'token exchange',
    'authorized GET', 'consistent envelope', 'update accepted', 'operation status', 'single version advance',
    'worker failed', 'accepted update did not finish', 'owner can authenticate', '100 competing writes accepted',
    'operation remains visible', 'one winner and 99 conflicts',
]);
for (const n of [2, 10, 100]) {
    for (const label of ['all duplicate requests accepted', 'single registration', 'single bootstrap credential']) {
        checkNames.add(label + ' at ' + n);
    }
}

function numericFields(source, names) {
    const out = {};
    for (const name of names) {
        if (Number.isFinite(source?.[name])) out[name] = source[name];
    }
    return out;
}

export function writeReport(data, name, scenario) {
    const metrics = {};
    for (const key of metricNames) {
        const metric = data.metrics[key];
        if (!metric) continue;
        metrics[key] = {values: numericFields(metric.values, statistics)};
        const ok = metric.thresholds?.['rate==1']?.ok;
        if (key === 'checks' && typeof ok === 'boolean') metrics[key].thresholds = {'rate==1': {ok}};
    }
    const checks = (data.root_group?.checks || []).filter(check => checkNames.has(check.name))
        .map(check => ({name: check.name, ...numericFields(check, ['passes', 'fails'])}));
    const report = {state: numericFields(data.state, ['testRunDurationMs']), metrics, root_group: {checks}};
    const totals = metrics.checks?.values;
    const consoleSummary = scenario ? {scenario, iterations: metrics.iterations?.values.count, checks: totals} : totals;
    return {
        ['/results/' + name + '.json']: JSON.stringify(report, null, 2),
        stdout: JSON.stringify(consoleSummary || {}) + '\n',
    };
}
