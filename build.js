import {buildGeneral} from 'espo-extension-tools';
import AdmZip from 'adm-zip';
import fs from 'node:fs';

buildGeneral();

// espo-extension-tools writes manifest.json itself and copies only a fixed list of keys.
// EspoCRM reads "checkVersionUrl" from the manifest at install and uses it to check for new
// versions (Administration shows a notification). So add the key from extension.json to the
// manifest in the built ZIP. "beforeExit" runs after the ZIP is written; it does not run when
// the build fails, because then the process stops with an error.
if (process.argv.includes('--extension')) {
    process.once('beforeExit', () => {
        try {
            addCheckVersionUrl();
        } catch (e) {
            console.error(`Could not add checkVersionUrl to the manifest: ${e.message}`);
            process.exitCode = 1;
        }
    });
}

function addCheckVersionUrl() {
    const extension = JSON.parse(fs.readFileSync('extension.json', 'utf8'));
    const url = extension.checkVersionUrl;

    if (!url) {
        return;
    }

    if (typeof url !== 'string' || !url.startsWith('https://')) {
        throw new Error('"checkVersionUrl" in extension.json must start with https://');
    }

    const version = JSON.parse(fs.readFileSync('package.json', 'utf8')).version;
    // The same file name as espo-extension-tools builds: McPwa -> mc-pwa-<version>.zip
    const packageName = (extension.packageName ?? extension.module)
        .replace(/([a-z])([A-Z])/g, '$1-$2')
        .toLowerCase();
    const zipPath = `build/${packageName}-${version}.zip`;

    if (!fs.existsSync(zipPath)) {
        throw new Error(`${zipPath} was not found`);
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
