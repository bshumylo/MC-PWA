// PostToolUse hook: run `php -l` on an edited PHP file and report syntax errors
// to Claude right away. Silent when PHP is not installed or the file is fine.
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';

let input = {};
try {
    input = JSON.parse(readFileSync(0, 'utf8'));
} catch {
    process.exit(0);
}

const file = String(input?.tool_input?.file_path ?? '');
if (!file.endsWith('.php') || !existsSync(file)) process.exit(0);

const result = spawnSync('php', ['-l', file], { encoding: 'utf8' });
if (result.error || result.status === 0) process.exit(0);

process.stderr.write(`PHP syntax error in ${file}:\n${result.stdout}${result.stderr}`);
process.exit(2);
