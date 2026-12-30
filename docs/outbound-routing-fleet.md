# JaySub Outbound and Routing Fleet Operations

## Scope

- Every outbound created through the JaySub dashboard is assigned a `JaySub-` tag prefix. The server enforces the prefix for Basics, JSON, imported share links, and copied outbounds.
- Outbound fleet creation and routing priority switching are separate write gates.
- Generic routing CRUD remains disabled. The dedicated operation swaps only the actual Xray routing rules at one-based priorities 5 and 6.

## Configure the exact eight panels

The example configuration is fail-closed. In the live `config.php`, identify the eight panel database IDs shown in the admin panel list/API, then set the same IDs in both sections.

~~~php
'outbound_persistence' => [
    'mode' => 'fleet',
    'production_confirmed' => true,
    'panel_ids' => [101, 102, 103, 104, 105, 106, 107, 108],
],
'routing_persistence' => [
    'mode' => 'fleet',
    'production_confirmed' => true,
    'panel_ids' => [101, 102, 103, 104, 105, 106, 107, 108],
],
~~~

Replace the sample numbers with the exact eight unique positive integer IDs. The order of IDs in the config does not matter; the backend compares the exact set after sorting. Outbound canary mode remains available separately with `mode => 'canary'`, `nonproduction_confirmed => true`, and `canary_panel_id`.

## Outbound creation workflow

1. Select the eight allowlisted panels.
2. Build or import the outbound. JaySub normalizes its tag to `JaySub-<name>` and avoids double-prefixing.
3. Run preview. All eight panels are preflighted; an invalid panel or tag conflict stops the entire operation.
4. Before the first write, raw `xraySetting` backups are created for every panel that needs a new outbound.
5. The panels are updated one by one and Xray health is verified. If a later panel fails, earlier successful panels are restored from their captured raw settings and verified.

Direct single-panel writes are intentionally denied in Fleet mode. The bulk endpoint must receive exactly the configured eight IDs.

## Routing priority 5/6 workflow

1. Select exactly the eight allowlisted panels and run preview.
2. The backend reads the raw `routing.rules` array from each panel.
3. The first four rules must match exactly, in the same order, across all eight panels. If not, preview fails and no writes occur.
4. Both priority 5 and 6 must exist, be non-protected routing rules, and point to different outbound/balancer targets.
5. Before any write, a raw routing backup is created for all eight panels.
6. Only the two rule objects at positions 5 and 6 are swapped. All other rules and the rest of `xraySetting` are preserved.
7. Each write is verified against the expected configuration and Xray health. If a panel fails, the current panel's save workflow attempts its own rollback, then all earlier successful panels are restored in reverse order.

The operation is a coordinated best-effort transaction with compensating rollback; separate remote panels cannot provide a true distributed atomic commit. Any `critical` result requires immediate manual inspection.

## Disable writes

Set the relevant section's `mode` to `disabled` or set `production_confirmed` to `false`. Generic routing CRUD remains locked by `RoutingSaveGuard::PERSIST_ENABLED`; the dedicated 5/6 swap and Outbound fleet writes are authorized only by their separate exact-eight-panel config gates.
