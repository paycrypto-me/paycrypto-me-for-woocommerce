---
name: paycrypto-woocommerce-release
description: Prepare, validate, hand off and verify a PayCrypto.Me for WooCommerce plugin release after merge, or resume a partially completed WordPress.org release.
---

Start at the [release runbook](../../../docs/GUIDE-RELEASE.md). Determine state from merged SHA, remote main/tags, working tree, SVN history, directory API, and existing ZIP evidence. An existing matching tag or maintainer-reported publication requires verifying public files before another write.

1. Choose the increment from merged changes. Update both English changelogs and the upgrade notice. Preserve unrelated local edits. Use the documented Podman wrapper or Compose build path; review manifest and lockfile changes.
2. Build the ZIP once, freeze its SHA-256, and run the [QA matrix](../../../docs/GUIDE-QA.md#verification-matrix) against the relevant failure boundary and actual artifact. Record outcomes and skips. Confirm clean install, upgrade, rollback, and Plugin Check. Reuse evidence only when it identifies the same tested content.
3. Prepare SVN in the dedicated `releases/svn-VERSION` workspace. Compare trunk with the ZIP, review full SVN status and directory artwork, and confirm destination and tag availability. Check the operator's launcher dependencies on this host. Use Bash for shell orchestration and the documented SVN tools image. Without Podman or the image, verify host SVN tools or provision the equivalent image before handoff.
4. Commit the reviewed release and annotate the tested commit. Complete the authorized GitHub branch/push flow; verify remote commit and peeled tag. Give the operator only the executable invocation from the repository root, substituting the actual version in `./scripts/publish-wordpress X.Y.Z`. It uses the reviewed working copy and prompts for the SVN credential in the interactive terminal.
5. Resume after the operator runs the command. On interrupted commit or tag copy, inspect remote revisions and follow the runbook's partial-publication procedure before retrying. Once SVN matches, check the official API and compare every member of the public ZIP with the approved ZIP. Recheck propagation delays. Record revisions, time, SHA, and member count; update publication records under existing Git authorization.
6. When reflecting the release on the landing page, locate the landing repository and follow its `paycrypto-plugin-release` skill with the confirmed public release. Apply the site's own deployment scope.
