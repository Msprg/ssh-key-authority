<?php
$migration_name = 'Sync every managed server once after the upgrade';

// Before this release a supervision run could write an old copy of a server row over the result of a sync
// that finished in the meantime, so the status of a server may not match what the last sync really did (and
// such a server has no retry scheduled). A status was also kept for as long as nothing asked for a sync.
// One sync of each managed server brings every status up to date. Servers that already have a sync of the
// whole server queued or a retry scheduled are left as they are; several processes may apply this at the same time.

$this->database->query("
INSERT INTO sync_request (server_id)
SELECT server.id FROM server
WHERE server.key_management = 'keys' AND server.deleted = 0
AND NOT EXISTS (SELECT 1 FROM (SELECT server_id FROM sync_request WHERE account_name IS NULL) pending WHERE pending.server_id = server.id)
");
