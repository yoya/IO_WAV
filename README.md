IO_WAV
======

English version: [README.en.md](README.en.md)

RIFF/WAVE (拡張子 .wav) のチャンク構造を解析・ダンプする PHP ライブラリです。IO_Bit が必要です。
チャンクの並びと fmt チャンクの中身を配列に読み込み (parse)、ダンプし (dump) ます。
現在の `build()` は WAV のチャンクを書き出す実装になっていません。初期の試作です。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_wav
```

サンプルは、Composer で入れたプロジェクトのトップで動かして下さい (IO_Bit をカレントディレクトリの `vendor/autoload.php` から読みます)。

# Usage

- wavdump.php (チャンク構造のダンプ)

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

- PHP から使う例 (フォーマットと data チャンクの大きさを出す)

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

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_WAV` | WAV ファイル全体。`parse()` と `dump()` |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み込み |

- `parse()` の結果はプロパティに入ります。
  - `_RIFFLength`: RIFF ヘッダのサイズ。先頭が `RIFF` でなく、いきなり `WAVE` で始まるデータも受け付け、そのときは `false` です
  - `_wavChunks`: チャンクの配列。どのチャンクも `ChunkID`, `ChunkSize` (8 バイトのチャンクヘッダを含まない大きさ)、`_chunkOffset` (ファイル先頭からの位置)、`_chunkSize` を持ちます
- チャンクごとの中身
  - `fmt `: `FormatTag`, `Channels`, `SamplesPerSec`, `AvgBytesPerSec`, `BlockAlign`。チャンクが 14 バイトより大きいと `BitsPerSample`、16 バイトより大きいと `cbSize` も読みます。18 バイトより大きいときは、`FormatTag` が ADPCM (2) なら `SamplesPerBlock`, `NumCoef`、それ以外は WAVEFORMATEXTENSIBLE として `ValidBitsPerSample`, `ChannelMask`, `SubFormat` (16 バイトの GUID) を読みます
  - それ以外 (`data`, `fact`, `LIST` など): 中身をそのまま `Data` に
- 大きさが奇数のチャンクの後ろにある詰め物の 1 バイトは読み飛ばします。
- `getFormatName()` は `FormatTag` の値から名前 (`PCM`, `ADPCM`, `IEEE_FLOAT`, `ALAW`, `MULAW`, `MPEGLAYER3`, `SWF_ADPCM`, `EXTENSIBLE` など) を引きます。知らない値は `Unknown WAVE_FORMAT` です。
- 先頭が `WAVE` (または `RIFF` とサイズの後に `WAVE`) でないとき、`parse()` は Exception を投げます。wavdump.php はメッセージを STDERR に出し、終了コード 1 で終わります。
- チャンクの途中でデータが切れているときは、`parse()` は `WARNING: ...` を STDERR に出し、そのチャンクを読めたところまで (`Data` は無し) 加えて読み込みを終えます。

# 既知の制限

- 読み込みとダンプだけです。`build()` は WAV のチャンクを書き出しません (中で未定義のプロパティを参照していて、警告が出るだけで何も出力しません)。
- fmt チャンクが 18 バイトより大きいと、ADPCM 以外はすべて WAVEFORMATEXTENSIBLE として読みます。MPEGLAYER3 などの拡張部分は正しく解釈されず、チャンクが 40 バイトより短いと次のチャンクの中身まで読んでしまいます。
- ADPCM の係数 (`NumCoef` 個) は読みません。
- `fact`, `LIST` などの中身は解釈せず、`Data` のまま持ちます。
- RIFF ヘッダのサイズがファイルの大きさと合っているかは確かめません。
- `parse()` は警告を STDERR に直接書きます。
- 先頭が `RIFF` でないデータでは、dump の `RIFF container Length:` の値が空になります。
- wavdump.php の `-h` は受け付けますが、出力は変わりません。
- 同じオブジェクトで `parse()` を 2 回呼ぶと、`_wavChunks` に追記されます。
- RF64 (先頭が `RF64`) は読めません。`parse()` は `must be start with WAVE` の Exception を投げます。
- 大きさが決まらないまま書き出された WAV (パイプへの出力などで、RIFF や `data` のサイズが 0xFFFFFFFF) は読めません。`data` チャンクで `WARNING: ...` を出し、`Data` の無いチャンクを加えて読み込みを終えます。

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit は `vendor/` (composer install した場合) か include_path から読みます。

# Reference

- http://pwiki.awm.jp/~yoya/?WAV
- https://docs.microsoft.com/en-us/windows/win32/api/mmeapi/ns-mmeapi-waveformatex

# More detail

- https://github.com/yoya/IO_WAV/wiki

## IO_Bit の利用箇所

チャンクサイズやサンプルレートは `getUI32LE()` で読み取ります。
Composer を使わずに実行する場合は、各ライブラリを置いたディレクトリを PHP の `include_path` に含めてください。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
