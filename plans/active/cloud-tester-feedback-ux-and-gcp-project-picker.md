# Execution Plan: Cloud Tester Feedback UX & Existing GCP Project Selection

## Goal Description
1. **Top-Right Server Switcher with Icon & Metadata**: Move `<ServerPicker>` from the left sidebar to the top-right header of per-server pages (`Apps`, `Plex Commons`) with Desktop-parity provider logo, status indicator, size, region, and IP metadata.
2. **Minimized Floating Activity Terminal by Default**: Keep `OperationDock` collapsed as a pill by default when operations start (including server creation landing on the Activity tab) until the user clicks to expand it.
3. **Visible DNS Zones & Icons on Step 3 (Create Server) and Credentials**: Persist Cloudflare zone domain names on `DnsConnection`, lazily hydrate missing zone names for legacy connections, and display zone pills + provider/Globe icons on Step 3 and Credentials.
4. **Choose Existing / Invited GCP Project on Connect with Google**: List accessible `ACTIVE` GCP projects in `GoogleOAuthConnectController`, allow choosing an existing project (skipping new project creation & billing account requirement in `SetUpGoogleProject`), and handle users without Cloud Billing Viewer access.
