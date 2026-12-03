# Popup paint-cost cleanup

Implemented locally on 2026-12-03; no deployment by this agent.

## Cause found

`ad-networks.css` retained several superseded glass implementations. The effective style still sampled the backdrop separately for the three scrolling statistics/revenue/ad-network panels (`blur(18px)` plus color filters). Six large artwork textures behind masked rims also used `blur(24px)` and transform animation, with an additional aura blur. Changing the dialog scroll or the animated catalog underneath can invalidate those backdrop samples.

## Change

- Keep the dialog's existing icon-derived blurred background.
- Let translucent panel fills expose that background without another panel-wide backdrop filter.
- Use one static, one-pixel masked artwork rim per panel; the rim still derives its colors from the game icon, rather than becoming a white outline.
- Remove superseded rim implementations, duplicated aura layers and permanently promoted animated textures from the owning CSS.
- Preserve card typography, chart layout, panel spacing and hover/focus affordances.
- Pause the catalog filter's decorative background animation while a modal is open, and while the existing `glass-motion-paused` visibility marker is set.

`popup_media` is coordinating the removal of now-unused aura creation and geometry reads from `popup-backdrop.js`. This CSS only needs `--popup-icon-image`, the existing `.has-icon-backdrop` state, and the `.glass-motion` rim elements; it does not consume `--glass-art-size` or position variables.

## Verification

A local Chrome fixture rendered all three panel types using the real before/after stylesheet and the same artwork source. Computed style and animation inspection showed:

| Work within the three panels | Before | After |
| --- | ---: | ---: |
| Panel backdrop filters | 3 | 0 |
| Filtered rim textures | 6 | 0 |
| Active decorative rim animations | 6 | 0 |

Screenshots: `/tmp/popup-paint/before.png`, `/tmp/popup-paint/after.png`. The comparison retains colored glass materials and clear panel boundaries. `git diff --check` passed.

This is structural paint-work reduction, not a measured live-site frame-rate claim. Real dialog scrolling and mobile rendering still need the parent agent's integrated live verification.

## Files

- `host/site/ad-networks.css`: owning glass material and static rim rules; chart agent's separate geometry edits preserved.
- `host/site/navigation.css`: background filter-gradient pause only.
