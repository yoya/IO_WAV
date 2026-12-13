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

/*
 * test data (tests/data/make.php): values from the RIFF/WAVE spec / the generator
 */
$datadir = $root.'/tests/data';
require_once 'IO/WAV.php';
$errors = array();
set_error_handler(function ($errno, $errstr) use (&$errors) { $errors[] = $errstr; return true; });
function dataFile($name) {
    global $datadir;
    return file_get_contents("$datadir/$name");
}
function parseFile($name) {
    global $datadir;
    $wav = new IO_WAV();
    $wav->parse(file_get_contents("$datadir/$name"));
    return $wav;
}
// chunk fields without Data (checked separately)
function fields($chunk) {
    unset($chunk['Data']);
    return $chunk;
}
function ids($wav) {
    return array_map(function ($c) { return array($c['ChunkID'], $c['ChunkSize'], $c['_chunkOffset']); }, $wav->_wavChunks);
}

// pcm16.wav
$wav = parseFile('pcm16.wav');
check('pcm16: RIFF length', filesize("$datadir/pcm16.wav") - 8, $wav->_RIFFLength);
check('pcm16: chunks (offset, odd size + pad)', array(array('fmt ', 16, 12), array('LIST', 32, 36), array('JUNK', 3, 76), array('data', 40, 88)), ids($wav));
check('pcm16: fmt', array('_chunkOffset' => 12, '_chunkSize' => 16, 'ChunkID' => 'fmt ', 'ChunkSize' => 16, 'FormatTag' => 1, 'Channels' => 2,
                          'SamplesPerSec' => 44100, 'AvgBytesPerSec' => 176400, 'BlockAlign' => 4, 'BitsPerSample' => 16), $wav->_wavChunks[0]);
check('pcm16: LIST data', 'INFO'."INAM".pack('V', 5)."test\0\0"."ISFT".pack('V', 5)."make\0\0", $wav->_wavChunks[1]['Data']);
check('pcm16: JUNK data', 'odd', $wav->_wavChunks[2]['Data']);
check('pcm16: data frame 9', pack('vv', 9000, (-9000) & 0xFFFF), substr($wav->_wavChunks[3]['Data'], 36, 4));
// pcm8_odd.wav: odd size data, then a chunk after the pad byte
$wav = parseFile('pcm8_odd.wav');
check('pcm8: chunks', array(array('fmt ', 16, 12), array('data', 5, 36), array('cue ', 4, 50)), ids($wav));
check('pcm8: fmt', array(1, 1, 8000, 8000, 1, 8), array_values(array_slice(fields($wav->_wavChunks[0]), 4)));
check('pcm8: data', "\x80\x90\xA0\x70\x60", $wav->_wavChunks[1]['Data']);
check('pcm8: chunk after pad', pack('V', 0), $wav->_wavChunks[2]['Data']);
// extensible.wav
$wav = parseFile('extensible.wav');
check('extensible: chunks', array(array('fmt ', 40, 12), array('fact', 4, 60), array('data', 12, 72)), ids($wav));
check('extensible: fmt', array('FormatTag' => 0xFFFE, 'Channels' => 2, 'SamplesPerSec' => 48000, 'AvgBytesPerSec' => 288000, 'BlockAlign' => 6,
                               'BitsPerSample' => 24, 'cbSize' => 22, 'ValidBitsPerSample' => 24, 'ChannelMask' => 3,
                               'SubFormat' => "\x01\x00\x00\x00\x00\x00\x10\x00\x80\x00\x00\xAA\x00\x38\x9B\x71"),
      array_slice($wav->_wavChunks[0], 4));
check('extensible: fact', pack('V', 2), $wav->_wavChunks[1]['Data']);
// adpcm.wav
$wav = parseFile('adpcm.wav');
check('adpcm: chunks', array(array('fmt ', 50, 12), array('fact', 4, 70), array('data', 256, 82)), ids($wav));
check('adpcm: fmt', array('FormatTag' => 2, 'Channels' => 1, 'SamplesPerSec' => 8000, 'AvgBytesPerSec' => 4096, 'BlockAlign' => 256,
                          'BitsPerSample' => 4, 'cbSize' => 32, 'SamplesPerBlock' => 500, 'NumCoef' => 7),
      array_slice($wav->_wavChunks[0], 4));
check('adpcm: data', str_repeat("\x11", 256), $wav->_wavChunks[2]['Data']);
// float.wav: WAVEFORMATEX with cbSize 0
$wav = parseFile('float.wav');
check('float: fmt', array('FormatTag' => 3, 'Channels' => 1, 'SamplesPerSec' => 22050, 'AvgBytesPerSec' => 88200, 'BlockAlign' => 4,
                          'BitsPerSample' => 32, 'cbSize' => 0), array_slice($wav->_wavChunks[0], 4));
check('float: data', array(0.5, -0.25), array_values(unpack('g2', $wav->_wavChunks[2]['Data'])));
// waveformat14.wav: no wBitsPerSample
$wav = parseFile('waveformat14.wav');
check('waveformat14: fmt', array('FormatTag' => 7, 'Channels' => 1, 'SamplesPerSec' => 8000, 'AvgBytesPerSec' => 8000, 'BlockAlign' => 1),
      array_slice($wav->_wavChunks[0], 4));
check('waveformat14: data after the pad byte', array(array('fmt ', 14, 12), array('data', 3, 34)), ids($wav));
check('parse warnings', array(), $errors);
check('format names', array('PCM', 'ADPCM', 'IEEE_FLOAT', 'MULAW', 'EXTENSIBLE', 'Unknown WAVE_FORMAT'),
      array_map(function ($t) use ($wav) { return $wav->getFormatName($t); }, array(1, 2, 3, 7, 0xFFFE, 0x1234)));

// dump of every data file: no PHP warnings
$dumps = array();
foreach (array('pcm16.wav', 'pcm8_odd.wav', 'extensible.wav', 'adpcm.wav', 'float.wav', 'waveformat14.wav') as $name) {
    $wav = parseFile($name);
    ob_start();
    $wav->dump();
    $dumps[$name] = ob_get_clean();
    ob_start();
    $wav->dump(array('hexdump' => true));
    ob_end_clean();
    check("dump $name: warnings", array(), $errors);
    check("dump $name: RIFF length", 0, strpos($dumps[$name], "RIFF container Length:".(filesize("$datadir/$name") - 8)."\n"));
}
check('dump pcm16', "WAVE Chunks(count:4)\nChunk[0] ID:fmt  Size:16\n    FormatTag:1(PCM) Channels:2 SamplesPerSec:44100\n    AvgBytesPerSec:176400 BlockAlign:4 BitsPerSample:16\n"
      ."Chunk[1] ID:LIST Size:32\n    Data(size:32)\nChunk[2] ID:JUNK Size:3\n    Data(size:3)\nChunk[3] ID:data Size:40\n    Data(size:40)\n",
      substr($dumps['pcm16.wav'], strlen("RIFF container Length:128\n")));
check('dump extensible', true, strpos($dumps['extensible.wav'], "    cbSize:22\n    ValidBitsPerSample:24 ChannelMask:3\n    SubFormat:0100 0000 0000 1000 8000 00aa 0038 9b71 \n") !== false);
check('dump adpcm', true, strpos($dumps['adpcm.wav'], "    cbSize:32\n    SamplesPerBlock:500 NumCoef:7\n") !== false);
check('dump float', true, strpos($dumps['float.wav'], "FormatTag:3(IEEE_FLOAT)") !== false && strpos($dumps['float.wav'], "    cbSize:0\n") !== false);
check('dump waveformat14', true, strpos($dumps['waveformat14.wav'], "    AvgBytesPerSec:8000 BlockAlign:1\nChunk[1]") !== false);
restore_error_handler();

// PCM with an 18 byte fmt: a warning on STDERR, cbSize read
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-f', "$datadir/pcm_fmt18.wav"), '');
check('pcm_fmt18: exit status', 0, $status);
check('pcm_fmt18: warning', "Warning: too long fmt chunk for audio format PCM\n", $stderr);
check('pcm_fmt18: dump', true, strpos($stdout, "BitsPerSample:16\n    cbSize:0\nChunk[1] ID:data Size:2\n") !== false);

// broken input
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-f', "$datadir/truncated.wav"), '');
check('truncated: exit status', 0, $status);
check('truncated: warning', "WARNING: getData: 128 < 96 + 40\n", $stderr);
check('truncated: chunks', true, strpos($stdout, "WAVE Chunks(count:4)\n") !== false);
check('truncated: data chunk without Data', "Chunk[3] ID:data Size:40\n", substr($stdout, strpos($stdout, 'Chunk[3]')));
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-f', "$datadir/not_wave.wav"), '');
check('not_wave: exit status', 1, $status);
check('not_wave: message', "must be start with WAVE\n", $stderr);
// every prefix of pcm16.wav: an exception (no WAVE), a parse, or a warning; never a hang or a PHP warning
list($status, $stdout, $stderr) = runPHP(array('-r', '
require "IO/WAV.php";
$warnings = 0;
set_error_handler(function () use (&$warnings) { $warnings++; return true; });
$data = file_get_contents($argv[1]);
$r = array();
for ($n = 0; $n < strlen($data); $n++) {
    $w = new IO_WAV();
    try {
        $w->parse(substr($data, 0, $n));
        $r[] = count($w->_wavChunks);
    } catch (Exception $e) {
        $r[] = "e";
    }
}
echo implode(",", $r)."|$warnings";', "$datadir/pcm16.wav"), '');
$expect = array();
for ($n = 0; $n < 136; $n++) {
    // RIFF header and WAVE: 12 bytes; then chunks start at 12, 36, 76, 88
    $expect[] = ($n < 12) ? 'e' : (($n < 20) ? 0 : (($n < 44) ? 1 : (($n < 84) ? 2 : (($n < 96) ? 3 : 4))));
}
check('pcm16 prefixes: chunk counts', implode(',', $expect).'|0', $stdout);
// a prefix ending inside a chunk body (fmt 16, LIST 32, JUNK 3, data 40 bytes) warns
check('pcm16 prefixes: truncated chunk warnings', 16 + 32 + 3 + 40, substr_count($stderr, "WARNING: get"));

// wavdump -h on the data files: exit status 0, no warnings
foreach (array('pcm16.wav', 'pcm8_odd.wav', 'extensible.wav', 'adpcm.wav', 'float.wav', 'waveformat14.wav') as $name) {
    list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-f', "$datadir/$name"), '');
    check("wavdump $name: exit status", 0, $status);
    check("wavdump $name: stderr", '', $stderr);
    check("wavdump $name: output", $dumps[$name], $stdout);
    list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-h', '-f', "$datadir/$name"), '');
    check("wavdump -h $name: exit status", 0, $status);
    check("wavdump -h $name: stderr", '', $stderr);
}

/*
 * -h: hexdump of the RIFF header and of each chunk (header, data, pad byte)
 */
// hexdump lines (column header and 0x... rows) removed
function stripHexdump($out) {
    return preg_replace('/^(             0  1  2 .*|0x[0-9a-f]{8} .*)\n/m', '', $out);
}
list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-h', '-f', "$datadir/pcm8_odd.wav"), '');
check('wavdump -h pcm8_odd: RIFF header', true, strpos($stdout, "RIFF container Length:54\n             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n0x00000000  52 49 46 46 36 00 00 00  57 41 56 45 ") !== false);
// data chunk at 36: header, 5 bytes, pad byte
check('wavdump -h pcm8_odd: data chunk', true, strpos($stdout, "    Data(size:5)\n             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n0x00000020              64 61 74 61  05 00 00 00 80 90 a0 70      data       p\n0x00000030  60 00 ") !== false);
check('wavdump -h pcm8_odd: hexdump count', 4, substr_count($stdout, "0123456789abcdef\n"));
foreach (array('pcm16.wav', 'pcm8_odd.wav', 'extensible.wav', 'adpcm.wav', 'float.wav', 'waveformat14.wav') as $name) {
    list($status, $stdout, $stderr) = runPHP(array('sample/wavdump.php', '-h', '-f', "$datadir/$name"), '');
    check("wavdump -h $name: same dump without the hexdump", $dumps[$name], stripHexdump($stdout));
    check("wavdump -h $name: a hexdump per chunk and the header", count(parseFile($name)->_wavChunks) + 1, substr_count($stdout, "0123456789abcdef\n"));
}
// dump(): WAVE without RIFF header (4 bytes), truncated chunk (to the end of the input)
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/WAV.php"; $w = new IO_WAV(); $w->parse(stream_get_contents(STDIN)); $w->dump(array("hexdump" => true));'), substr(wav(array($fmt, chunk('data', 'abcdefgh'))), 8, -4));
check('dump hexdump: exit status', 0, $status);
check('dump hexdump: WAVE only header', true, strpos($stdout, "RIFF container Length:\n             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n0x00000000  57 41 56 45  ") !== false);
check('dump hexdump: truncated chunk', true, strpos($stdout, "Chunk[1] ID:data Size:8\n             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n0x00000010                                       64 61 74 61              data\n0x00000020  08 00 00 00 61 62 63 64  ") !== false);

/*
 * build: round trip of the data files
 */
set_error_handler(function ($errno, $errstr) use (&$errors) { $errors[] = $errstr; return true; });
foreach (array('pcm16.wav', 'pcm8_odd.wav', 'extensible.wav', 'adpcm.wav', 'float.wav', 'waveformat14.wav') as $name) {
    $data = file_get_contents("$datadir/$name");
    $wav = new IO_WAV();
    $wav->parse($data);
    check("build $name: round trip", md5($data), md5($wav->build()));
}
check('build: warnings', array(), $errors);
restore_error_handler();
// pcm_fmt18.wav (parse warns on STDERR), WAVE without RIFF header, a non-zero pad byte
$roundtrip = 'require "IO/WAV.php"; $d = stream_get_contents(STDIN); $w = new IO_WAV(); $w->parse($d); echo ($w->build() === $d) ? "same" : bin2hex($w->build());';
list($status, $stdout, $stderr) = runPHP(array('-r', $roundtrip), file_get_contents("$datadir/pcm_fmt18.wav"));
check('build pcm_fmt18: round trip', 'same', $stdout);
list($status, $stdout, $stderr) = runPHP(array('-r', $roundtrip), substr(wav(array($fmt, chunk('data', 'abcd'))), 8));
check('build WAVE only: round trip', 'same', $stdout);
list($status, $stdout, $stderr) = runPHP(array('-r', $roundtrip), wav(array($fmt, 'JUNK'.pack('V', 3).'abcX', chunk('data', 'abcd'))));
check('build non-zero pad byte: round trip', 'same', $stdout);
// the pad byte missing at the end of the input is written as 0
list($status, $stdout, $stderr) = runPHP(array('-r', $roundtrip), substr(wav(array($fmt, chunk('data', 'abc'))), 0, -1));
check('build no pad at end: pad added', bin2hex(wav(array($fmt, chunk('data', 'abc')))), $stdout);

/*
 * build: edited values, ChunkSize and RIFF length recomputed
 */
$wav = parseFile('pcm8_odd.wav');
$wav->_wavChunks[0]['SamplesPerSec'] = 11025;
$wav->_wavChunks[0]['AvgBytesPerSec'] = 11025;
$wav->_wavChunks[1]['Data'] = "\x80\x81\x82\x83\x84\x85"; // 5 -> 6 bytes, no pad byte
$wav->_wavChunks[] = array('ChunkID' => 'LIST', 'Data' => 'INFOx'); // new chunk, 0 pad byte
$out = $wav->build();
check('build edited: output', wav(array(chunk('fmt ', pack('vvVVvv', 1, 1, 11025, 11025, 1, 8)), chunk('data', "\x80\x81\x82\x83\x84\x85"),
                                        chunk('cue ', pack('V', 0)), chunk('LIST', 'INFOx'))), $out);
$wav2 = new IO_WAV();
$wav2->parse($out);
check('build edited: parsed again', array(array('fmt ', 16, 12), array('data', 6, 36), array('cue ', 4, 50), array('LIST', 5, 62)), ids($wav2));
check('build edited: RIFF length', strlen($out) - 8, $wav2->_RIFFLength);
// adpcm.wav: fmt fields are written, the coefficients after them are kept
$wav = parseFile('adpcm.wav');
$wav->_wavChunks[0]['SamplesPerBlock'] = 499;
$out = $wav->build();
$wav2 = new IO_WAV();
$wav2->parse($out);
check('build adpcm edited: SamplesPerBlock', 499, $wav2->_wavChunks[0]['SamplesPerBlock']);
check('build adpcm edited: coefficients kept', substr(dataFile('adpcm.wav'), 12 + 8 + 22, 28), substr($out, 12 + 8 + 22, 28));
// what build can not carry over: an exception
function buildThrows($wav) {
    try {
        $wav->build();
    } catch (Exception $e) {
        return $e->getMessage();
    }
    return 'no exception';
}
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/WAV.php"; $w = new IO_WAV(); $w->parse(stream_get_contents(STDIN)); try { $w->build(); echo "no exception"; } catch (Exception $e) { echo $e->getMessage(); }'), file_get_contents("$datadir/truncated.wav"));
check('build truncated: exception', 'build: chunk[3](data) is truncated in the input', $stdout);
$wav = parseFile('pcm16.wav');
$wav->_wavChunks[] = array('ChunkID' => 'abc', 'Data' => '');
check('build bad ChunkID: exception', 'build: chunk[4] has no 4 byte ChunkID', buildThrows($wav));
$wav = parseFile('pcm16.wav');
unset($wav->_wavChunks[3]['Data']);
check('build no Data: exception', 'build: chunk[3](data) has no Data', buildThrows($wav));
// fmt of 14 bytes with BitsPerSample added: more than the input has
$wav = parseFile('waveformat14.wav');
$wav->_wavChunks[0]['BitsPerSample'] = 8;
check('build fmt fields too long: exception', 'build: chunk[0](fmt ) fields (16 bytes) exceed the chunk size(14) in the input', buildThrows($wav));

/*
 * sample/wavrebuild.php
 */
list($status, $stdout, $stderr) = runPHP(array('sample/wavrebuild.php'), '');
check('wavrebuild no argument: exit status', 1, $status);
check('wavrebuild no argument: usage', 0, strpos($stdout, "Usage: php wavrebuild.php"));
list($status, $stdout, $stderr) = runPHP(array('sample/wavrebuild.php', '-f', "$datadir/pcm16.wav"), '');
check('wavrebuild: exit status', array(0, ''), array($status, $stderr));
check('wavrebuild: output', md5(dataFile('pcm16.wav')), md5($stdout));
list($status, $stdout, $stderr) = runPHP(array('sample/wavrebuild.php', '-f', '-'), dataFile('extensible.wav'));
check('wavrebuild stdin: output', md5(dataFile('extensible.wav')), md5($stdout));
list($status, $stdout, $stderr) = runPHP(array('sample/wavrebuild.php', '-f', "$datadir/truncated.wav"), '');
check('wavrebuild truncated: exit status', 1, $status);
check('wavrebuild truncated: message', "WARNING: getData: 128 < 96 + 40\nbuild: chunk[3](data) is truncated in the input\n", $stderr);
check('wavrebuild truncated: no output', '', $stdout);
list($status, $stdout, $stderr) = runPHP(array('sample/wavrebuild.php', '-f', "$datadir/not_wave.wav"), '');
check('wavrebuild not_wave: exit status', array(1, "must be start with WAVE\n"), array($status, $stderr));

// Reusing the parser must give the same output as parsing the second file alone.
$used = new IO_WAV();
$used->parse(file_get_contents(__DIR__.'/data/extensible.wav'));
$second = file_get_contents(__DIR__.'/data/pcm16.wav');
$used->parse($second);
$fresh = new IO_WAV();
$fresh->parse($second);
check('parse twice: second file only', $fresh->build(), $used->build());

// The next chunk and the pad byte are not part of fmt.
foreach ([[0x55, 12, 12], [0xfffe, 22, 10], [0xfffe, 4, 22], [2, 4, 3], [2, 2, 4]] as $case) {
    list($tag, $cb, $n) = $case;
    $body = pack('vvVVvvv', $tag, 2, 44100, 16000, 1, 0, $cb).str_repeat("x", $n);
    $bytes = wav([chunk('fmt ', $body), chunk('data', str_repeat('A', 32))]);
    $w = new IO_WAV();
    $w->parse($bytes);
    $f = $w->_wavChunks[0];
    check("fmt extension $tag/$cb/$n", false, isset($f['SubFormat']) || isset($f['SamplesPerBlock']));
    check("fmt round trip $tag/$cb/$n", $bytes, $w->build());
    ob_start();
    $w->dump();
    check("fmt dump $tag/$cb/$n", false, strpos(ob_get_clean(), 'SubFormat:'));
}

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
