# Vora guest review

19 December 2026 · [Pull request #569](https://github.com/bherila/vora/pull/569) · Synthetic media and test accounts

**Deployed to both installations.** All 21 candidate checks passed. The squash commit `8e297d7` matched the tested files. [Release and health checks](https://github.com/bherila/vora/actions/runs/50538506087) passed for both installations.

**Start with the [interactive private sharing walkthrough](design/index.html)**. Choose one of the 22 scenarios. Try sending a photo, switching to the recipient, keeping a private copy and unsaving the shared message. Then advance the clock.

## The five workstreams

| Issue | Findings and decisions |
| --- | --- |
| [#542 · Messaging privacy](messaging-operations.md) | Updated the privacy copy. Ten isolated scenarios passed, including both hold directions and storage sharing. The operator sheet includes a draft notice and outstanding decisions. |
| [#238 · Guest journey](guest-review.md) | Fixed the missing wake indicator before the first photo arrives. [Compare browser screenshots](journey/README.md). Physical phones and an unguided pilot are still needed. |
| [#510 · Recovery](phone/phone-validation.md) | In 75 synthetic runs, 100 MiB recovered all 60 pending photos in each late interruption. Early recovery was limited and varied by speed. The owner approved keeping the 100 MiB ceiling. |
| [#543 · Private sharing](design/review.md) | Reviewed invitations, recipient confirmation, retries, shared saves, independent copies and admin review. The prototype explores additional options beyond the app changes. |
| [#470 · Duplicate design](duplicate-display-preferences.md) | Proposed reversible gallery preview choices that keep every original. Implementation remains on hold pending product and privacy review. |

## Try the phone checks

Begin with the [pilot guide](phone/phone-checks.md). The [wake comparison](phone/phone-sleep.csv) and [measurement matrix](phone/phone-runs.csv) contain blank result fields. Browser emulation cannot establish sleep, iCloud delays, camera-roll behavior or guest understanding.
