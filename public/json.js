// Keep the original spelling of numbers that JavaScript cannot round-trip.
class Literal {
  constructor(text) { this.text = text; }
}

export function parse(source) {
  JSON.parse(source);
  const tokens = source.match(/"(?:\\.|[^"\\])*"|[^\s{}\[\],:"]+|[{}\[\],:]/gs);
  let pos = 0;
  function value(depth) {
    if (depth > 256) throw new Error("JSON nesting exceeds 256 levels.");
    const token = tokens[pos++];
    if (token === "{") {
      const object = Object.create(null);
      while (tokens[pos] !== "}") {
        const key = JSON.parse(tokens[pos++]);
        if (Object.hasOwn(object, key)) throw new Error("Duplicate JSON member: " + key);
        pos++;
        object[key] = value(depth + 1);
        if (tokens[pos] === ",") pos++;
      }
      pos++;
      return object;
    }
    if (token === "[") {
      const array = [];
      while (tokens[pos] !== "]") {
        array.push(value(depth + 1));
        if (tokens[pos] === ",") pos++;
      }
      pos++;
      return array;
    }
    const decoded = JSON.parse(token);
    return typeof decoded === "number" && JSON.stringify(decoded) !== token ? new Literal(token) : decoded;
  }
  return value(0);
}

export function format(value, depth = 0) {
  if (value instanceof Literal) return value.text;
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  const array = Array.isArray(value);
  const entries = array ? value.map(item => format(item, depth + 1))
    : Object.keys(value).sort().map(key => JSON.stringify(key) + ": " + format(value[key], depth + 1));
  const contents = entries.length ? "\n" + "  ".repeat(depth + 1) +
    entries.join(",\n" + "  ".repeat(depth + 1)) + "\n" + "  ".repeat(depth) : "";
  return (array ? "[" : "{") + contents + (array ? "]" : "}");
}

export function object(value) {
  return value !== null && typeof value === "object" && !Array.isArray(value) && !(value instanceof Literal);
}
