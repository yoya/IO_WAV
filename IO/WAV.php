<?php

/*
  IO_WAV class -- v0.x
  (c) 2020/01/15 yoya@awm.jp
  ref) http://pwiki.awm.jp/~yoya/?WAV
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
}

class IO_WAV {
    var $_wavdata = null;
    var $_wavChunks = [];
    var $_RIFFLength = null;
    const WAVE_FORMAT_UNKNOWN    = 0x0;
    const WAVE_FORMAT_PCM        = 0x1;
    const WAVE_FORMAT_ADPCM      = 0x2;
    const WAVE_FORMAT_IEEE_FLOAT = 0x3;
    const WAVE_FORMAT_ALAW       = 0x6;
    const WAVE_FORMAT_MULAW      = 0x7;
    const WAVE_FORMAT_DRM        = 0x9;
    const WAVE_FORMAT_MPEGLAYER3 = 0x55;
    const WAVE_FORMAT_SWF_ADPCM  = 0x5346;
    const WAVE_FORMAT_EXTENSIBLE = 0xFFFE;
    function getFormatName($formatTag) {
        static $formatNameTable = [
            self::WAVE_FORMAT_UNKNOWN    => "UNKNOWN",    // Microsoft Unknown
            self::WAVE_FORMAT_PCM        => "PCM",        // Microsoft PCM
            self::WAVE_FORMAT_ADPCM      => "ADPCM",      // Microsoft ADPCM
            self::WAVE_FORMAT_IEEE_FLOAT => "IEEE_FLOAT",
            self::WAVE_FORMAT_ALAW       => "ALAW",       // Microsoft ALAW
            self::WAVE_FORMAT_MULAW      => "MULAW",      // Microsoft MULAW
            self::WAVE_FORMAT_DRM        => "DRM",
            self::WAVE_FORMAT_MPEGLAYER3 => "MPEGLAYER3",
            self::WAVE_FORMAT_SWF_ADPCM  => "SWF_ADPCM",  // Adobe SWF ADPCM
            self::WAVE_FORMAT_EXTENSIBLE => "EXTENSIBLE",
        ];
        if (isset($formatNameTable[$formatTag])) {
            return $formatNameTable[$formatTag];
        }
        return "Unknown WAVE_FORMAT";
    }
    function parse($wavdata) {
        $this->_wavChunks = array();
        $this->_wavdata = $wavdata;
        $this->_RIFFLength = false;
        $bit = new IO_Bit();
        $bit->input($wavdata);
        $magick = $bit->getData(4);
        if ($magick == "RIFF") {
            $this->_RIFFLength = $bit->getUI32LE();
            $magick = $bit->getData(4);
        }
        if ($magick !== "WAVE") {
            throw new Exception("must be start with WAVE");
        }
        while ($bit->hasNextData(8)) {
            list($startOffset, $dummy) = $bit->getOffset();
            $chunk = ["_chunkOffset" => $startOffset,
                      "_chunkSize" => null];
            try {
                $this->parseChunk($bit, $chunk);
            } catch (Exception $e) {
                fprintf(STDERR, "WARNING: ".$e->getMessage()."\n");
            }
            if (isset($chunk["ChunkSize"])) {
                $chunkSize = $chunk["ChunkSize"];
                $chunk["_chunkSize"] = $chunkSize;
                // a chunk of odd size is followed by a pad byte
                $bit->setOffset($startOffset + 8 + $chunkSize + ($chunkSize % 2), 0);
            }
            $this->_wavChunks []= $chunk;
            if (! isset($chunk["ChunkSize"])) {
                break; // abnormal termination
            }
        }
    }
    function parseChunk($bit, &$chunk) {
        $chunkID = $bit->getData(4);
        $chunkSize = $bit->getUI32LE();
        // echo "chunkSize:$chunkSize\n";
        $chunk["ChunkID"] = $chunkID;
        $chunk["ChunkSize"] = $chunkSize;
        switch ($chunkID) {
        case "fmt ":
            // WAVEFORMAT structure
            // https://docs.microsoft.com/en-us/windows/win32/api/mmeapi/ns-mmeapi-waveformat
            if ($chunkSize < 14) {
                throw new Exception("too short fmt chunk (size:$chunkSize < 14)");
            }
            $formatTag = $bit->getUI16LE();
            $chunk["FormatTag"] = $formatTag;
            $chunk["Channels"] = $bit->getUI16LE();
            $chunk["SamplesPerSec"] = $bit->getUI32LE();
            $chunk["AvgBytesPerSec"]= $bit->getUI32LE();
            $chunk["BlockAlign"] = $bit->getUI16LE();
            if ($chunkSize < 16) {
                break;
            }
            // WAVEFORMATEX structure
            // https://docs.microsoft.com/en-us/windows/win32/api/mmeapi/ns-mmeapi-waveformatex
            $chunk["BitsPerSample"] = $bit->getUI16LE(); // for PCM
            if ($chunkSize < 18) {
                break;
            }
            if ($formatTag === 1) { // PCM
                fprintf(STDERR, "Warning: too long fmt chunk for audio format PCM\n");
            }
            $chunk["cbSize"] = $bit->getUI16LE();
            $extraSize = min($chunkSize - 18, $chunk["cbSize"]);
            // WAVEFORMATEXTENSIBLE structure
            // https://docs.microsoft.com/ja-jp/windows/win32/api/mmreg/ns-mmreg-waveformatextensible_1
            switch ($formatTag) {
            case self::WAVE_FORMAT_ADPCM:
                if ($extraSize < 4) {
                    break;
                }
                $chunk["SamplesPerBlock"] = $bit->getUI16LE();
                $chunk["NumCoef"] = $bit->getUI16LE();
                break;
            case self::WAVE_FORMAT_EXTENSIBLE:
                if ($extraSize < 22) {
                    break;
                }
                $chunk["ValidBitsPerSample"] = $bit->getUI16LE();
                $chunk["ChannelMask"] = $bit->getUI32LE();
                $chunk["SubFormat"] = $bit->getData(16);  // GUID
            }
            break;
        case "data":
            $chunk["Data"] = $bit->getData($chunkSize);
            break;
        default:
            $chunk["Data"] = $bit->getData($chunkSize);
        }
        return $chunk;
    }
    function dump($opts = []) {
        $opts['hexdump'] = !empty($opts['hexdump']);
        if ($opts['hexdump']) {
            $bit = new IO_Bit();
            $bit->input($this->_wavdata);
            $opts["bit"] = $bit;
        }
        if (! is_null($this->_RIFFLength)) {
            echo "RIFF container Length:".$this->_RIFFLength."\n";
            if ($opts['hexdump']) {
                // "RIFF" size "WAVE", or "WAVE" only
                $bit->hexdump(0, ($this->_RIFFLength === false) ? 4 : 12);
            }
        }
        echo "WAVE Chunks(count:".count($this->_wavChunks).")\n";
        foreach ($this->_wavChunks as $idx => $chunk) {
            echo "Chunk[$idx]";
            $this->dumpChunk($chunk, $opts);
            if ($opts['hexdump'] && isset($chunk["_chunkOffset"])) {
                $this->hexdumpChunk($bit, $chunk);
            }
        }
    }
    // the chunk header, data and pad byte in the input (to the end if truncated)
    function hexdumpChunk($bit, $chunk) {
        $offset = $chunk["_chunkOffset"];
        $size = $chunk["_chunkSize"];
        if (is_null($size)) {
            $length = strlen($this->_wavdata) - $offset;
        } else {
            $length = min(8 + $size + ($size % 2), strlen($this->_wavdata) - $offset);
        }
        $bit->hexdump($offset, $length);
    }
    function dumpChunk($chunk, $opts = []) {
        $chunkID = $chunk["ChunkID"];
        $chunkSize = $chunk["ChunkSize"];
        echo " ID:$chunkID Size:$chunkSize\n";
        switch ($chunkID) {
        case "fmt ":
            if (! isset($chunk["BlockAlign"])) {
                break;
            }
            $formatTag = $chunk["FormatTag"];
            $formatName = self::getFormatName($formatTag);
            echo "    FormatTag:$formatTag($formatName)";
            echo " Channels:".$chunk["Channels"];
            echo " SamplesPerSec:".$chunk["SamplesPerSec"];
            echo PHP_EOL;
            echo "    AvgBytesPerSec:".$chunk["AvgBytesPerSec"];
            echo " BlockAlign:".$chunk["BlockAlign"];
            if (! isset($chunk["BitsPerSample"])) {
                echo PHP_EOL;
                break;
            }
            echo " BitsPerSample:".$chunk["BitsPerSample"];
            echo PHP_EOL;
            if (! isset($chunk["cbSize"])) {
                break;
            }
            echo "    cbSize:".$chunk["cbSize"];
            echo PHP_EOL;
            if (isset($chunk["NumCoef"])) {
                echo "    SamplesPerBlock:".$chunk["SamplesPerBlock"];
                echo " NumCoef:".$chunk["NumCoef"];
                echo PHP_EOL;
            } else if (isset($chunk["SubFormat"])) {
                echo "    ValidBitsPerSample:".$chunk["ValidBitsPerSample"];
                echo " ChannelMask:".$chunk["ChannelMask"];
                echo PHP_EOL;
                echo "    SubFormat:".chunk_split(bin2hex($chunk["SubFormat"]), 4, " ");
                echo PHP_EOL;
            }
            break;
        case "data":
            if (isset($chunk["Data"])) { // not set when truncated
                echo "    Data(size:".strlen($chunk["Data"]).")\n";
            }
            break;
        default:
            if (isset($chunk["Data"])) { // not set when truncated
                echo "    Data(size:".strlen($chunk["Data"]).")\n";
            }
            break;
        }
    }
    /*
     * build: the RIFF header and the chunks from the parsed values.
     * fmt fields are written from the chunk, the rest of the fmt chunk
     * (ADPCM coefficients etc.) and the pad byte are taken from the input.
     * Other chunks are written from Data. RIFF length and ChunkSize are
     * recomputed.
     */
    function build($opts = []) {
        $body = "";
        foreach ($this->_wavChunks as $idx => $chunk) {
            $body .= $this->buildChunk($idx, $chunk);
        }
        if ($this->_RIFFLength === false) {
            return "WAVE".$body;
        }
        $bit = new IO_Bit();
        $bit->putData("RIFF");
        $bit->putUI32LE(4 + strlen($body));
        $bit->putData("WAVE");
        return $bit->output().$body;
    }
    function buildChunk($idx, $chunk) {
        if (! isset($chunk["ChunkID"]) || (strlen($chunk["ChunkID"]) !== 4)) {
            throw new Exception("build: chunk[$idx] has no 4 byte ChunkID");
        }
        $chunkID = $chunk["ChunkID"];
        $origOffset = isset($chunk["_chunkOffset"]) ? $chunk["_chunkOffset"] : null;
        $origSize = isset($chunk["_chunkSize"]) ? $chunk["_chunkSize"] : null;
        if (! is_null($origOffset) &&
            (is_null($origSize) || (strlen($this->_wavdata) < $origOffset + 8 + $origSize))) {
            throw new Exception("build: chunk[$idx]($chunkID) is truncated in the input");
        }
        if ($chunkID === "fmt ") {
            $data = $this->buildFmt($chunk);
            if (! is_null($origSize)) {
                if (strlen($data) > $origSize) {
                    throw new Exception("build: chunk[$idx](fmt ) fields (".strlen($data)." bytes) exceed the chunk size($origSize) in the input");
                }
                // the part parse does not read
                $data .= substr($this->_wavdata, $origOffset + 8 + strlen($data), $origSize - strlen($data));
            }
        } else {
            if (! isset($chunk["Data"])) {
                throw new Exception("build: chunk[$idx]($chunkID) has no Data");
            }
            $data = $chunk["Data"];
        }
        $size = strlen($data);
        $bit = new IO_Bit();
        $bit->putData($chunkID);
        $bit->putUI32LE($size);
        $bit->putData($data);
        if ($size % 2) {
            // pad byte: as in the input (some writers do not put 0), or 0
            $pad = "\0";
            if (! is_null($origSize) && ($origSize % 2)) {
                $padOffset = $origOffset + 8 + $origSize;
                if ($padOffset < strlen($this->_wavdata)) {
                    $pad = $this->_wavdata[$padOffset];
                }
            }
            $bit->putData($pad);
        }
        return $bit->output();
    }
    // fmt fields present in the chunk (as parse reads them)
    function buildFmt($chunk) {
        $bit = new IO_Bit();
        if (! isset($chunk["BlockAlign"])) {
            throw new Exception("build: incomplete fmt header");
        }
        $bit->putUI16LE($chunk["FormatTag"]);
        $bit->putUI16LE($chunk["Channels"]);
        $bit->putUI32LE($chunk["SamplesPerSec"]);
        $bit->putUI32LE($chunk["AvgBytesPerSec"]);
        $bit->putUI16LE($chunk["BlockAlign"]);
        if (! isset($chunk["BitsPerSample"])) {
            return $bit->output();
        }
        $bit->putUI16LE($chunk["BitsPerSample"]);
        if (! isset($chunk["cbSize"])) {
            return $bit->output();
        }
        $bit->putUI16LE($chunk["cbSize"]);
        if (isset($chunk["SamplesPerBlock"])) {
            $bit->putUI16LE($chunk["SamplesPerBlock"]);
            $bit->putUI16LE($chunk["NumCoef"]);
        } else if (isset($chunk["ValidBitsPerSample"])) {
            $bit->putUI16LE($chunk["ValidBitsPerSample"]);
            $bit->putUI32LE($chunk["ChannelMask"]);
            if (strlen($chunk["SubFormat"]) !== 16) {
                throw new Exception("build: fmt SubFormat must be 16 bytes");
            }
            $bit->putData($chunk["SubFormat"]);
        }
        return $bit->output();
    }
}
