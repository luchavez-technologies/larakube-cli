# 0070. LaraKube Cloud makes a new app with the official installer

## Status

Accepted

## Context

`larakube new` and `larakube statamic:new` make an app by handing off to its official installer
(`laravel new`, `statamic new`), run inside a builder image. LaraKube Cloud's "New project" did something
else: it copied the newest release of a starter repo into a new GitHub repo. That was a second way to
make an app. It needed a starter repo per framework, it could offer none of the installer's choices
(starter kits), and each new framework meant another copy to keep current.

A Cloud job cannot run `larakube new` as a developer does. That command starts the builder image with
`docker run`, and a job has no Docker.

## Decision

1. **One place builds the installer command.** `App\Services\Scaffolding\InstallerCommand` gives the
   `laravel new` flags and the `statamic new` command. `new`, `statamic:new` and the Cloud command all
   take the command from there. Only how it is started differs: a developer's computer starts a builder
   container; a Cloud job is that container already.
2. **`cloud:repo:create` runs in a builder image.** It runs the installer in place, commits what the
   installer made as one first commit, and pushes it to the empty repo Cloud made. It refuses to run
   where the installer is missing.
3. **The app is the installer's own output.** The command adds no LaraKube files. Those are added when
   the repo is set up for publishing, the same as for a repo the person already had.
4. **The job finishes what a developer's computer would.** With nothing following the job, the Laravel
   installer installs and builds the browser packages itself (`--npm`), and an app left with a
   `package.json` and no lock file gets `npm install`, the LaraKube CLI's own install command. The image
   build keeps requiring a lock file.
5. **The token is never in a command line, a remote or a file the job writes.** It is read from a
   mounted file and reaches git through its environment for the one push. Errors have it replaced.

## Consequences

- A framework can be offered in "New project" once its installer is in a builder image. No starter
  repo is needed, and `starter:` leaves the framework definitions.
- The builder images carry the LaraKube CLI, so they are rebuilt on a CLI release as the runner is.
- A new app takes minutes, not seconds: the installer downloads and builds for real.
- A Statamic app's first admin user is made after install; the job asks for no password.
