# Manual Test — Real-time list sync (T06)

Prerequisites: `composer dev` (inclui `reverb:start`), `.env` com `BROADCAST_CONNECTION=reverb` e `VITE_REVERB_*`, `npm run build`.

1. Start the app and log in as user A.
2. Open the list page in two browser tabs (Tab A and Tab B) with the same user.
3. In Tab A, add a new product; verify it appears in Tab B without reload.
4. In Tab A, edit/merge quantity, toggle `finish`, and delete an item; verify each mutation reflects in Tab B without reload.
5. Clear all / clear selected in Tab A; verify Tab B updates without reload.
6. Stop the Reverb process (`php artisan reverb:start`) to drop the WebSocket, mutate items in Tab B (or directly in DB), then restart Reverb.
7. Verify Tab A resyncs automatically after reconnect: displayed list matches persisted `items` for user A.
8. Install the PWA (standalone) and open the list; repeat steps 3 and 4 between the PWA and a web tab; verify both surfaces update without manual reload.
