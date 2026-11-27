# IO_WAV
RIFF/WAVE のチャンク構造を解析・ダンプする PHP ライブラリです。現在の `build()` は WAV のチャンクを書き出す実装になっていません。

## IO_Bit の利用箇所

チャンクサイズやサンプルレートは `getUI32LE()` で読み取ります。
Composer を使わずに実行する場合は、各ライブラリを置いたディレクトリを PHP の `include_path` に含めてください。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
