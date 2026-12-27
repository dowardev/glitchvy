<!--
How to use this template
- Fill the headings below and delete the ones that do not apply to your change.
- Put the commands you actually ran under ## Verification, with their outcome.
- Keep the pull request in draft until the required checks are green and the review is done.
- The title is the squash commit message: <type>(<scope>): <description>

Repo facts
- Pieces: `back/` (Laravel), `front/` (Vue 3 + Ionic), `packages/sdk/` (npm)
- Checks that must be green: lint_sdk, lint_server, test_sdk, test_admin, test_server, test_deploy_tooling
- Changelog: root `CHANGELOG.md` is the index; the detail lives in `back/CHANGELOG.md`, `front/CHANGELOG.md` and `packages/sdk/CHANGELOG.md`
-->

<!-- Closes #N, or Refs #N when this pull request covers only part of the issue. -->
<!-- Stacked on #N — keep this line only when this pull request is the second slice of a stack. -->

## What

<!-- What changes, in the user's terms. Two or three lines. -->

## Why

<!-- The problem, the decision, or the constraint that forced this.
     If the pull request is a fix, name the symptom and its cause. -->

## Contract

<!-- Only when a contract changes: API shape, event names, payload fields,
     CLI flags, config keys, DB columns. Name the before and the after.
     Delete this section when nothing contractual changes. -->

## Change

<!-- Grouped by piece or by area. Name the user-visible effect.
     Mention deleted files explicitly. -->

## Risks and rollback

<!-- What can break, who would notice, and how to revert.
     "None: docs only" is a valid answer. -->

## How to review

<!-- The order to read the diff, and where to look.
     Name the base branch when the pull request is stacked. -->

## Verification

<!-- The commands you actually ran, and their outcome. Paste the real output. -->

- [ ] `pnpm --filter @dowardev/glitchvy lint` → clean
- [ ] `pnpm --filter @dowardev/glitchvy test:run` → passed
- [ ] `pnpm --filter glitchvy-admin test:unit --run` → passed
- [ ] `composer -d back validate --strict --no-check-publish` → clean
- [ ] `pnpm -r --if-present build` → ok
- [ ] Required checks green: lint_sdk, lint_server, test_sdk, test_admin, test_server, test_deploy_tooling

## Changelog

- [ ] Entry added under `## [Unreleased]` → `### <Added|Changed|Fixed|Security>`
      <!-- root `CHANGELOG.md` is the index; the detail lives in `back/CHANGELOG.md`, `front/CHANGELOG.md` and `packages/sdk/CHANGELOG.md` -->

## Notes

<!-- Follow-ups, out-of-scope items, deferred decisions. -->
