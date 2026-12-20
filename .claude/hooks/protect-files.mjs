// PreToolUse hook: ask before editing files that are risky to change by accident.
// .env files are blocked outright. Lock files, the release workflow and
// build output need an explicit "yes" from the user.
import { readFileSync } from 'node:fs';

let input = {};
try {
    input = JSON.parse(readFileSync(0, 'utf8'));
} catch {
    process.exit(0);
}

const file = String(input?.tool_input?.file_path ?? '').replaceAll('\\', '/');
if (!file) process.exit(0);

const respond = (decision, reason) => {
    process.stdout.write(JSON.stringify({
        hookSpecificOutput: {
            hookEventName: 'PreToolUse',
            permissionDecision: decision,
            permissionDecisionReason: reason,
        },
    }));
    process.exit(0);
};

if (/(^|\/)\.env(\.[^/]*)?$/.test(file)) {
    respond('deny', 'Editing .env files is blocked: they hold local passwords.');
}

if (/(^|\/)(package-lock\.json|composer\.lock)$/.test(file)) {
    respond('ask', 'Lock files should change only through npm or composer, not by hand.');
}

if (/(^|\/)\.github\/workflows\/release\.yml$/.test(file)) {
    respond('ask', 'release.yml publishes releases and is shared by all MC repositories. Change it only on purpose.');
}

if (/(^|\/)build\//.test(file)) {
    respond('ask', 'build/ is generated output. Change the sources and rebuild instead.');
}
