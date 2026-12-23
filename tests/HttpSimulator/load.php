<?php

require __DIR__.'/../../vendor/autoload.php';
foreach (['SimConnection', 'SqlServer', 'SimTerminal', 'Harness', 'Fixture'] as $c) {
    require_once __DIR__."/$c.php";
}
