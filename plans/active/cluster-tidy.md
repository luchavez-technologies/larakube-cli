# Leftover namespaces and stale pods: find them, then clean them up safely

**What the screenshot actually showed:** "No pods match" for `reactor-production` came from the **Needs attention only** filter. That namespace has a healthy `web` pod, and so do astroboy, doctor and portal. On luchtech-vps today the real leftovers are:
- `luchtech-production`: no workloads, only a ConfigMap (the project was removed, its namespace wasn't);
- `default`: 2 finished pods;
- `larakube-shared`: one stale Forgejo runner pod (`ContainerStatusUnknown`), which is the "1 need attention".

**Status:** steps 1–2 built (`cluster:tidy`, `cluster:tidy:apply`, Cloud verbs `cloud:cluster:tidy[:apply]` on the runner allow-list). Step 4 not started.

**Step 1: a read-only report in the LaraKube CLI.** `cluster:tidy <env> --json` lists:
- namespaces with no Deployments, StatefulSets, Jobs or PVCs (and what is still inside them);
- project namespaces whose project is no longer in the cluster's registry;
- finished, evicted and `ContainerStatusUnknown` pods older than a day.
System namespaces (`kube-*`, `default`, `traefik`) and `larakube-access` (Cloud's access) are never offered for removal.

**Step 2: removal is a separate command,** `cluster:tidy:apply <env>`, never a flag on the report.
- It removes only what the report listed, and refuses a namespace that has gained a workload or PVC since.
- It asks for each namespace with Laravel Prompts confirm; non-interactive runs need `--force`.
- A namespace with a PVC is never removed: that's data. It's reported, and you take a backup and remove it yourself.

**Step 3 (resolved, no change): why `luchtech-production` was left.** `down` already deletes a project's namespace. This one was made by `cluster:grant`, which creates an app's namespace ahead of its first deploy so a teammate can deploy into it; nothing was ever deployed there. The report shows such namespaces with their grant (`RoleBinding/larakube-user-…`), and the removal prompt names it.

**Step 4: Cloud and Desktop.**
- The Workloads namespace picker greys out namespaces with no pods matching the current filter, so a filter no longer looks like an empty namespace.
- The server Overview gets a "Leftovers" card from the step 1 report, with a Clean up action that runs step 2 through the runner. It needs a new `cloud:*` verb on the runner allow-list, the smoke list and OperationLauncher.
- Desktop shows the same report on the server page.

**Order and checks:**
- Step 1 first, run read-only against luchtech-vps and kiri to confirm the list matches the above.
- Then steps 2 and 3 with tests, then step 4.
- luchtech-vps is being retired, so it's the test bed. Its project namespaces (astroboy, doctor, portal, reactor) go away with the GCP move, not through this tool.

**Open question:** should finished `default` pods and stale runner pods be cleaned automatically, nightly with the backup job? Or only on request?

The GCP migration plan this file held before is now in `cli/plans/active/luchtech-gcp-migration.md`.
