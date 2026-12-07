import {handleSummary as workload} from './workload.js';
import {handleSummary as races} from './races.js';

export const options = {vus: 1, iterations: 1};

// Exercise the real entry points with private data in both expected and unexpected locations.
// Run during initialization so a failed assertion makes k6 exit nonzero.
const marker = 'ccs-report-private-canary';
const fixture = {
    setup_data: {identity: {credential: marker}, token: marker},
    options: {secret: marker}, state: {testRunDurationMs: 325, privateField: marker},
    root_group: {checks: [{name: 'authorized GET', passes: 2, fails: 1, path: marker},
        {name: marker, passes: 1, fails: 0}]},
    metrics: {
        iterations: {values: {count: 3, privateField: marker}},
        checks: {values: {passes: 2, fails: 1, rate: 2 / 3}, thresholds: {'rate==1': {ok: false}}},
        http_req_duration: {values: {'p(95)': 45, 'p(99)': marker}},
        [marker]: {values: {count: 17}},
    },
};
for (const [reporter, filename] of [[workload, 'smoke'], [races, 'races']]) {
    const output = reporter(fixture);
    const report = JSON.parse(output['/results/' + filename + '.json']);
    const consoleSummary = JSON.parse(output.stdout);
    const totals = filename === 'smoke' ? consoleSummary.checks : consoleSummary;
    if (JSON.stringify(output).includes(marker) || report.state.testRunDurationMs !== 325 ||
        report.metrics.iterations.values.count !== 3 || report.metrics.http_req_duration.values['p(95)'] !== 45 ||
        report.metrics.checks.thresholds['rate==1'].ok !== false || report.root_group.checks.length !== 1 ||
        report.root_group.checks[0].fails !== 1 || totals.passes !== 2) {
        throw new Error('A k6 reporter failed the aggregate-only output contract.');
    }
}
export default function () {}
