# Wider history chart layout

Implemented locally on 2026-12-03. No deployment by this agent.

- `host/site/install-chart.css` owns responsive header geometry and chart typography. Wide popup headers use a 144px identity lane, 240px title lane and the remaining width for the chart. At viewport widths <=1200px the chart occupies a full row; mobile keeps icon/title side by side above it.
- Removed conflicting chart sizing/type rules from `host/site/ad-networks.css`; unrelated panel skin remains owned by that stylesheet.
- SVG has a stable 160px desktop / 150px mobile display height. The feature agent's dynamic pixel viewBox fills the actual width rather than letterboxing the old 360×104 geometry.
- Compact summary rows, subdued gridlines, readable axes and a compact CSV heading control fit without separate cards. Mobile hides only redundant saved-date metadata from the heading; observations remain available through chart tooltips and summaries.

## Evidence

Local headless Chrome fixtures used the actual theme, shared button CSS and chart JS, with synthetic observations clearly limited to the fixture. Rendered and inspected before/after at 1440, 1100 and 390px viewport widths. Document scroll width equalled viewport width at all sizes.

- Desktop chart: 500px before → 674px after; actual SVG viewBox 674×160, so the plot fills its lane.
- Intermediate viewport: 806px chart across the header's full row.
- Mobile: 312px chart, 312×150 viewBox, no horizontal overflow or overlapping controls.

Screenshots: `/tmp/install-chart-layout/{before,after}-{1440,1100,390}.png`. Reproduction script: `/tmp/install-chart-layout/render.cjs`.

`node test_chart_features.cjs` and `node test_chart_reviews.cjs` pass. No data interpretation, baseline/gap rules or sampling changed by CSS work. Authenticated live validation remains for root after deployment.
