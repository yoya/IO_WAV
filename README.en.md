IO_WAV
======

Japanese version: [README.md](README.md)

A PHP library for parsing and dumping the chunk structure of RIFF/WAVE (extension .wav). It requires IO_Bit.
It reads the list of chunks and the contents of the fmt chunk into arrays (parse), and dumps them (dump).
The current `build()` does not write WAV chunks. It is an early prototype.
Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_wav
```

Run the sample at the top of the project where you installed it with Composer (IO_Bit is loaded from `vendor/autoload.php` in the current directory).

# Usage

- wavdump.php (dump of the chunk structure)

```
% php vendor/yoya/io_wav/sample/wavdump.php -f test.wav
RIFF container Length:16062
WAVE Chunks(count:3)
Chunk[0] ID:fmt  Size:16
    FormatTag:1(PCM) Channels:1 SamplesPerSec:8000
    AvgBytesPerSec:16000 BlockAlign:2 BitsPerSample:16
Chunk[1] ID:LIST Size:17
    Data(size:17)
Chunk[2] ID:data Size:16000
    Data(size:16000)
```

- Using it from PHP (prints the format and the size of the data chunk)

```php
<?php
require 'vendor/autoload.php';

$wav = new IO_WAV();
$wav->parse(file_get_contents('test.wav'));
foreach ($wav->_wavChunks as $chunk) {
    switch ($chunk['ChunkID']) {
    case 'fmt ':
        echo "format:".$wav->getFormatName($chunk['FormatTag'])." channels:".$chunk['Channels']." rate:".$chunk['SamplesPerSec']." bits:".$chunk['BitsPerSample'].PHP_EOL;
        break;
    case 'data':
        echo "data:".strlen($chunk['Data'])." bytes".PHP_EOL;
        break;
    }
}
```

```
% php info.php
format:PCM channels:1 rate:8000 bits:16
data:16000 bytes
```

# Design

| Class | Role |
|---|---|
| `IO_WAV` | The whole WAV file. `parse()` and `dump()` |
| `IO_Bit` (separate package) | Byte and bit level reading |

- `parse()` stores the result in properties.
  - `_RIFFLength`: the size in the RIFF header. Data starting directly with `WAVE` (without `RIFF`) is also accepted; then it is `false`
  - `_wavChunks`: the array of chunks. Every chunk has `ChunkID`, `ChunkSize` (not including the 8 byte chunk header), `_chunkOffset` (position from the start of the file) and `_chunkSize`
- Contents of each chunk
  - `fmt `: `FormatTag`, `Channels`, `SamplesPerSec`, `AvgBytesPerSec`, `BlockAlign`. `BitsPerSample` is also read when the chunk is larger than 14 bytes, and `cbSize` when larger than 16 bytes. When larger than 18 bytes, `SamplesPerBlock` and `NumCoef` are read for ADPCM (2), and `ValidBitsPerSample`, `ChannelMask` and `SubFormat` (16 byte GUID) as WAVEFORMATEXTENSIBLE for any other `FormatTag`
  - Others (`data`, `fact`, `LIST` and so on): the contents as they are in `Data`
- The pad byte after a chunk of odd size is skipped.
- `getFormatName()` gives the name of a `FormatTag` value (`PCM`, `ADPCM`, `IEEE_FLOAT`, `ALAW`, `MULAW`, `MPEGLAYER3`, `SWF_ADPCM`, `EXTENSIBLE` and so on). An unknown value gives `Unknown WAVE_FORMAT`.
- `parse()` throws an Exception when the data does not start with `WAVE` (or `RIFF` and the size followed by `WAVE`). wavdump.php prints the message to STDERR and exits with status 1.
- When the data ends in the middle of a chunk, `parse()` prints `WARNING: ...` to STDERR, adds that chunk with what could be read (without `Data`) and stops.

# Known limitations

- Reading and dumping only. `build()` does not write WAV chunks (it refers to an undefined property; it only gives warnings and outputs nothing).
- When the fmt chunk is larger than 18 bytes, every format other than ADPCM is read as WAVEFORMATEXTENSIBLE. The extension of MPEGLAYER3 and others is not interpreted correctly, and when the chunk is shorter than 40 bytes the contents of the next chunk are read as well.
- The ADPCM coefficients (`NumCoef` of them) are not read.
- The contents of `fact`, `LIST` and others are not interpreted; they are kept as `Data`.
- The size in the RIFF header is not checked against the file size.
- `parse()` writes warnings directly to STDERR.
- For data not starting with `RIFF`, the value of `RIFF container Length:` in the dump is empty.
- wavdump.php accepts `-h`, but the output does not change.
- Calling `parse()` twice on the same object appends to `_wavChunks`.
- RF64 (starting with `RF64`) is not supported. `parse()` throws the Exception `must be start with WAVE`.
- A WAV written without knowing its size (for example output to a pipe, with the RIFF and `data` sizes set to 0xFFFFFFFF) cannot be read. At the `data` chunk, `parse()` gives `WARNING: ...`, adds the chunk without `Data` and stops reading.

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path.

# Reference

- http://pwiki.awm.jp/~yoya/?WAV
- https://docs.microsoft.com/en-us/windows/win32/api/mmeapi/ns-mmeapi-waveformatex

# More detail

- https://github.com/yoya/IO_WAV/wiki

## Use of IO_Bit

Chunk sizes and sample rates are read with `getUI32LE()`.
When running without Composer, add the directories where the libraries are placed to the PHP `include_path`.

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
