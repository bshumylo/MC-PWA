# MC PWA

EspoCRM extension: installable app and push notifications for EspoCRM. Built on the official EspoCRM ext-template.
These instructions are for all AI agents. Do not add a `CLAUDE.md`: Claude Code would then stop reading this file.

## Layout

- `src/files/custom/Espo/Modules/McPwa`: backend (PHP, metadata, translations).
- `src/files/client/custom/modules/mc-pwa`: frontend.
- `extension.json`: name, version and supported EspoCRM versions.
- `tests`: tests.

## Build and test

- `npm ci --ignore-scripts --allow-git=all`: install the build tools. Do not change the global npm settings.
- `node build --extension`: build the installable ZIP into `build/`.
- PHP lint, PHPStan and PHPUnit run in GitHub Actions (`.github/workflows/ci.yml`) for PHP 8.3, 8.4 and 8.5.
- `tests/manual-checklist.md`: manual checks, including push in a real browser.

## Code rules

- Support PHP 8.3 and EspoCRM 10.0.0 or later. Do not raise these limits without approval.
- Use the standard EspoCRM extension points. Do not change core files.
- Check access rights (ACL) on the server, including field-level access. Hiding something in the UI is not protection.
- Update the English and Ukrainian texts together.

## Releases

A push to `main` that changes the version in `extension.json` publishes a release automatically.

- `extension.json` and `package.json` must have the same version.
- Finish all checks before the version change is merged: the merge is the release.
- A successful build does not prove that the extension works. Install the ZIP on a test instance, test the change and check the logs.

## Safety

- Never push to `main` directly. Branch protection requires a pull request.
- Work on a short branch from the latest `main`: `feature/<short-name>` for new features, `fix/<short-name>` for bug fixes, `docs/<short-name>` or `chore/<short-name>` for the rest. One branch, one purpose.
- Open a pull request to `main`, get it reviewed, then merge. Delete the branch after the merge.
- Ask the owner before you commit, merge or publish a release.
- Never force-push to `main`, and never move or delete release tags.
- Never commit `.env` files, passwords, tokens or customer data.
- Never test on a production CRM.
