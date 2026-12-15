import { readFileSync } from "node:fs";
import { spawnSync } from "node:child_process";

const files = process.argv.slice(2);
let failed = false;
for (const file of files) {
  const html = readFileSync(file, "utf8");
  const scripts = [...html.matchAll(/<script\\b[^>]*>([\\s\\S]*?)<\\/script>/gi)]
    .map(match => match[1].trim())
    .filter(Boolean);
  for (let i = 0; i < scripts.length; i++) {
    const result = spawnSync(process.execPath, ["--check", "--input-type=commonjs"], {
      input: scripts[i],
      encoding: "utf8",
    });
    if (result.status !== 0) {
      failed = true;
      process.stderr.write(file + " inline script " + (i + 1) + " failed:\\n" + result.stderr);
    }
  }
  if (!scripts.length) process.stdout.write(file + ": no inline scripts (skipped)\\n");
  else process.stdout.write(file + ": checked " + scripts.length + " inline script(s)\\n");
}
if (failed) process.exit(1);
