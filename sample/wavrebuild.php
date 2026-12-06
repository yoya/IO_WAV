<?php

require_once dirname(__FILE__).'/../IO/WAV.php';

$options = getopt("f:");

function usage() {
    echo "Usage: php wavrebuild.php -f <wavfile>".PHP_EOL;
    echo "ex) php wavrebuild.php -f test.wav > out.wav".PHP_EOL;
}

if (isset($options['f']) === false) {
    usage();
    exit(1);
}
$wavfile = $options['f'];

if ($wavfile === "-") {
    $wavfile = "php://stdin";
} else if (is_readable($wavfile) === false) {
    usage();
    exit(1);
}

$wavdata = file_get_contents($wavfile);

$wav = new IO_WAV();
try {
    $wav->parse($wavdata);
    $out = $wav->build();
} catch (Exception $e) {
    fprintf(STDERR, "%s".PHP_EOL, $e->getMessage());
    exit(1);
}
echo $out;

exit(0);
