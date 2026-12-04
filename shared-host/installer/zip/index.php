<?php
// Signed temporary installation entry; replaced only by the authenticated product index.
header('Cache-Control: no-store, private');
header('Location: setup.php',true,303);
exit;
