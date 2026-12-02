<?php
$migration_name = 'Make room for long key type names of external keys';

// "sk-ecdsa-sha2-nistp256@openssh.com", the type of an ECDSA key on a FIDO token, has 34 characters and did
// not fit into 30, so such keys could not be recorded. Several processes may apply this at the same time;
// setting the same definition again changes nothing.

$this->database->query("
ALTER TABLE `external_key` MODIFY `type` varchar(64) NOT NULL
");
