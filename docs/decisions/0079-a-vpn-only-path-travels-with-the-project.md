# 0079. A VPN-only path travels with the project

## Status

Accepted

## Context

`vpn:wire <environment> --path=/admin` saved the path in `.larakube.json` and left the rest to the
next deploy. A project whose CI deploys it applies the manifests in its repository as they are, so
the path stayed public. Rendered into those manifests, the rule then failed the whole deploy: the
login CI deploys with couldn't create a Traefik Middleware.

PHP also answers `/index.php/admin` as `/admin`, which the rule didn't cover.

## Decision

- `vpn:wire` and `vpn:unwire` write the rule into the environment's manifests themselves, and change
  no other manifest. Committing and deploying the project applies it, whoever deploys.
- A project's deploy login may manage Middlewares in its own namespace. `vpn:wire` brings an older
  login's rights up to date first, and changes nothing when the cluster doesn't answer.
- Each path is restricted together with its `/index.php` spelling.
- The Middleware ships with the Ingress that names it, never on its own. Traefik drops a route whose
  Middleware is missing, and the path would then be answered by the public one.
- `--path` is for PHP projects, whose manifests are the only ones that carry the rule.

## Consequences

- Undoing the last path opens it at once, without a deploy. The change must be committed too, or the
  next deploy brings the rule back.
- A deploy login that leaks can also change which requests its own namespace's routes accept.
- The rule looks at the address a visitor comes from. A device on the VPN must reach the site through
  a gateway on the same server, so the VPN's DNS has to answer the site's name with that gateway.
