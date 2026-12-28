# A headless browser of a project's own

**Status:** built in the LaraKube CLI, not yet run on a real cluster. Left to do: the choice in `larakube new` and in LaraKube Cloud's "Start with", per-environment sizes, docs.

## Why
- A project can have its own database, cache, object storage and search, or take them from the Plex Commons. It cannot have a headless browser at all.
- The only browser today is the Commons one (`RenderDriver::HEADLESS_CHROME`, `chromedp/headless-shell`). It exists for store apps that render PDFs, has no logins, and every app on the server shares it.
- An app that scrapes pages needs a browser that is private to it, sized for it, and restartable without touching other apps.

## Decision
A project picks its browser the way it picks its database: shared or its own.
- **Shared (the Commons browser):** the default on a server you own. No extra memory. Every app using it can see and control the others' open pages, because Chrome's control port has no login, and one heavy scrape slows it for all.
- **Its own:** one Deployment and one Service in the project's namespace, counted against the project's own memory, reachable only by the project's pods.
- **In a rented space:** its own only, and only when the server's owner allows it. Strangers do not share a browser.
- Same image and port for both (`RenderDriver::HEADLESS_CHROME`), so there is one place that pins the version.

## Store apps that need a browser
- On a server you own, a store app with `requires.headless_chrome` keeps using the Commons browser.
- In a rented space it gets its own browser (512Mi limit), in the renter's namespace and counted against the renter's memory. Two renters never share one.
- When the space has no room for it, the install is refused and says the app needs 512 MB more for its browser.

## Memory
- Own browser: request 256Mi, limit 512Mi by default. Enough for one page at a time: screenshots, PDFs, scraping ordinary pages. Heavy pages or several at once need more; `larakube resources` raises it.
- The Commons browser keeps its 1Gi limit, since many apps share it.

## What a developer does
- `larakube feature:add browser` (and `feature:remove browser`). New projects can tick it in `larakube new`, and LaraKube Cloud can offer it under "Start with".
- Nothing to install in the app's image: no Node, no Chromium.
- The app reads two settings the LaraKube CLI writes:
  - `BROWSER_URL`, like `http://10.43.12.7:9222` (the DevTools address);
  - `BROWSER_HOST` and `BROWSER_PORT`, for libraries that want them apart (Browsershot's `setRemoteInstance`).

## The one trap, and how it is handled
- Chrome's DevTools address refuses a request whose Host is a name; it answers only an IP address or localhost. A Kubernetes Service name therefore fails.
- The LaraKube CLI already solves this for the Commons browser by handing out the Service's cluster IP (`BrowserHandler`). The project browser does the same: after the Service is applied, its cluster IP is read and written into the environment's settings.
- A Service keeps its cluster IP for as long as it exists. `larakube up`, `heal` and `cloud:deploy` read it again each time, so a recreated Service is picked up.

## How it is built
- **Blueprint:** `browser` in `.larakube.json` (`RenderDriver`). It is a project part like the search service, so the generator, the delete-patches for a shared service and the settings classifier (ADR 0042) treat it as they treat the others; no new rule list.
- **Commands:** `larakube feature:add browser` and `feature:remove browser`. An environment takes the Commons browser the usual way: `env --plex`, then `plex:join`.
- **Manifests:** `resources/views/k8s/browser/`: a Deployment (256Mi request, 512Mi limit, no service account token, memory-backed `/dev/shm`), a Service, and a NetworkPolicy that lets only the project's own pods reach port 9222.
- **Settings:** `BROWSER_HOST`, `BROWSER_PORT`, `BROWSER_URL`. `up` and `cloud:deploy` apply the browser's Service first, read its cluster IP and put it in the app's settings (`ProjectBrowser::withAddress`). `plex:join` writes the Commons browser's IP instead.
- **Desktop:** `services:show --json` has a `browser` row.

## Not built yet
- The choice in `larakube new`, and under "Start with" in LaraKube Cloud.
- Sizes per environment through `larakube resources`; the size is fixed for now.
- Keeping the browser from reaching the cluster's private ranges. Only who may reach the browser is limited.
- A restart of the app when a recreated Service gets a new address; the next `up` or deploy picks it up.
- A docs page with a Browsershot and a `chrome-php/chrome` example.

## Checks
- CLI tests for add, remove, the rendered manifests, the NetworkPolicy and the three settings.
- On kiri: a Laravel app takes a screenshot of a public page through `BROWSER_URL`; a second project on the same cluster cannot reach the first one's browser.
- Before pinning: check the web for the newest `chromedp/headless-shell` tag and move the Commons pin with it.

## Not in this plan
- A pool of browsers or autoscaling. One replica first.
- Proxies, stealth plugins, captcha handling: the app's business.

## Open questions
- None.
