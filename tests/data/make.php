<?php
/*
 * generate the synthetic test data in this directory (RIFF/WAVE, built from the spec)
 * usage: php tests/data/make.php
 *   every run writes the same bytes.
 */

$dir = dirname(__FILE__);

// a chunk of odd size is followed by a pad byte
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

// WAVEFORMAT (14 bytes) + wBitsPerSample (16 bytes, PCMWAVEFORMAT)
function fmt16($tag, $channels, $rate, $bits) {
    $block = $channels * $bits / 8;
    return pack('vvVVvv', $tag, $channels, $rate, $rate * $block, $block, $bits);
}

$files = array();

/*
 * pcm16.wav: PCM 2ch 44100Hz 16bit, LIST/INFO, an odd size JUNK chunk
 * (pad byte), data of 10 frames.
 */
$data = '';
for ($i = 0; $i < 10; $i++) {
    $data .= pack('vv', ($i * 1000) & 0xFFFF, (-$i * 1000) & 0xFFFF);
}
$files['pcm16.wav'] = wav(array(chunk('fmt ', fmt16(1, 2, 44100, 16)),
                                chunk('LIST', 'INFO'.chunk('INAM', "test\0").chunk('ISFT', "make\0")),
                                chunk('JUNK', 'odd'),
                                chunk('data', $data)));

/*
 * pcm8_odd.wav: PCM 1ch 8000Hz 8bit, odd size data (pad byte), a chunk after it
 */
$files['pcm8_odd.wav'] = wav(array(chunk('fmt ', fmt16(1, 1, 8000, 8)),
                                   chunk('data', "\x80\x90\xA0\x70\x60"),
                                   chunk('cue ', pack('V', 0))));

/*
 * extensible.wav: WAVE_FORMAT_EXTENSIBLE (40 bytes, cbSize 22), 24 bit in
 * 24 bit container, front left / right, KSDATAFORMAT_SUBTYPE_PCM, fact chunk
 */
$guid = pack('VvvC8', 0x00000001, 0x0000, 0x0010, 0x80, 0x00, 0x00, 0xAA, 0x00, 0x38, 0x9B, 0x71);
$fmt = fmt16(0xFFFE, 2, 48000, 24).pack('vvV', 22, 24, 0x3).$guid;
$files['extensible.wav'] = wav(array(chunk('fmt ', $fmt),
                                     chunk('fact', pack('V', 2)),
                                     chunk('data', str_repeat("\x01\x02\x03\x04\x05\x06", 2))));

/*
 * adpcm.wav: Microsoft ADPCM (50 bytes, cbSize 32): wSamplesPerBlock,
 * wNumCoef and the 7 standard coefficient pairs, fact, one 256 byte block
 */
$coef = pack('s14', 256, 0, 512, -256, 0, 0, 192, 64, 240, 0, 460, -208, 392, -232);
$fmt = pack('vvVVvv', 2, 1, 8000, 4096, 256, 4).pack('vvv', 32, 500, 7).$coef;
$files['adpcm.wav'] = wav(array(chunk('fmt ', $fmt),
                                chunk('fact', pack('V', 500)),
                                chunk('data', str_repeat("\x11", 256))));

/*
 * float.wav: IEEE float (WAVEFORMATEX, 18 bytes, cbSize 0)
 */
$files['float.wav'] = wav(array(chunk('fmt ', fmt16(3, 1, 22050, 32).pack('v', 0)),
                                chunk('fact', pack('V', 2)),
                                chunk('data', pack('g2', 0.5, -0.25))));

/*
 * waveformat14.wav: mu-law with the 14 byte WAVEFORMAT (no wBitsPerSample)
 */
$files['waveformat14.wav'] = wav(array(chunk('fmt ', pack('vvVVv', 7, 1, 8000, 8000, 1)),
                                       chunk('data', "\xFF\x7F\x00")));

/*
 * pcm_fmt18.wav: PCM with an 18 byte fmt (a warning: too long for PCM)
 */
$files['pcm_fmt18.wav'] = wav(array(chunk('fmt ', fmt16(1, 1, 8000, 16).pack('v', 0)),
                                    chunk('data', "\x00\x01")));

/*
 * broken inputs
 */
$p = $files['pcm16.wav'];
$files['truncated.wav'] = substr($p, 0, strlen($p) - 8);          // inside data
$files['not_wave.wav'] = substr($p, 0, 8).'AVI '.substr($p, 12);

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
