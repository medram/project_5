# Third-party notices

LinkPilot is built on the Laravel + React starter stack. Composer packages carry their own license files in `vendor/` and are redistributed under those licenses; run `composer licenses` in the delivered application to list the installed set with each license identifier.

Bundled browser dependencies and bundled assets are listed below. The release script writes the full dependency notices from the build's `public/build/licenses.json`, the shipped package notices and the local flag set. When dependencies change, regenerate the notice source with `node scripts/collect-release-notices.cjs <project-root> <output-file>` before packaging.

## Included texts

- `THIRD_PARTY_NOTICES.txt` — the full browser dependency notices reproduced from their packages.
- `MAP_DATA_POLICY.md` — the world map data policy and source attribution.

The application source remains under the MIT license declared in `composer.json`.
