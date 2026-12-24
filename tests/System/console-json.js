import {format, parse} from "../../public/json.js";

export function setup() {
  const source = '{"z":[{"y":true,"a":0},3,1],"2":1,"10":2,"a":{"__proto__":{"z":1},"n":100000000000000000001,"tiny":1e-999}}';
  const presented = format(parse(source));
  const expected = [
    '{','  "10": 2,','  "2": 1,','  "a": {','    "__proto__": {','      "z": 1','    },',
    '    "n": 100000000000000000001,','    "tiny": 1e-999','  },','  "z": [','    {',
    '      "a": 0,','      "y": true','    },','    3,','    1','  ]','}'
  ].join('\n');
  if (presented !== expected || format(parse(presented)) !== expected) throw new Error('JSON presentation changed a value or its ordering');
  for (const invalid of ['{"a":1,"\\u0061":2}', '[0,]']) {
    let rejected = false;
    try { parse(invalid); } catch { rejected = true; }
    if (!rejected) throw new Error('Ambiguous or malformed input was accepted');
  }
}

export default function () {}
