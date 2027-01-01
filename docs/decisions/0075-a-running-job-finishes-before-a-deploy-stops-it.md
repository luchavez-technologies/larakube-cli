# 0075: A Running Job Finishes Before a Deploy Stops It

**Status:** Accepted

## Context

A deploy replaces the Horizon and queue worker pods. Both programs stop well: asked to end, they take no new job, finish the one they have, then exit. But the templates never said how long they may take, so Kubernetes used its default of 30 seconds and then killed them. A job that needed longer was cut off midway.

## Decision

- The Horizon and queue worker Deployments set `terminationGracePeriodSeconds: 3600`.
- It is an upper limit, not a wait. An idle worker still ends within seconds, and the new pod starts without waiting for the old one.
- One number for every project. The CLI can't know a project's longest job, and a limit that is too long costs nothing, while one that is too short loses work.

## Consequences

- Horizon waits no longer than the longest `timeout` among its supervisors. A project with a job that runs longer than that must raise it in `config/horizon.php`, or Horizon itself ends the wait early.
- The queue connection's `retry_after` must be longer than the longest job. Otherwise a job that is still running is handed out again.
- For a short time after a deploy, the old and new versions of the code can both be working on jobs.
- Existing projects get the change the next time their manifests are generated.
