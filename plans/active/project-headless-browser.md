# A headless browser of a project's own

**Status:** store apps in a rented space run their own browser (built). A project's browser is not built yet.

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

## Build steps
1. **Blueprint:** a `browser` feature on the project (`LaravelFeature::BROWSER`), recorded per environment like the other features. Other frameworks can take it later through `larakube/frameworks`; the first version is Laravel PHP.
2. **Manifests:** `resources/views/k8s/browser/` with a Deployment and a Service. One replica, `--no-sandbox` is not needed in headless-shell, read-only root, no service account token, memory request 256Mi and limit 512Mi by default, `/dev/shm` as a memory-backed volume so pages don't crash.
3. **Network:** only the project's own pods may reach port 9222 (a NetworkPolicy in the project's namespace). The browser itself may reach the internet, not the cluster's private ranges, so a scraped page can't be used to reach other apps.
4. **Settings:** `BROWSER_URL`, `BROWSER_HOST`, `BROWSER_PORT` written by the CLI. They are settings, not secrets, and go through the one classifier (ADR 0042); no new rule list.
5. **Sizes:** `larakube resources` can change the browser's memory, like any other part.
6. **Desktop and Cloud:** the feature shows in Desktop's project features; Cloud's "Start with" gains it from the framework definition, with no per-framework list in Cloud.
7. **Docs:** a short page with a Browsershot example and a `chrome-php/chrome` example.

## Checks
- CLI tests for add, remove, the rendered manifests, the NetworkPolicy and the three settings.
- On kiri: a Laravel app takes a screenshot of a public page through `BROWSER_URL`; a second project on the same cluster cannot reach the first one's browser.
- Before pinning: check the web for the newest `chromedp/headless-shell` tag and move the Commons pin with it.

## Not in this plan
- A pool of browsers or autoscaling. One replica first.
- Proxies, stealth plugins, captcha handling: the app's business.

## Open questions
- None.
