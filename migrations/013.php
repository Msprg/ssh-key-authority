<?php
$migration_name = 'Add a sign of life of the sync daemon';

// One row that the sync daemon keeps up to date, so that the pages can say when it is not running. Several
// processes may apply this at the same time. The row starts with the current time: the daemon is given the
// usual grace period to start after the upgrade before anybody is told that it is missing.

$this->database->query("
CREATE TABLE IF NOT EXISTS `sync_daemon` (
  `id` tinyint unsigned NOT NULL PRIMARY KEY,
  `started` datetime NOT NULL,
  `last_seen` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");
$this->database->query("
INSERT IGNORE INTO `sync_daemon` (id, started, last_seen) VALUES (1, UTC_TIMESTAMP(), UTC_TIMESTAMP())
");
