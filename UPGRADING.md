# Upgrading

Breaking changes between versions, newest first, with what to change in a
consuming plugin. Within a major version releases are additive, so this file
only gains an entry when the major version changes.

## 2.0.0

What to change in a plugin that adopts 2.0:

- **`DiagnosticsList` and `useDiagnostics` are gone.** Read `McpState.requirements` (from `useMcpState()`) if you
  still show the checks; each entry keeps its `id`, `status`, `label` and `detail`.
- **The default access level is read and write** for the assistant and the MCP server (was read only). It applies
  to sites that never saved those settings. To keep read only as your plugin's default, save
  `access_level: 'read'` on activation, or tell your users in the release notes.
- **The settings screens open in a short form** with a "Show advanced settings" button at the foot, kept in
  localStorage per screen. Pass `advancedToggle={false}` to `AssistantSettingsForm` / `McpSettings` for the 1.x
  screens. The button and the advanced settings show only while the assistant or the MCP server is on.
- **Tests that query the settings screens** see the short form first: set
  `localStorage['aikit:<slug>:advanced:<assistant|mcp>'] = '1'` or render with `advancedToggle={false}`.
- **Activity:** the filter chips moved into the card header; a host stylesheet that targeted
  `.aikit-activity__toolbar` has nothing to style any more.
- **Consent screen:** it now shows the plugin's first `icons` entry (or its initial) beside the app's logo. Give an
  https or `data:` icon in `PluginContext` `icons` to have yours shown.

## 1.2.0

Additive; nothing to change. Two behaviours to know:

- The `bitapps_ai_rest_permission_<slug>` filter no longer runs for signed-out requests (they get 401 first)
  and receives a fourth argument, the route's level. A callback that accepted three arguments keeps working.
- An activity-log switch that is off now also stops a logger passed in `services.audit`.

To use the UI package, see `docs/ADOPTION.md` ("Admin UI") and `docs/RELEASING.md` ("Upgrade a consumer").

## 1.0.0

First release. No earlier version to upgrade from.
