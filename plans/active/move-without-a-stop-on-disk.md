# Move an app without a stop on disk

Builds on ADR 0072 (`app:transfer`). LaraKube Cloud runs it through `cloud:apps:transfer`.

## Why

A move saves everything it reads on the machine running it, then fills the new copy. So an app can't be
bigger than that machine's free disk. In LaraKube Cloud that machine is a job on Cloud's own server.

## Decided

1. **Pass-through first.** Each item is read from the old server and written to the new one in one go,
   through the job. Nothing but the app's keys is saved on the way.
2. **Truly direct later.** The new server fetches from the old one itself. Not started.
3. No agent or LaraKube software on either server, in both cases.
4. **An owner can move without LaraKube Cloud.** The LaraKube CLI alone, with access to both servers, does
   the whole move. LaraKube Cloud runs the same command and adds only convenience.

## Pass-through

Order of a move:

1. Check both servers, as today: every item has a place, and the new server has room for it.
2. Pause the old copy.
3. Fill keys, databases, disks, then buckets.
4. Setup steps, then the address, as today.

What changes with it:

- **Nothing written during the copy is lost.** The old copy is paused before it is read, where today
  what is written between the read and the pause is left behind.
- **The app is offline for the whole copy**, where today it is offline from the pause on. Say so before
  the move, with the app's size.
- **A failure no longer means "nothing was changed" once the pause is done.** The old copy's data is
  never touched, so when an item can't be read or filled, the old copy is started again and the move
  says so. It is only left paused when starting it fails.

Per item:

- **Database:** the dump goes into the shadow database `DatabaseRestorer` already uses. Extensions come
  from the old database's catalogue, because the dump can't be read twice. The swap happens only when
  the dump command ended well *and* the dump's closing line arrived: a cut connection otherwise looks
  like a short, valid dump. A shadow database left by a stopped move is removed first.
- **Disk:** a helper pod on each side mounts the claim. The paused app has no pod to read from, so the
  old side needs one too. Files go to a folder beside the real ones and take their place once whole.
- **Bucket:** file by file, so a retry copies only what is missing. Sizes and counts are compared at
  the end, and only then are files the new copy made on its own removed.
- **Keys:** saved in the work folder as today; they are small and are matched against the new login.

Limits after this: the free disk on the new server, and time. A LaraKube Cloud job ends after 30
minutes, so a move needs a longer one, and Cloud's "did not report back" limit has to follow it.

## Without LaraKube Cloud

`app:transfer` already runs from an owner's computer with a kube-context for each server. What still
leans on LaraKube Cloud is the install on the new server, whose package comes from its store.

An installed app keeps its own package on its server (the `app-spec` ConfigMap: spec and manifests). So
when the new server has no install yet, the move makes it from the old server's copy:

- Same version as the old one, so every item has a place.
- The owner is asked for what can't be carried: the new server's bucket key, when files are kept outside.
- Shared services the app needs are set up first, or named when they can't be.
- To prove: a move with LaraKube Cloud unreachable, shared services included.

## Truly direct

To decide when it is needed:

- **How the new server reaches the old one.** A managed cluster often has no fixed outgoing address, so
  an address allow-list isn't enough on its own.
- **What it may do there:** read this app only, for the length of the move, and nothing after.
- Falls back to pass-through when the two can't reach each other. One command, no choice to make.

## Managed Kubernetes

The move uses only the cluster's own API, so it has no server-only step known today. To prove on a GKE
cluster, from a VPS, with one app that has a database, a disk and a bucket:

- [ ] The address follows when the load balancer gives an IP, and when it gives a name.
- [ ] A disk that only one node can mount: the helper pod lands on a node that can.
- [ ] An app that needs a range of ports is refused at install, before a move is offered.

## Steps

- [ ] Pass-through for databases, with the two end checks
- [ ] Pass-through for disks and buckets
- [ ] Pause first, and start the old copy again when a move fails
- [ ] Install on the new server from the old one's own package, with LaraKube Cloud unreachable
- [ ] Room check on the new server instead of on this machine
- [ ] LaraKube Cloud: a longer job for a move, and the offline note before it starts
- [ ] Trial between two local servers with a few GB, cut halfway once per item
- [ ] VPS to GKE
- [ ] ADR 0072 updated
