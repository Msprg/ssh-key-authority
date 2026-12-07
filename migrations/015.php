<?php
$migration_name = 'Add aliases of servers';

// Further names of the machine behind a server entry. A machine that is known under two names used to end
// up as two entries, which collide (same address, same host key) and are both refused by the sync. A name is
// either the hostname of an entry or an alias of one, never both; the application sees to that. Several
// processes may apply this at the same time.

$this->database->query("
CREATE TABLE IF NOT EXISTS `server_alias` (
  `hostname` varchar(150) NOT NULL,
  `server_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`hostname`),
  KEY `FK_server_alias_server` (`server_id`),
  CONSTRAINT `FK_server_alias_server` FOREIGN KEY (`server_id`) REFERENCES `server` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");
