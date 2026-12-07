## Description
<!-- Describe the changes introduced by this PR -->
<!-- Changelog: if the PR targets `develop` (next release 3.4.0 or later) or a `release/<version>` branch of 3.4.0 or later, do not edit the changelog of release.json, the changelog of readme.txt or CHANGELOG-technical.md: the delivery skill generates the merchant lines and the technical lines from the branch prefix (`feature/` = Feat; `fix/` and `hotfix/` = Fix; `refactor/`, `patch/` and any other prefix = technical line) and the commit title. Keep one commit per PR, with the same title as the PR: the title keeps the `PRE-XXXX:` prefix (delivery removes it and the final (#NNNN) from merchant lines only), and for `feature/`, `fix/` and `hotfix/` it must read for a merchant, in English, because it becomes the Feat or Fix line. If the PR targets a `release/<version>` branch below 3.4.0, add your line to the changelog field of release.json as before. A PR whose base is `master` keeps the manual process until the team decides otherwise. -->

## Related Issue
<!-- Link to the Jira ticket or GitHub issue -->
Ticket: [PRE-XXXX](https://payplug.atlassian.net/browse/PRE-XXXX)

## Type of Change
<!-- At least one required — replace [ ] with [x] -->
[ ] 🐛 Bug fix
[ ] ✨ New feature
[ ] 💥 Breaking change
[ ] ♻️ Refactor
[ ] 🔧 Configuration / CI
[ ] 🚀 Release (`release/*` branch targeting `master`)
[ ] 📦 Dependency update
[ ] 🔒 Security fix
[ ] 📝 Documentation update

---

## ✅ Quality Checklist

### Local Environment & Hooks
- [ ] Local Git hooks (**CaptainHook**) are installed and executed cleanly.
- [ ] Commit messages strictly follow the `(PRE|SMP)-XXXX: description` pattern.
- [ ] Core configuration files (`phpstan.neon` / `.php-cs-fixer.php`) were generated successfully from `.dist` templates.

### Testing & Code Quality
- [ ] Coding style rules have been applied locally (`composer cs:fix`).
- [ ] Static analysis checks pass with no new regressions (`vendor/bin/phpstan`).
- [ ] I have added/updated unit or integration tests if applicable.
- [ ] I have verified these changes locally on a native WooCommerce environment.

### CI/CD Deployment Context
- [ ] The CI pipeline passes fully on GitHub.
- [ ] **For Release Branches:** If this is a `release/*` branch, I am targeting the correct base branch to allow the automated `apply-release` version bumping job to run.

---

## Screenshots (if applicable)
<!-- Add screenshots or screen recordings if relevant -->

## Notes for Reviewer
<!-- Anything specific the reviewer should pay attention to -->
