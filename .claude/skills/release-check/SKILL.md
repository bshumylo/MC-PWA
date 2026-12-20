---
name: release-check
description: Check that the repository is ready for a release before the version is raised. Run it before changing the version in extension.json.
disable-model-invocation: true
---

A push to `main` that changes the version in `extension.json` publishes a release automatically, so check everything first. Only report; change nothing unless the user asks.

1. Read the version in `extension.json` and in `package.json`. They must be equal. The new version must be higher than the latest tag (`git tag --sort=-v:refname | head -1`) and the release must not exist yet.
2. If `CHANGELOG.md` exists, it must have an entry for the new version.
3. The working tree must be clean and the branch must be a `feature/...`, `fix/...` or similar branch, never `main`.
4. Run the checks that exist in `package.json` scripts: `npm run i18n-check`, `npm run ui-tests`. Run `vendor/bin/phpstan` and `vendor/bin/phpunit` if `vendor/` is installed; otherwise say that CI will run them.
5. Run `node build --extension` and confirm a ZIP named `<repo-name-in-lower-case>-<version>.zip` (or the template's `packageName` form) appears in `build/`.
6. Compare language folders under `src/files/custom/Espo/Modules/*/Resources/i18n/`: every key in `en_US` must exist in `uk_UA`.

Finish with a short list: passed, failed, and skipped (with the reason).
