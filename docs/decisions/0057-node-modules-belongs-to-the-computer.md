# 0057. A project's node_modules belongs to the developer's computer

**Status:** Accepted

## Context

Vite and tools around it ship a program built for one system. A `node_modules` folder installed in a Linux container fails on macOS ("Cannot find module …-darwin-…"), and the reverse. The Vite pod already installs into its own volume, and image builds ignore the folder. `larakube up` still filled the project's folder from a container, so editors and commands such as `vp check` didn't work on the developer's computer.

## Decision

1. **When the project's package manager is on the computer, the folder belongs to the computer.** `larakube up` installs it there when it is missing, and reinstalls it when npm recorded packages for another system.
2. **Containers that need packages then bring their own copy:** a temporary volume over `node_modules`, installed for that run. This covers the local SSR bundle and adding a feature with JavaScript packages.
3. **Without the package manager, containers fill the folder,** as before.
4. **A failed install on the computer only warns.** The pods don't use that folder.

## Consequences

- JavaScript tools run on the developer's computer without entering a pod.
- Packages' install scripts run on the computer, as with any `npm install` there.
- The first `larakube up` on a project whose folder came from a container takes one extra install.
- Only npm records the system, so a folder another package manager installed elsewhere isn't detected.
