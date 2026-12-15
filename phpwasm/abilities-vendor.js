// Vendors the WordPress core files the Abilities bridge harness runs on into
// phpwasm/wp-core-7.1.3/, verbatim, from a local WordPress install.
//
//   node abilities-vendor.js [path-to-wp-includes]
//
// Copies abilities-api.php, abilities-api/*.php and class-wp-filter-sentinel.php
// as they are, and writes rest-schema.php: the dependency closure of
// rest_validate_value_from_schema() (which WP_Ability::validate_input() and
// validate_output() call), each function verbatim with its docblock and
// wrapped in function_exists() so the harness stubs win where they define one.
// Prints a sha256 per file so a re-vendor can be compared.
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const SRC = (process.argv[2] || '').replace(/\\/g, '/');
if (!SRC) {
  console.log('Usage: node abilities-vendor.js <path-to-wp-includes>');
  process.exit(1);
}
const OUT = path.join(__dirname, 'wp-core-7.1.3');
const NL = String.fromCharCode(10);

const version = (fs.readFileSync(path.join(SRC, 'version.php'), 'utf8').match(/\$wp_version = '([^']+)'/) || [])[1];
if (version !== '7.1.3') {
  console.log('expected WordPress 7.1.3 at ' + SRC + ', found ' + version + '; refusing to overwrite wp-core-7.1.3/');
  process.exit(1);
}

fs.mkdirSync(path.join(OUT, 'abilities-api'), { recursive: true });
const copies = ['abilities-api.php', 'class-wp-filter-sentinel.php'].concat(
  fs.readdirSync(path.join(SRC, 'abilities-api')).filter((f) => f.endsWith('.php')).map((f) => 'abilities-api/' + f)
);
for (const rel of copies) fs.copyFileSync(path.join(SRC, rel), path.join(OUT, rel));

const srcs = {};
for (const f of ['rest-api.php', 'functions.php', 'formatting.php']) srcs[f] = fs.readFileSync(path.join(SRC, f), 'utf8');

function extract(src, name) {
  const idx = src.search(new RegExp('\\nfunction ' + name + '\\s*\\('));
  if (idx < 0) return null;
  let start = idx + 1;
  const before = src.slice(0, idx);
  const doc = before.lastIndexOf('/**');
  const docEnd = before.lastIndexOf('*/');
  if (doc >= 0 && docEnd > doc && before.slice(docEnd + 2).trim() === '') start = doc;
  let d = 0;
  let j = src.indexOf('{', idx);
  for (; j < src.length; j++) {
    const c = src[j];
    if (c === '{') d++;
    else if (c === '}') {
      d--;
      if (d === 0) break;
    } else if (c === "'" || c === '"') {
      const q = c;
      j++;
      while (j < src.length && src[j] !== q) {
        if (src[j] === '\\') j++;
        j++;
      }
    }
  }
  return src.slice(start, j + 1);
}

const want = ['rest_validate_value_from_schema'];
const done = {};
const order = [];
const missing = [];
while (want.length) {
  const n = want.shift();
  if (done[n]) continue;
  let body = null;
  let from = null;
  for (const k of Object.keys(srcs)) {
    body = extract(srcs[k], n);
    if (body) {
      from = k;
      break;
    }
  }
  done[n] = from || 'missing';
  if (!body) {
    missing.push(n);
    continue;
  }
  order.push([n, from, body]);
  const code = body.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
  for (const m of code.matchAll(/\b([a-z_][a-z0-9_]*)\s*\(/g)) {
    if (!done[m[1]] && /^(rest_|wp_|_wp_|is_email|sanitize_|absint|map_deep|_doing)/.test(m[1])) want.push(m[1]);
  }
}

const hdr = [
  '<?php',
  '/**',
  ' * Verbatim extract from WordPress 7.1.3 (wp-includes/rest-api.php, functions.php, formatting.php):',
  ' * the dependency closure of rest_validate_value_from_schema(), which WP_Ability::validate_input()',
  ' * and validate_output() call. Each function is wrapped in function_exists() so the harness stubs',
  ' * win where they already define one. Regenerate with phpwasm/abilities-vendor.js; do not hand-edit.',
  ' */',
  '',
  '',
].join(NL);
fs.writeFileSync(
  path.join(OUT, 'rest-schema.php'),
  hdr + order.map((x) => '// From wp-includes/' + x[1] + NL + "if ( ! function_exists( '" + x[0] + "' ) ) {" + NL + x[2] + NL + '}').join(NL + NL) + NL
);

console.log('extracted ' + order.length + ' functions; not in these files (stubbed or unreached): ' + missing.join(' '));
for (const rel of copies.concat(['rest-schema.php'])) {
  console.log(crypto.createHash('sha256').update(fs.readFileSync(path.join(OUT, rel))).digest('hex') + '  ' + rel);
}
