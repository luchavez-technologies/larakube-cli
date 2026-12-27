# Extra services for a project

Decision: [ADR 0066](../../docs/decisions/0066-a-project-can-run-extra-services.md).

## Built

- `services` in the project file (`App\Data\ExtraService`, `ConfigData::getServices/setService/removeService`).
- `service:add`, `service:remove`, `service:list`, each with `--json`.
- `overlays/<env>/service-<name>.yaml` for every framework (`renderExtraServices`), listed in each
  overlay's kustomization; local addresses join `getAllHosts`; images join the offline bundle list.
- Tests: `tests/Feature/ExtraServiceManifestTest.php`, `tests/Feature/ServiceCommandsTest.php`.

## Not built

- The deploy workflow does not wait for an extra service or roll it back.
- `service:remove` does not delete a running copy; it prints the command.
- Per-environment images, copies or settings beyond the three placeholders.
- A Desktop screen for services.

## First use

LaraKube Cloud declares `larakube-bridge`. See `cloud/plans/active/bridge-as-extra-service.md`.
