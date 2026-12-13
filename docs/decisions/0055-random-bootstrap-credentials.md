# 0055. Data-app initial passwords are random per installation

**Status:** Accepted

## Context

Official data apps are installed from signed releases and may be exposed at a public URL as soon as Cloud finishes installation. A username and password documented in an image or package is public knowledge, not a credential. Anyone who can reach the URL can try it.

Umami is a concrete example: its first database initialization creates `admin` / `umami` and requires the user to change the password after signing in. Listing that password in an app card or release notes does not make the initial account safe, and capturing it in Cloud's Credentials panel does not randomize it.

The CLI already generates per-install secrets and resolves declared access details. Cloud stores bootstrap credentials in OpenBao and reveals them through the audited Credentials action. These are the right boundaries for a random initial password, provided the app can be initialized with it before public access is enabled.

## Decision

1. **Every initial app password is unique and generated for that installation.** The CLI uses its cryptographically secure random secret generator. A package must not provide a shared literal password, a predictable default, or a password supplied as an ordinary install input.
2. **The app receives the generated password through its credentials Secret.** Prefer an app's supported first-run configuration. If it seeds a known password instead, a generic, declared bootstrap operation must replace it with the generated password before the public Ingress is enabled. This operation must be safe to retry and must not put the password in arguments, manifests, ConfigMaps, logs, or operation records.
3. **A package without a safe randomization path is not installable from Cloud.** It remains unavailable until the generic app schema and CLI can perform the required bootstrap. Do not treat a forced password-change screen as randomization; it still leaves a known password usable before that change.
4. **Cloud stores and reveals the resulting bootstrap credentials securely.** The CLI returns the username and generated password only in the credential result. Cloud stores them in OpenBao and exposes them through the authorized, audited Credentials action. They are never persisted in plaintext in the Cloud database or operation log.
5. **Reinstall and update preserve the existing account password.** Generated credentials are created once and reused idempotently. Reinstalling an app with its existing data must not rotate or reset the account unexpectedly. A fresh installation gets a new random password; a future explicit credential-rotation action may replace it.
6. **Existing published releases and accounts are not silently rewritten.** Signed releases remain immutable. Apps already installed with a known default require an explicit remediation or a new release and install path.

## Consequences

- The Credentials action is the source for an app's generated initial login, not a place to repeat a vendor's public default.
- App packages must reference generated secret keys for bootstrap passwords; static password literals in `access` are prohibited for Cloud-installable releases.
- The CLI and Cloud release validators need to reject packages with a known initial password or no safe bootstrap path.
- Umami's current package does not satisfy this decision: upstream seeds `admin` / `umami`, and the CLI has no generic password-rotation step yet. A compliant Umami release must wait for that capability; the existing signed release is unchanged.
- The setup capability planned in ADR 0054 must replace a seeded password before public ingress is enabled; otherwise, Cloud must not offer that release for install.
