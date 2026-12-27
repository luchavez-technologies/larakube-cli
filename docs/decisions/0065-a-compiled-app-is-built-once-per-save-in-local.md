# 0065. A compiled app is built once per save in local; every part runs the published program

- **Status:** Accepted
- **Deciders:** James Carlo Luchavez

## Context

A Laravel Rust or Laravel Go project runs from its own folder in local, inside the cluster, with the
language's toolchain. Each part ran the starter's own watcher: the server ran `cargo run` on every
save, the queue worker ran its own watcher and its own `cargo run -- queue:work`, and the scheduler
ran `cargo run -- schedule:run` every minute.

That had three costs. The watcher stops the server before it compiles, so the app answered 502 for
the whole compile (about 45 seconds for a small Rust app after a one-line edit). A compile error left
nothing running. And every part started the compiler, where one result would do.

Running the compiler on the developer's computer instead was considered and set aside: people on
Windows and macOS would have to install and keep a toolchain that matches the cluster's Linux.

## Decision

A framework that compiles says how in its definition (`development.build` in `larakube/frameworks`):
the build command, where the compiler leaves the program, and which files start a new build.

- One `build` pod (`<app>-build`) is the only thing that runs the compiler; it is its own pod so it shows by name and a restart of the app does not stop a compile. It builds at
  start, then again when a watched file is newer than the last build. It checks file times, not
  events, because events from the developer's computer don't reliably cross the mount.
- A build that succeeds publishes the program to `/dev-cache/bin/app` with a rename, which is safe
  while the old one is running. A build that fails publishes nothing and says so in its log.
- The server and the queue worker run the published program and start it again when it changes, or
  when `.env` changes. The server runs the migrations before each start. A program that stops by
  itself waits for the next change, so a crash at start does not loop.
- The scheduler runs the published program and does nothing until there is one.
- Vite is unchanged. A framework with no `development.build` keeps the starter's watcher scripts.

## Consequences

- The app keeps answering on the last good build while the next one compiles, and after a compile
  error.
- A change to `.env` restarts the app without compiling.
- The compiler still runs in the cluster. Measured on a small Laravel Rust app: about five minutes
  and 1.8 GiB at peak for the first build, about 45 seconds and 1.6 GiB at peak after a one-line
  edit. Local development of a compiled app needs that much room on the cluster's node.
- The program is copied on each build (about 145 MB for that app), which the dev cache volume holds.
- A deleted file does not start a build by itself; the next edit does.
- `larakube exec` and other one-off console commands still compile from source when asked, sharing
  the same compile cache.
