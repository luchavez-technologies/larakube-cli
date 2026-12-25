# 0064. A runner Job carries a terminal; nothing new runs between LaraKube Cloud and a server

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

People want a terminal inside their installed app from LaraKube Cloud: `php artisan tinker`, a one-off
import, a look at a file. A terminal is a two-way stream that stays open for minutes, and LaraKube Cloud
reaches a customer's cluster only through short runner Jobs that run one LaraKube CLI command.

The usual answer is an always-on gateway that holds the stream. It would be a new service to deploy and
watch in every environment, and it would hold a way into every customer's cluster for as long as it runs.
No agent runs on a customer's server, so the gateway could not sit there either.

## Decision

`cloud:apps:terminal` carries one terminal session, in one runner Job.

- It opens a shell with a terminal in a running pod of the part asked for (`bash` when the image has it,
  else `sh`), over Kubernetes' exec stream, with the short-lived kubeconfig the Job was given.
- It joins the private channel on LaraKube Cloud's live-updates server that the person's browser is on.
  LaraKube Cloud signs that one connection onto that one channel when the Job shows its session's token.
- Keys typed go to the shell and what it prints goes back, in small messages. Nothing of either is
  written to the Job's log or kept.
- The session ends when the shell exits, the person closes it, nobody types for the idle time, or the
  session reaches its longest time. The Job then ends, and its credentials go with it.
- A part that is missing or paused refuses; it never opens in another part. An image with no shell is
  reported as that, since no terminal can open in it.

The WebSocket client is the CLI's own small class (`App\Support\WebSocket`). It reads without waiting, so
one loop serves both connections, and it adds no dependency to the binary.

## Consequences

- No new service, address or standing credential. A terminal has the same reach as any other Job.
- Opening a terminal takes the few seconds a Job needs to start.
- Each open terminal is one Job in LaraKube Cloud's own cluster, so LaraKube Cloud limits how many are
  open at once and how long one lasts.
- Images without a shell (a single Go or Rust program on a bare base image) can't have a terminal.
  Running a debug container beside the app would need wider access than a Job has, and is not done.
- If sessions outgrow Jobs, a gateway can replace this command without changing what the browser does:
  the channel and its messages stay the same.
