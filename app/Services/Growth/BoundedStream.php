<?php

namespace App\Services\Growth;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/** A download target that stops accepting data at a limit (counted after decompression), which aborts the transfer. */
class BoundedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    public bool $full = false;

    private StreamInterface $stream;

    private int $written = 0;

    public function __construct(private int $limit)
    {
        $this->stream = Utils::streamFor(fopen('php://temp', 'r+'));
    }

    public function write($string): int
    {
        $room = $this->limit - $this->written;
        if (strlen($string) > $room) {
            $this->full = true;
            $string = substr($string, 0, max(0, $room));
        }
        $this->written += strlen($string);

        // Fewer bytes than offered: curl ends the transfer.
        return $string === '' ? 0 : $this->stream->write($string);
    }
}
