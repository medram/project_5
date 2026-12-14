#!/usr/bin/env node
'use strict';

const fs = require('node:fs');
const path = require('node:path');

const [rootArgument, outputArgument] = process.argv.slice(2);
if (!rootArgument || !outputArgument) {
    console.error('Usage: node scripts/collect-release-notices.cjs <project-root> <output-file>');
    process.exit(2);
}

const root = path.resolve(rootArgument);
const output = path.resolve(outputArgument);
const licenseFile = path.join(root, 'public/build/licenses.json');
if (!fs.existsSync(licenseFile)) {
    console.error(`Missing ${licenseFile}. Run the production build first so it emits public/build/licenses.json.`);
    process.exit(1);
}

const license = JSON.parse(fs.readFileSync(licenseFile, 'utf8'));
const mit = (name) => {
    const dir = path.join(root, 'node_modules', name);
    if (!fs.existsSync(dir)) return null;
    const file = fs.readdirSync(dir).find((entry) => /^(license|licence|copying)/i.test(entry));
    return file ? fs.readFileSync(path.join(dir, file), 'utf8').trim() : null;
};
const body = (name) => mit(name)?.split('\n').slice(5).join('\n') ?? '';
const fallback = {
    '@laravel/passkeys': fs.readFileSync(path.join(root, 'vendor/laravel/fortify/LICENSE.md'), 'utf8')
        .replace('Taylor Otwell', 'Laravel'),
    'react-path-tooltip': `MIT License\n\nCopyright (c) 2020 yanivam\n\n${body('react-svg-worldmap')}`,
    'react-remove-scroll-bar': `MIT License\n\nCopyright (c) 2025 Anton Korzunov <thekashey@gmail.com>\n\n${body('react-svg-worldmap')}`,
    'react-svg-worldmap': `MIT License\n\nCopyright (c) 2020 yanivam\n\n${body('react-svg-worldmap')}`,
};
const d3 = path.join(root, 'node_modules/victory-vendor/lib-vendor');
fallback['victory-vendor'] = fs.readdirSync(d3)
    .filter((name) => fs.existsSync(path.join(d3, name, 'LICENSE')))
    .map((name) => `### ${name}\n\n${fs.readFileSync(path.join(d3, name, 'LICENSE'), 'utf8').trim()}`)
    .join('\n\n');

const sections = license.map((entry) => {
    const text = entry.text || fallback[entry.name] || '';
    if (!text) throw new Error(`No notice available for ${entry.name}@${entry.version}`);
    return `## ${entry.name} ${entry.version}${entry.identifier ? ` (${entry.identifier})` : ''}\n\n${text}`;
});
const flags = fs.readFileSync(path.join(root, 'node_modules/flag-icons/LICENSE'), 'utf8').trim();
fs.writeFileSync(output, `# Third-party notices

Bundled browser dependencies are reproduced below from their packages. The map's locally bundled geometry derives from Natural Earth Admin 0 Countries; its neutrality policy is documented at https://github.com/yanivam/react-svg-worldmap/blob/main/docs/map-data-policy.md.

${sections.join('\n\n')}

## flag-icons 7.6.0 (MIT)

${flags}
`);
console.log(`Wrote ${sections.length + 1} notices to ${output}`);
