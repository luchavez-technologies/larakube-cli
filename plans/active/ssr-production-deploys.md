# Inertia SSR in cloud deploys

**Status:** planned. Start after LaraKube Cloud's production release and `v0.35.0`. Existing background: `plans/backlog/ssr-feature-v2-scaffolding.md` ("Production SSR runtime").

## Why
Turning on `ssr` for a project that was created without it (LaraKube Cloud, 2026-12-03) produces a deploy that can't work:
- The project's Vite config still has `inertia({ ssr: false })`. `GeneratesProjectInfrastructure` writes that when SSR is off, and turning the feature on later doesn't remove it.
- The Dockerfile's `assets` stage runs `npm run build`, not the SSR build, and the `deploy` stage copies only `public/build`. `bootstrap/ssr/` never reaches the image.
- `PackageManager::getSsrStartCommand()` starts `bootstrap/ssr/ssr.js`. Inertia v3's Vite plugin writes `ssr.mjs` (Cloud's `config/inertia.php` names that bundle).
- The result is a crash-looping SSR pod. Pages keep working only because Inertia falls back to browser rendering.

## Work
1. `feature:add ssr` and `feature:remove ssr` switch the Vite `inertia({ ssr })` setting both ways, idempotently.
2. `assets` stage: when SSR is on, run the SSR build script (`build:ssr`, or the package manager's own form), and copy `bootstrap/ssr/` into `deploy`. Keep `node_modules` at runtime only when `ssr.noExternal` isn't `true` (see the backlog note).
3. The start command reads the bundle that was actually built (`ssr.mjs` or `ssr.js`). Ask the project, don't hardcode.
4. Set `INERTIA_SSR_URL` to the SSR Service in cloud environments, so the app stops calling `127.0.0.1:13714` in the web pod.
5. Readiness probe on the SSR pod, and `cluster:capacity` counts its Node footprint.
6. Matrix test: a Laravel + Inertia React/Vue project with SSR turned on after creation produces a Dockerfile, a Vite config and an SSR Deployment that agree.

## LaraKube Cloud, before turning SSR back on
- 25 files in `resources/js` use `window`, `document` or `localStorage`. Each must touch them only inside effects or event handlers, or server rendering throws.
- Main gain: indexable public pages (`/`, `/apps`, app pages, `/pricing`). The signed-in app gains little; consider SSR for public pages only.
