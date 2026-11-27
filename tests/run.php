<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

// synthetic WAV (a chunk of odd size is followed by a pad byte)
function chunk($id, $data) {
    $c = $id.pack('V', strlen($data)).$data;
    if (strlen($data) % 2) {
        $c .= "\0";
    }
    return $c;
}

function wav($chunks) {
    $body = 'WAVE'.implode('', $chunks);
    return 'RIFF'.pack('V', strlen($body)).$body;
}

// PCM, 1 channel, 8000Hz, 16bit
$fmt = chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 16000, 2, 16));

// run php in a child process (for warnings, exit status and STDOUT/STDERR)
function runPHP($args, $stdin, $include_path = null, $cwd = null) {
    global $root;
    $cmd = array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting='.E_ALL,
                 '-d', 'include_path='.(is_null($include_path) ? get_include_path() : $include_path));
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes, is_null($cwd) ? $root : $cwd);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    return array($status, $stdout, $stderr);
}

// parse in a child process, return the chunks (ChunkID, ChunkSize, Data)
function parseWAV($data) {
    list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/WAV.php"; $w = new IO_WAV(); $w->parse(stream_get_contents(STDIN)); $r = array(); foreach ($w->_wavChunks as $c) { $r []= array($c["ChunkID"], $c["ChunkSize"], isset($c["Data"]) ? $c["Data"] : null); } echo serialize($r);'), $data);
    return array(unserialize($stdout), $stderr);
}

/*
 * chunk data is ChunkSize bytes (ChunkSize does not include the 8 byte header)
 */
list($chunks, $stderr) = parseWAV(wav(array($fmt, chunk('fact', pack('V', 1234)), chunk('data', 'abcdefghij'))));
check('data length: no warnings', '', $stderr);
check('data length: count', 3, count($chunks));
check('data length: fact', array('fact', 4, pack('V', 1234)), $chunks[1]);
check('data length: data', array('data', 10, 'abcdefghij'), $chunks[2]);
list($chunks, $stderr) = parseWAV(wav(array($fmt, chunk('data', ''))));
check('data length: empty data', array('data', 0, ''), $chunks[1]);

/*
 * a chunk of odd size is followed by a pad byte
 */
list($chunks, $stderr) = parseWAV(wav(array($fmt, chunk('LIST', 'INFOabc'), chunk('data', 'abcd'))));
check('odd size: no warnings', '', $stderr);
check('odd size: count', 3, count($chunks));
check('odd size: chunk', array('LIST', 7, 'INFOabc'), $chunks[1]);
check('odd size: next chunk', array('data', 4, 'abcd'), $chunks[2]);
list($chunks, $stderr) = parseWAV(wav(array($fmt, chunk('data', 'abc'))));
check('odd size: last chunk', array('data', 3, 'abc'), $chunks[1]);
check('odd size: last chunk count', 2, count($chunks));
// the pad byte of the last chunk may be missing
list($chunks, $stderr) = parseWAV(substr(wav(array($fmt, chunk('data', 'abc'))), 0, -1));
check('odd size: no pad at end', array('data', 3, 'abc'), $chunks[1]);
check('odd size: no pad at end count', 2, count($chunks));

/*
 * wavdump.php: usage and parse errors
 */
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php'), '');
check('wavdump no argument: exit status', 1, $status);
check('wavdump no argument: usage', 0, strpos($stdout, "Usage: php wavdump.php"));
$tmpfile = tempnam(sys_get_temp_dir(), 'iowav');
file_put_contents($tmpfile, 'RIFF'.pack('V', 4).'XXXX');
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-f', $tmpfile), '');
check('wavdump not WAVE: exit status', 1, $status);
check('wavdump not WAVE: no dump', '', $stdout);
check('wavdump not WAVE: message', "must be start with WAVE\n", $stderr);
file_put_contents($tmpfile, wav(array($fmt, chunk('data', 'abcd'))));
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-f', $tmpfile), '');
unlink($tmpfile);
check('wavdump: exit status', 0, $status);
check('wavdump: no warnings', '', $stderr);
check('wavdump: fmt', true, strpos($stdout, "FormatTag:1(PCM) Channels:1 SamplesPerSec:8000") !== false);
check('wavdump: data', true, strpos($stdout, "Chunk[1] ID:data Size:4\n    Data(size:4)\n") !== false);

/*
 * dump of a truncated data chunk (parse warns and keeps the chunk without Data)
 */
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/WAV.php"; $w = new IO_WAV(); $w->parse(stream_get_contents(STDIN)); $w->dump();'), substr(wav(array($fmt, chunk('data', 'abcdefgh'))), 0, -4));
check('truncated: exit status', 0, $status);
check('truncated: warning only from parse', "WARNING: getData: 48 < 44 + 8\n", $stderr);
check('truncated: dump', "Chunk[1] ID:data Size:8\n", substr($stdout, strpos($stdout, 'Chunk[1]')));

/*
 * Composer install: IO_Bit from vendor/autoload.php, repo not on include_path
 */
$proj = sys_get_temp_dir().'/iowav_'.getmypid();
@mkdir($proj.'/vendor', 0777, true);
$bitdir = dirname(dirname(stream_resolve_include_path('IO/Bit.php')));
file_put_contents($proj.'/vendor/autoload.php', '<?php
spl_autoload_register(function ($class) {
    foreach ('.var_export(array($bitdir, $root), true).' as $dir) {
        $file = $dir."/".str_replace("_", "/", $class).".php";
        if (is_readable($file)) { require_once $file; return; }
    }
});
');
file_put_contents($proj.'/test.wav', wav(array($fmt, chunk('data', 'abcd'))));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/wavdump.php', '-f', 'test.wav'), '', '.', $proj);
check('composer: sample exit status', 0, $status);
check('composer: sample output', true, strpos($stdout, "Chunk[1] ID:data Size:4") !== false);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $w = new IO_WAV(); $w->parse(file_get_contents("test.wav")); echo count($w->_wavChunks);'), '', '.', $proj);
check('composer: autoload', '2', $stdout);
unlink($proj.'/vendor/autoload.php');
rmdir($proj.'/vendor');

/*
 * sample run outside the repository top, IO_Bit on include_path
 */
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/wavdump.php', '-f', 'test.wav'), '', $bitdir, $proj);
check('outside: sample exit status', 0, $status);
check('outside: sample output', true, strpos($stdout, "Chunk[1] ID:data Size:4") !== false);
unlink($proj.'/test.wav');
rmdir($proj);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
