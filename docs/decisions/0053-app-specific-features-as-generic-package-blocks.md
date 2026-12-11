# 0053. App-specific features become generic package blocks

**Status:** Accepted

## Context

ADR 0048 moves every app out of the LaraKube CLI and into signed packages delivered by LaraKube Cloud. Some apps came with their own CLI code beyond install and remove. Supabase is the largest:

- it signed its API keys itself (`SupabaseKeys`);
- it had commands to list, deploy and delete Edge Functions, which copy folders into a volume and restart a Deployment.

The CLI is public and forkable, so that code can't stay as Supabase code. Cloud's runner can only run LaraKube CLI commands, so Cloud can't do the work alone either.

## Decision

1. **App-specific behaviour is expressed as data the package declares.** The CLI provides generic blocks and commands that know nothing about any app.
2. **Secret kinds cover signed tokens.** `ec_keypair`, `prefixed_token`, and the derived kinds `jwt` (HS256 or ES256) and `jwks` sit next to the existing kinds.
   - Derived kinds name their sources.
   - `app:validate` checks that the sources are declared before them and are of the right kind.
   - A derived value is remade whenever a source is remade, so no token outlives its signing key.
3. **A `files:` block names folders people may manage on a volume.** `app:files:list`, `app:files:push` and `app:files:remove` act on any app that declares one.
   - The commands read the package stored with the installed instance, not a release download.
   - Pushes replace each folder whole and are held to the set's `max_size_mb`.
   - Archives with links, absolute paths or `..` are refused.
   - Cloud hands uploads over as an https link plus SHA-256, because a Kubernetes Secret holds only about 1 MiB.
4. **App-specific pages live in LaraKube Cloud,** which is private. They call these generic commands.
5. **Nothing long-running is kept open for an app.** A runner is a short-lived Job. A local port-forward (like the old `supabase:mcp`) is not something Cloud can offer, and such access later goes through the app's Ingress behind the VPN.

## Consequences

- The Supabase commands and key code can be deleted from the CLI once its package ships (plan: `cloud/plans/active/supabase-as-data-app.md`).
- Each new app feature first asks: "which generic block expresses this?" A block is added only when no existing one fits. It's never named after an app.
- The CLI gains code no app uses yet. It's covered by tests built on the Supabase key set and folder layout.
