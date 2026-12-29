// A browser drops a whole script block over one syntax error, which no request notices.
//   node jscheck.js <page.html|script.js>...
// Prints each block that does not parse, then "checked <n>". Handler attributes are not read.
const fs = require('fs');
const vm = require('vm');

let checked = 0;
for (const file of process.argv.slice(2)) {
    const text = fs.readFileSync(file, 'utf8');
    const scripts = file.endsWith('.js') ? [text]
        : [...text.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)].map((m) => m[1]).filter((s) => s.trim());
    for (const code of scripts) {
        checked++;
        try {
            new vm.Script(code);
        } catch (e) {
            console.log(`${file.replace(/.*\//, '')}: ${e.message}`);
        }
    }
}
console.log(`checked ${checked}`);
