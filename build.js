import {buildGeneral} from 'espo-extension-tools';
import AdmZip from 'adm-zip';
import fs from 'node:fs';

const startedAt = Date.now();

buildGeneral();

// espo-extension-tools writes manifest.json itself and copies only a fixed list of keys.
// EspoCRM reads "checkVersionUrl" from the manifest at install and uses it to check for new
// versions (Administration shows a notification). So add the key from extension.json to the
// manifest in the built ZIP. "beforeExit" runs after the ZIP is written; it does not run when
// the build fails, because then the process stops with an error.
if (process.argv.includes('--extension')) {
    process.once('beforeExit', () => {
        const extension = JSON.parse(fs.readFileSync('extension.json', 'utf8'));
        const zipPath = getZipPath(extension);

        try {
            addCheckVersionUrl(extension, zipPath);
        } catch (e) {
            console.error(`Could not add checkVersionUrl to the manifest: ${e.message}`);
            // Do not leave a ZIP that looks complete but never checks for updates.
            fs.rmSync(zipPath, {force: true});
            process.exitCode = 1;
        }
    });
}

// The same file name as espo-extension-tools builds: McPwa -> build/mc-pwa-<version>.zip
function getZipPath(extension) {
    const packageFile = fs.existsSync('test-package.json') ? 'test-package.json' : 'package.json';
    const version = JSON.parse(fs.readFileSync(packageFile, 'utf8')).version;
    const packageName = (extension.packageName ?? extension.module)
        .replace(/([a-z])([A-Z])/g, '$1-$2')
        .toLowerCase();

    return `build/${packageName}-${version}.zip`;
}

function addCheckVersionUrl(extension, zipPath) {
    const url = extension.checkVersionUrl;

    if (!url) {
        console.log('Manifest: no checkVersionUrl, EspoCRM will not check this extension for new versions.');

        return;
    }

    if (typeof url !== 'string' || !url.startsWith('https://')) {
        throw new Error('"checkVersionUrl" in extension.json must start with https://');
    }

    if (!fs.existsSync(zipPath)) {
        throw new Error(`${zipPath} was not found`);
    }

    if (fs.statSync(zipPath).mtimeMs < startedAt) {
        throw new Error(`${zipPath} is from an earlier build`);
    }

    const zip = new AdmZip(zipPath);
    const entry = zip.getEntry('manifest.json');

    if (!entry) {
        throw new Error(`${zipPath} has no manifest.json`);
    }

    const manifest = JSON.parse(entry.getData().toString('utf8'));
    manifest.checkVersionUrl = url;

    zip.updateFile(entry, Buffer.from(JSON.stringify(manifest, null, 4)));
    zip.writeZip(zipPath);

    const written = JSON.parse(new AdmZip(zipPath).readAsText('manifest.json'));

    if (written.checkVersionUrl !== url) {
        throw new Error('checkVersionUrl is not in the written manifest');
    }

    console.log(`Manifest: checkVersionUrl ${url}`);
}
