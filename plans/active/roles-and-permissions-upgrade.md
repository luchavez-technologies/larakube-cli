# Roles & Permissions Upgrade Plan (Staff & Teams)

Upgrade both authorization layers in **LaraKube Cloud** so staff members and team members only see and access the exact screens, APIs, and data their role requires:

1. **Platform / Staff Roles (Filament Admin)**: Expand from 4 coarse roles / 8 permissions to **8 least-privilege, multi-assignable roles** (`SuperAdmin`, `Support`, `Billing`, `Marketing`, `CatalogManager`, `Moderator`, `Auditor`, `Staff`) backed by fine-grained `PlatformPermission` cases.
2. **Customer Team Roles (LaraKube Cloud)**: Expand from 3 roles (`Owner`, `Admin`, `Member`) to **5 preset roles** (`Owner`, `Admin`, `Developer`, `Billing`, `Member` labeled **Viewer**), backed by granular `TeamPermission` cases, strict policy + route enforcement (`403` on out-of-scope URLs), role-gated sidebar navigation, and an automatic `/billing` landing redirect for `Billing`-only members.

## Platform / Staff Roles (Filament Admin)
- `SuperAdmin`: All permissions (`PlatformPermission::cases()`)
- `Support`: `AccessPanel`, `ViewServers`, `ViewOperations`, `ViewUsers`, `ViewTeams`, `ViewSubscriptions`
- `Billing`: `AccessPanel`, `ViewBilling`, `ManageBilling`, `ViewSubscriptions`, `ViewWebhookEvents`, `ManageDiscounts`, `ViewTeams`
- `Marketing`: `AccessPanel`, `ManageDiscounts`, `ViewTeams`
- `CatalogManager`: `AccessPanel`, `ManageCatalog`
- `Moderator`: `AccessPanel`, `ModerateCommunity`
- `Auditor`: `AccessPanel`, `ViewAuditLog`, `ViewServers`, `ViewOperations`, `ViewWebhookEvents`
- `Staff`: `AccessPanel`

## Customer Team Roles (LaraKube Cloud)
- `Owner`: All `TeamPermission` cases
- `Admin`: All except `DeleteTeam` (includes `UpdateMember` / `RemoveMember` for roles strictly below `Admin`)
- `Developer`: `ViewServers`, `ProvisionServers`, `ViewApps`, `ManageApps`, `ViewOpsSuites`, `ManageOpsSuites`
- `Billing`: `ViewBilling`, `ManageBilling` (redirects `/dashboard` and team-switch directly to `/billing`)
- `Member` (labeled `Viewer`): `ViewServers`, `ViewApps` (read-only)
