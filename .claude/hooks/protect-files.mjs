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

const absolute = String(input?.tool_input?.file_path ?? '').replaceAll('\\', '/');
if (!absolute) process.exit(0);

// Match against the path inside the project, so a parent folder that happens
// to be called "build" does not trigger the build/ rule.
const root = String(process.env.CLAUDE_PROJECT_DIR ?? '').replaceAll('\\', '/').replace(/\/$/, '');
const file = root && absolute.toLowerCase().startsWith(root.toLowerCase() + '/')
    ? absolute.slice(root.length + 1)
    : absolute;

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

if (/(^|\/)\.env(\.(?!example$|sample$|dist$)[^/]*)?$/.test(file)) {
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
