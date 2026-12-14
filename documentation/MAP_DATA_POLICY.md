# Map data policy (react-svg-worldmap)

The map bundled in LinkPilot is a small-scale thematic visualization, not a legal, diplomatic or navigational boundary reference. It uses the `react-svg-worldmap` package's locally bundled country geometry.

## Source hierarchy

1. `UNSD M49` and `UNTERM` for neutral naming, codes and terminology.
2. `Natural Earth Admin 0 Countries` for the bundled small-scale geometry.
3. The package's overrides register for disputed or recognition-sensitive cases.
4. Documentation over silent or over-precise political claims at this scale.

## Neutrality and disputes

The package does not endorse any sovereignty claim. Tier 1 dispute metadata covers Crimea, the Palestinian Territories, Taiwan, Kashmir, Western Sahara and Kosovo. The default map does not change; an overlay is opt-in. Natural Earth is a public-domain source; its data is redistributed here under its own terms.

## Links

- Map data policy and overrides: https://github.com/yanivam/react-svg-worldmap/blob/main/docs/map-data-policy.md
- Natural Earth Admin 0 Countries: https://www.naturalearthdata.com/downloads/10m-cultural-vectors/10m-admin-0-countries/
- UNSD M49: https://unstats.un.org/unsd/methodology/m49/
- UNTERM: https://unterm.un.org/
