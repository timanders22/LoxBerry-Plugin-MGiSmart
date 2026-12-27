<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'MG iSmart',
    'bibliothek' => 'html/mg_lib.php',
    'lage' => 'mg_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('mg.json' => '.backup.json'),
    'vorher' => function () { mg_nur_lesen(true); },
);
